<?php

use App\Services\Keuangan\CustomerCreditRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch C.1B-M — M-7: fondasi subledger kewajiban kredit pelanggan.
 *
 * Tiga tabel:
 *
 *   1. `customer_credit` — header saldo per pelanggan per tenant.
 *   2. `customer_credit_mutation` — buku mutasi append-only.
 *   3. `customer_credit_reservation` — reservasi dan approval.
 *
 * Keputusan desain yang mengikat (QA/CUSTOMER_CREDIT_DATA_DICTIONARY.md
 * §4–§8, QA/BATCH_C1BM_APPROVAL_VERIFICATION.md §6.1):
 *
 * - Setiap tabel punya `lembaga_id` eksplisit. Kolom `lemma_id` dilarang.
 * - Uang memakai `decimal(15,2)` **sejak awal** — preseden historis
 *   `jurnal_umum_detail.debit` yang dibuat `VARCHAR(20)` lalu dikoreksi
 *   migrasi terpisah **tidak** ditiru (DDL MySQL bersifat implicit commit).
 * - Status dan tipe ditulis `string()` + CHECK eksplisit per driver.
 *   `$table->enum()` **dilarang**: MySQL merender `ENUM` native,
 *   PostgreSQL merender `varchar` + CHECK, sehingga kedua engine tidak
 *   setara.
 * - Panjang kolom `customer_credit.status` adalah 32, bukan 20. Daftar
 *   status yang disetujui memuat `belum_teridentifikasi` (21 karakter),
 *   sehingga `varchar(20)` membuat nilai yang sah tidak bisa disimpan
 *   (MySQL: *Data too long for column 'status'*, error 1406). Lebar 32
 *   memuat seluruh kosakata status tanpa mengubah CHECK.
 * - UUID ditulis `$table->uuid()`. Divergensi char(36) vs uuid native
 *   antar engine sudah ada di skema existing dan tidak boleh diasumsikan
 *   seragam — SQL mentah di bawah tetap driver-aware.
 * - `jurnal_umum_id` pada mutasi **NOT NULL** dengan `ON DELETE RESTRICT`:
 *   mutasi tidak pernah boleh yatim, termasuk mutasi yang membawa saldo
 *   ke `0`.
 * - Reservasi **tidak** pernah mengubah saldo dan **tidak** pernah
 *   membuat jurnal. Ia hanya menahan klaim atas dana.
 * - Tidak ada identitas pelanggan sintetis, tidak ada sentinel UUID.
 *   `faskes_id` nullable berarti "dana belum teridentifikasi"; NULL pada
 *   unique index diperlakukan berbeda oleh MySQL 8 dan PostgreSQL 16,
 *   sehingga beberapa baris tanpa pelanggan boleh berdiri.
 * - Tidak ada backfill, tidak ada data COA, tidak ada auto-assignment
 *   akun kendali. Migrasi ini murni skema.
 *
 * Nama constraint memakai `<tabel>_<kolom>_fk` dan `<tabel>_<cek>_check`.
 * Batas identifier MySQL adalah 64 karakter — pola `<tabel>_<kolom>_<tabel>_fk`
 * yang dipakai migrasi lama melewati batas itu untuk kolom
 * `customer_credit_id`, sehingga nama FK di sini dipendekkan.
 *
 * `up()` ditulis **dapat diulang**: pembuatan tabel dijaga `hasTable`,
 * sedangkan FK dan CHECK dijaga lewat katalog. Jadi bila DDL MySQL gagal
 * di tengah (implicit commit), memperbaiki penyebabnya lalu menjalankan
 * ulang migrasi akan melanjutkan dari titik kegagalannya, bukan membuat
 * ulang tabel yang sudah ada.
 *
 * `down()` memakai `CustomerCreditRollbackGuard` sebagai langkah pertama:
 * rollback ditolak **sebelum** DDL apa pun dieksekusi bila sudah ada
 * mutasi, reservasi, saldo pelanggan, atau pemetaan COA.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->buatHeader();
        $this->buatMutasi();
        $this->buatReservasi();
    }

    public function down(): void
    {
        // Preflight SEBELUM DDL apa pun: mutasi, reservasi, saldo
        // pelanggan, dan pemetaan COA adalah bukti keuangan yang tidak
        // boleh dibuang diam-diam.
        CustomerCreditRollbackGuard::assertRollbackAman();

        // Urutan pembongkaran mengikuti dependensi FK.
        Schema::dropIfExists('customer_credit_reservation');
        Schema::dropIfExists('customer_credit_mutation');
        Schema::dropIfExists('customer_credit');
    }

    // ─── Tabel ─────────────────────────────────────────────────────────────

    private function buatHeader(): void
    {
        if (! Schema::hasTable('customer_credit')) {
            Schema::create('customer_credit', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('lembaga_id');
                $table->uuid('faskes_id')->nullable();
                $table->string('no_referensi', 50)->nullable();
                $table->string('kode_pajak', 50)->nullable();
                $table->string('nama_pelanggan', 200)->nullable();
                $table->decimal('saldo', 15, 2)->default(0);
                $table->string('status', 32)->default('aktif');
                $table->timestamp('created_at')->useCurrent();
                $table->timestamp('updated_at')->useCurrent();

                $table->unique(
                    ['lembaga_id', 'faskes_id'],
                    'customer_credit_lembaga_id_faskes_id_unique'
                );
                $table->unique(
                    ['lembaga_id', 'no_referensi'],
                    'customer_credit_lembaga_id_no_referensi_unique'
                );
                $table->index(
                    ['lembaga_id', 'status'],
                    'customer_credit_lembaga_id_status_index'
                );
                $table->index(
                    ['lembaga_id', 'faskes_id'],
                    'customer_credit_lembaga_id_faskes_id_index'
                );
            });
        }

        $this->tambahForeignKey('customer_credit', 'lembaga_id');

        $this->tambahCheck('customer_credit', 'customer_credit_saldo_check', 'CHECK (saldo >= 0)');
        $this->tambahCheck(
            'customer_credit',
            'customer_credit_status_check',
            "CHECK (status IN ('aktif','nol','belum_teridentifikasi','ditutup'))"
        );
    }

    private function buatMutasi(): void
    {
        if (! Schema::hasTable('customer_credit_mutation')) {
            Schema::create('customer_credit_mutation', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('lembaga_id');
                $table->uuid('customer_credit_id');
                $table->string('tipe', 30);
                $table->string('arah', 10);
                $table->decimal('nominal', 15, 2);
                $table->decimal('saldo_sebelum', 15, 2);
                $table->decimal('saldo_setelah', 15, 2);
                $table->string('idempotency_key', 190);
                $table->string('source_type', 40);
                $table->uuid('source_id');
                $table->uuid('invoice_id')->nullable();
                $table->uuid('jurnal_umum_id');
                $table->uuid('disetujui_oleh')->nullable();
                $table->timestamp('disetujui_pada')->nullable();
                $table->text('catatan')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->unique(
                    ['lembaga_id', 'idempotency_key'],
                    'customer_credit_mutation_lembaga_id_idempotency_key_unique'
                );
                $table->index(
                    ['lembaga_id', 'customer_credit_id', 'created_at'],
                    'customer_credit_mutation_lembaga_id_credit_id_created_at_index'
                );
                $table->index(
                    ['lembaga_id', 'source_type', 'source_id'],
                    'customer_credit_mutation_lembaga_id_source_type_source_id_index'
                );
                $table->index(
                    ['jurnal_umum_id'],
                    'customer_credit_mutation_jurnal_umum_id_index'
                );
            });
        }

        $this->tambahForeignKey('customer_credit_mutation', 'lembaga_id');
        $this->tambahForeignKey('customer_credit_mutation', 'customer_credit_id');
        $this->tambahForeignKey('customer_credit_mutation', 'jurnal_umum_id');

        $this->tambahCheck(
            'customer_credit_mutation',
            'customer_credit_mutation_nominal_check',
            'CHECK (nominal > 0)'
        );
        $this->tambahCheck(
            'customer_credit_mutation',
            'customer_credit_mutation_arah_check',
            "CHECK (arah IN ('tambah','kurang'))"
        );
        $this->tambahCheck(
            'customer_credit_mutation',
            'customer_credit_mutation_tipe_check',
            "CHECK (tipe IN ('terima','tahan','alokasi','refund','koreksi','pembatalan'))"
        );
        $this->tambahCheck(
            'customer_credit_mutation',
            'customer_credit_mutation_saldo_setelah_check',
            'CHECK (saldo_setelah >= 0)'
        );
        $this->tambahCheck(
            'customer_credit_mutation',
            'customer_credit_mutation_saldo_snapshot_check',
            "CHECK ((arah = 'tambah' AND saldo_setelah = saldo_sebelum + nominal)"
            ." OR (arah = 'kurang' AND saldo_setelah = saldo_sebelum - nominal))"
        );
    }

    private function buatReservasi(): void
    {
        if (! Schema::hasTable('customer_credit_reservation')) {
            Schema::create('customer_credit_reservation', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('lembaga_id');
                $table->uuid('customer_credit_id');
                $table->string('tipe', 20);
                $table->decimal('nominal', 15, 2);
                $table->string('status', 20)->default('menunggu');
                $table->string('idempotency_key', 190);
                $table->uuid('invoice_id')->nullable();
                $table->uuid('reservasi_ref')->nullable();
                $table->uuid('requested_by');
                $table->uuid('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->text('alasan')->nullable();
                $table->string('sumber_bukti', 60)->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->timestamp('updated_at')->useCurrent();

                $table->unique(
                    ['lembaga_id', 'idempotency_key'],
                    'customer_credit_reservation_lembaga_id_idempotency_key_unique'
                );
                $table->index(
                    ['lembaga_id', 'customer_credit_id', 'status'],
                    'customer_credit_reservation_lembaga_id_credit_id_status_index'
                );
                $table->index(
                    ['lembaga_id', 'status', 'created_at'],
                    'customer_credit_reservation_lembaga_id_status_created_at_index'
                );
            });
        }

        $this->tambahForeignKey('customer_credit_reservation', 'lembaga_id');
        $this->tambahForeignKey('customer_credit_reservation', 'customer_credit_id');
        // I-7: `invoice_id` TIDAK boleh cascade — invoice tujuan yang
        // sudah punya reservasi aktif tidak boleh hilang bersama
        // reservasinya. Berbeda dari `refund_requests.invoice_id`.
        $this->tambahForeignKey('customer_credit_reservation', 'invoice_id');

        $this->tambahCheck(
            'customer_credit_reservation',
            'customer_credit_reservation_nominal_check',
            'CHECK (nominal > 0)'
        );
        $this->tambahCheck(
            'customer_credit_reservation',
            'customer_credit_reservation_tipe_check',
            "CHECK (tipe IN ('alokasi','refund'))"
        );
        $this->tambahCheck(
            'customer_credit_reservation',
            'customer_credit_reservation_status_check',
            "CHECK (status IN ('menunggu','disetujui','ditolak','dibatalkan','dieksekusi'))"
        );
    }

    // ─── Helper DDL per driver ─────────────────────────────────────────────

    /**
     * Tambahkan satu foreign key `ON DELETE RESTRICT`.
     *
     * Satu kolom = satu foreign key. Pola FK ganda yang ada di
     * `jurnal_umum_detail` (I-2) sengaja tidak ditiru.
     */
    private function tambahForeignKey(string $tabel, string $kolom): void
    {
        $referensi = match ($kolom) {
            'jurnal_umum_id' => 'jurnal_umum',
            'customer_credit_id' => 'customer_credit',
            'invoice_id' => 'invoice',
            'lembaga_id' => 'lembaga',
            default => throw new RuntimeException("Kolom FK tidak dikenal: {$kolom}"),
        };

        $nama = "{$tabel}_{$kolom}_fk";

        if ($this->constraintAda($tabel, $nama)) {
            return;
        }

        DB::statement(
            "ALTER TABLE {$tabel} ADD CONSTRAINT {$nama} "
            ."FOREIGN KEY ({$kolom}) REFERENCES {$referensi}(id) "
            .'ON DELETE RESTRICT ON UPDATE RESTRICT'
        );
    }

    /**
     * Tambahkan satu CHECK constraint.
     *
     * Laravel 13 tidak punya `Blueprint::check()`, sehingga CHECK ditulis
     * per driver lewat SQL mentah.
     */
    private function tambahCheck(string $tabel, string $nama, string $definisi): void
    {
        if ($this->constraintAda($tabel, $nama)) {
            return;
        }

        DB::statement("ALTER TABLE {$tabel} ADD CONSTRAINT {$nama} {$definisi}");
    }

    /**
     * Apakah constraint dengan nama tertentu sudah ada?
     */
    private function constraintAda(string $tabel, string $nama): bool
    {
        if ($this->isMysql()) {
            return (bool) DB::selectOne(
                'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?
                 LIMIT 1',
                [$tabel, $nama]
            );
        }

        return (bool) DB::selectOne(
            'SELECT 1 FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass',
            [$nama, $tabel]
        );
    }

    private function isMysql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }
};
