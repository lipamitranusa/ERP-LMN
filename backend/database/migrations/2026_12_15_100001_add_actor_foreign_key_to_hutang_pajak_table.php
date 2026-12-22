<?php

use App\Exceptions\TaxSchemaMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-16 — kunci asing aktor pada `hutang_pajak.dibuat_oleh` (Batch C.3B).
 *
 * Koreksi terhadap proposal M-16: target yang-SEBENARNYA adalah
 * `akun_pengguna.id` (`char(36)`), bukan `users.id`. Tabel `users` adalah
 * default Laravel yang tidak dipakai aplikasi ini dan kolom `id`-nya
 * `bigint(20,0) auto_increment` — tidak kompatibel dengan
 * `hutang_pajak.dibuat_oleh` yang bertipe `char(36)`. Model
 * `HutangPajak` sendiri sudah memetakan `dibuat_oleh` ke relasi
 * `pembuat` -> `AkunPengguna`.
 *
 * `ON DELETE SET NULL` mengikuti konvensi repo untuk kolom aktor
 * (`akun_pengguna.lembaga_id`, `pembayaran_honor.dibatalkan_oleh`,
 * `ledger_entries.invoice_id`): menghapus akun tidak boleh menghapus
 * riwayat keuangan. Aktor sistem boleh bernilai null.
 *
 * Prasyarat: tidak boleh ada nilai yatim pada `dibuat_oleh`. Bila ada,
 * migrasi DIBATALKAN tanpa mengubah apa pun — nilai tidak dikoreksi,
 * tidak dihapus, dan tidak di-backfill.
 */
return new class extends Migration
{
    /** Nama constraint FK. */
    private const FK_DIBUAT_OLEH = 'hutang_pajak_dibuat_oleh_foreign';

    public function up(): void
    {
        $yatim = DB::table('hutang_pajak')
            ->whereNotNull('dibuat_oleh')
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')
                    ->from('akun_pengguna')
                    ->whereColumn('akun_pengguna.id', 'hutang_pajak.dibuat_oleh');
            })
            ->count();

        if ($yatim > 0) {
            throw new TaxSchemaMigrationException(
                "M-16 dibatalkan: {$yatim} baris hutang_pajak.dibuat_oleh menunjuk akun yang tidak ada. "
                .'Nilai tidak diubah, tidak dihapus, dan tidak di-backfill. '
                .'Perbaiki data sumber terlebih dahulu, lalu jalankan migrasi lagi.'
            );
        }

        // Index eksplisit: PostgreSQL tidak membuat index otomatis untuk FK,
        // MySQL membuat. Dibuat eksplisit agar kedua engine identik.
        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->index('dibuat_oleh', 'hutang_pajak_dibuat_oleh_index');
        });

        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->foreign('dibuat_oleh', self::FK_DIBUAT_OLEH)
                ->references('id')
                ->on('akun_pengguna')
                ->onDelete('set null')
                ->onUpdate('restrict');
        });
    }

    public function down(): void
    {
        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->dropForeign(self::FK_DIBUAT_OLEH);
        });

        Schema::table('hutang_pajak', function (Blueprint $table): void {
            $table->dropIndex('hutang_pajak_dibuat_oleh_index');
        });
    }
};
