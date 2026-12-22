<?php

use App\Services\Keuangan\JurnalRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch B — Stage B11-A (expand).
 *
 * Menambah kolom kode penomoran jurnal yang immutable per tenant.
 *
 * Properti yang dijamin tahap ini:
 * - Unik lintas tenant (indeks unik, nilai NULL diizinkan agar tenant
 *   yang belum diaktivasi tetap bisa ada).
 * - Immutable setelah assignment, dijaga oleh trigger database
 *   (MySQL dan PostgreSQL), bukan hanya oleh event Eloquent.
 * - Tidak ada data tenant yang diubah: kolom baru diisi NULL untuk semua
 *   baris, assignment kode dilakukan operator lewat CLI terpisah.
 *
 * Migrasi ini aman diulang: penambahan kolom, indeks, dan trigger
 * semuanya dicek lebih dulu (idempoten).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('lembaga', 'kode_penomoran_jurnal')) {
            Schema::table('lembaga', function (Blueprint $table) {
                $table->string('kode_penomoran_jurnal', 12)->nullable()->after('nama');
                $table->unique('kode_penomoran_jurnal', 'lembaga_kode_penomoran_jurnal_unique');
            });
        }

        $this->pasangPenjagaImmutabilitas();
    }

    public function down(): void
    {
        // Preflight SEBELUM DDL apa pun. Bila preflight menolak, trigger
        // penjaga immutabilitas, unique index, dan kolom tidak boleh
        // tersentuh — memellas trigger lebih dulu akan meninggalkan
        // skema dalam keadaan setengah dibongkar.
        if (! class_exists(JurnalRollbackGuard::class)) {
            throw new RuntimeException(
                'Rollback ditolak: App\Services\Keuangan\JurnalRollbackGuard tidak tersedia, '
                .'prasyarat rollback tidak dapat diverifikasi.'
            );
        }

        JurnalRollbackGuard::assertRollbackAman(
            JurnalRollbackGuard::CAKUPAN_KODE_TENANT
        );

        // Rollback yang menghapus identitas tenant dari nomor jurnal baru
        // akan memutus jejak histori — tolak bila sudah ada nomor format baru.
        if (Schema::hasTable('jurnal_umum') && Schema::hasColumn('jurnal_umum', 'nomor')) {
            $jumlahBaru = DB::table('jurnal_umum')
                ->whereRaw("(LENGTH(nomor) - LENGTH(REPLACE(nomor, '/', ''))) >= 4")
                ->count();

            if ($jumlahBaru > 0) {
                throw new RuntimeException(
                    "Rollback ditolak: {$jumlahBaru} jurnal berformat baru masih memuat kode tenant pada nomornya. "
                    .'Kode penomoran jurnal tidak dapat dihapus tanpa memutus jejak histori.'
                );
            }
        }

        if (! Schema::hasColumn('lembaga', 'kode_penomoran_jurnal')) {
            $this->lepasPenjagaImmutabilitas();

            return;
        }

        $this->lepasPenjagaImmutabilitas();

        Schema::table('lembaga', function (Blueprint $table) {
            $table->dropUnique('lembaga_kode_penomoran_jurnal_unique');
            $table->dropColumn('kode_penomoran_jurnal');
        });
    }

    private function pasangPenjagaImmutabilitas(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS lemma_kode_penomoran_jurnal_immutable');
            DB::unprepared(
                "CREATE TRIGGER lemma_kode_penomoran_jurnal_immutable
                BEFORE UPDATE ON lembaga
                FOR EACH ROW
                BEGIN
                    IF OLD.kode_penomoran_jurnal IS NOT NULL
                       AND NOT (NEW.kode_penomoran_jurnal <=> OLD.kode_penomoran_jurnal) THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'kode_penomoran_jurnal tidak boleh diubah setelah assignment';
                    END IF;
                END"
            );

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS lemma_kode_penomoran_jurnal_immutable ON lembaga');
            DB::unprepared(
                "CREATE OR REPLACE FUNCTION lemma_kode_penomoran_jurnal_immutable() RETURNS trigger
                LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF OLD.kode_penomoran_jurnal IS NOT NULL
                       AND NEW.kode_penomoran_jurnal IS DISTINCT FROM OLD.kode_penomoran_jurnal THEN
                        RAISE EXCEPTION 'kode_penomoran_jurnal tidak boleh diubah setelah assignment'
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END;
                \$\$"
            );
            DB::unprepared(
                'CREATE TRIGGER lemma_kode_penomoran_jurnal_immutable
                BEFORE UPDATE ON lembaga
                FOR EACH ROW EXECUTE FUNCTION lemma_kode_penomoran_jurnal_immutable()'
            );

            return;
        }

        throw new RuntimeException("Driver database tidak didukung untuk trigger immutabilitas kode: {$driver}.");
    }

    private function lepasPenjagaImmutabilitas(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS lemma_kode_penomoran_jurnal_immutable');

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS lemma_kode_penomoran_jurnal_immutable ON lembaga');
            DB::unprepared('DROP FUNCTION IF EXISTS lemma_kode_penomoran_jurnal_immutable()');
        }
    }
};
