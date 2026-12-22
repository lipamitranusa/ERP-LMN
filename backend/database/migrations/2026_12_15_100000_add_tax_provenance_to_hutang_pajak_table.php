<?php

use App\Services\Keuangan\TaxProvenanceRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-15 — atribusi sumber dan tenant pada `hutang_pajak` (Batch C.3B).
 *
 * Quatre kolom baru, semuanya nullable dan additive:
 *
 *   ledger_entry_id  FK -> ledger_entries.id  (provenance jurnal akrual)
 *   source_type      penanda asal kewajiban (akrual / pembayaran / manual)
 *   source_id        uuid record asal sesuai source_type
 *   lembaga_id       FK -> lemma.id           (tenant pemilik kewajiban)
 *
 * Dua kolom yang ada diperlonggarkan nullable-ness-nya:
 * `nomor_pembayaran` dan `tanggal_pembayaran_honor`. Pelonggaran ini
 * mengikuti proposal M-15 yang disetujui. Pada jalur akrual kedua kolom
 * itu sudah terisi (nomor jurnal / tanggal entry), sehingga pelonggaran
 * tidak mengubah perilaku kode yang ada.
 *
 * Tidak ada data yang di-backfill: pelonggaran hanya membuka izin,
 * tidak mengisi nilai.
 *
 * Constraint "all-or-none": kolom sumber (`source_type`, `source_id`,
 * `lembaga_id`) harus terisi seluruhnya atau kosong seluruhnya, dan
 * `ledger_entry_id` hanya boleh terisi bila ketiganya terisi. Aturan ini
 * diekspresikan sebagai CHECK constraint di level database sehingga tidak
 * bisa dilanggar lewat jalur mana pun.
 *
 * Tidak ada backfill. Baris legacy yang belum terisi provenance tetap
 * kosong dan dibaca secara eksplisit sebagai baris legacy.
 *
 * Rollback: `TaxProvenanceRollbackGuard` menolak rollback bila ada
 * provenance yang akan hilang, atau bila memulihkan NOT NULL akan gagal
 * karena ada baris NULL. Guard dijalankan SEBELUM DDL apa pun.
 */
return new class extends Migration
{
    /** Nama constraint CHECK (identik di MySQL dan PostgreSQL). */
    private const CONSTRAINT_SEMUA_ATAU_TIDAK = 'hutang_pajak_provenance_all_or_none';

    public function up(): void
    {
        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->uuid('ledger_entry_id')->nullable()
                ->comment('ledger entry asal kewajiban pajak (akrual beban honor)');
            $table->string('source_type', 50)->nullable()
                ->comment('jenis asal kewajiban: akrual_beban_honor / pembayaran_honor / manual');
            $table->uuid('source_id')->nullable()
                ->comment('uuid record asal sesuai source_type');
            $table->uuid('lembaga_id')->nullable()
                ->comment('tenant pemilik kewajiban pajak');
        });

        // Index eksplisit: MySQL membuat index otomatis untuk FK, PostgreSQL
        // tidak. Index dibuat eksplisit agar kedua engine identik.
        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->index('ledger_entry_id', 'hutang_pajak_ledger_entry_id_index');
            $table->index('lembaga_id', 'hutang_pajak_lembaga_id_index');
            $table->index(['lembaga_id', 'status'], 'hutang_pajak_lembaga_id_status_index');
        });

        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->foreign('ledger_entry_id', 'hutang_pajak_ledger_entry_id_foreign')
                ->references('id')
                ->on('ledger_entries')
                ->onDelete('restrict')
                ->onUpdate('restrict');

            $table->foreign('lembaga_id', 'hutang_pajak_lembaga_id_foreign')
                ->references('id')
                ->on('lembaga')
                ->onDelete('restrict')
                ->onUpdate('restrict');
        });

        // CHECK all-or-none. Sintaks `ALTER TABLE ... ADD CONSTRAINT ... CHECK`
        // identik di MySQL 8 dan PostgreSQL.
        DB::statement(
            'ALTER TABLE hutang_pajak ADD CONSTRAINT '.self::CONSTRAINT_SEMUA_ATAU_TIDAK
            .' CHECK ('
            .'(source_type IS NULL AND source_id IS NULL AND lembaga_id IS NULL AND ledger_entry_id IS NULL) '
            .'OR (source_type IS NOT NULL AND source_id IS NOT NULL AND lembaga_id IS NOT NULL)'.')'
        );

        // Pelonggaran NOT NULL -> NULL sesuai proposal M-15.
        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->string('nomor_pembayaran', 50)->nullable()->change();
            $table->date('tanggal_pembayaran_honor')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Prasyarat rollback: tidak boleh ada provenance yang hilang, dan
        // memulihkan NOT NULL tidak boleh gagal. Dijalankan sebelum DDL.
        TaxProvenanceRollbackGuard::assertRollbackAman();

        DB::statement('ALTER TABLE hutang_pajak DROP CONSTRAINT '.self::CONSTRAINT_SEMUA_ATAU_TIDAK);

        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->dropForeign('hutang_pajak_ledger_entry_id_foreign');
            $table->dropForeign('hutang_pajak_lembaga_id_foreign');
        });

        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->dropIndex('hutang_pajak_ledger_entry_id_index');
            $table->dropIndex('hutang_pajak_lembaga_id_index');
            $table->dropIndex('hutang_pajak_lembaga_id_status_index');
        });

        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->dropColumn(['ledger_entry_id', 'source_type', 'source_id', 'lembaga_id']);
        });
    }
};
