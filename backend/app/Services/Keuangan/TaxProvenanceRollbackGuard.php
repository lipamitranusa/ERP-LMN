<?php

namespace App\Services\Keuangan;

use App\Exceptions\TaxProvenanceRollbackException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pemeriksaan prasyarat rollback untuk fondasi provenance pajak (Batch C.3B).
 *
 * M-15 menambah empat kolom nullable pada `hutang_pajak`
 * (`ledger_entry_id`, `source_type`, `source_id`, `lembaga_id`) dan
 * melonggarkan `nomor_pembayaran` serta `tanggal_pembayaran_honor` dari
 * NOT NULL menjadi NULL. M-16 menambah kunci asing `dibuat_oleh` ->
 * `akun_pengguna.id`.
 *
 * Membongkar M-15 berarti membuang provenance yang sudah tercatat pada
 * kewajiban pajak yang valideznya sedang diverifikasi. Provenance adalah
 * bukti, bukan cache: sekali tertulis ia tidak boleh hilang diam-diam.
 * Karena itu rollback ditolak bila:
 *
 *   1. Ada baris `hutang_pajak` yang sudah membawa provenance
 *      (`source_type`/`source_id`/`ledger_entry_id`/`lembaga_id` terisi).
 *   2. Ada baris dengan `nomor_pembayaran` atau `tanggal_pembayaran_honor`
 *      bernilai NULL — memulihkan NOT NULL akan gagal dan membuat
 *      skema setengah bongkar.
 *
 * Pemeriksaan ini read-only dan dijalankan **sebelum** DDL apa pun.
 */
final class TaxProvenanceRollbackGuard
{
    /** Nama berkas migrasi M-15 (tanpa ekstensi). */
    public const MIGRASI_M15 = '2026_12_15_100000_add_tax_provenance_to_hutang_pajak_table';

    /** Nama berkas migrasi M-16 (tanpa ekstensi). */
    public const MIGRASI_M16 = '2026_12_15_100001_add_actor_foreign_key_to_hutang_pajak_table';

    /** Kolom yang membawa provenance wajib. */
    public const KOLOM_PROVENANCE = ['ledger_entry_id', 'source_type', 'source_id', 'lembaga_id'];

    /** Kolom yang NOT NULL-nya dipulihkan saat rollback. */
    public const KOLOM_NOT_NULL_AWAL = ['nomor_pembayaran', 'tanggal_pembayaran_honor'];

    /**
     * Kumpulkan bukti keuangan pajak tanpa mengubah apa pun.
     *
     * @return array{
     *     baris_provenance: int,
     *     nomor_pembayaran_null: int,
     *     tanggal_pembayaran_null: int,
     *     blokir: list<string>
     * }
     */
    public static function periksa(): array
    {
        $barisProvenance = 0;
        $nomorNull = 0;
        $tanggalNull = 0;
        $blokir = [];

        if (! Schema::hasTable('hutang_pajak')) {
            return [
                'baris_provenance' => 0,
                'nomor_pembayaran_null' => 0,
                'tanggal_pembayaran_null' => 0,
                'blokir' => $blokir,
            ];
        }

        $adaKolom = [];
        foreach (self::KOLOM_PROVENANCE as $kolom) {
            if (Schema::hasColumn('hutang_pajak', $kolom)) {
                $adaKolom[] = $kolom;
            }
        }

        if ($adaKolom !== []) {
            $barisProvenance = (int) DB::table('hutang_pajak')
                ->where(function ($q) use ($adaKolom): void {
                    foreach ($adaKolom as $kolom) {
                        $q->orWhereNotNull($kolom);
                    }
                })
                ->count();

            if ($barisProvenance > 0) {
                $blokir[] = "{$barisProvenance} kewajiban pajak sudah membawa provenance sumber/tenant "
                    .'— provenance adalah bukti keuangan dan tidak boleh dibuang bersama skema';
            }
        }

        foreach (self::KOLOM_NOT_NULL_AWAL as $kolom) {
            if (! Schema::hasColumn('hutang_pajak', $kolom)) {
                continue;
            }

            $jumlah = (int) DB::table('hutang_pajak')->whereNull($kolom)->count();

            if ($jumlah === 0) {
                continue;
            }

            if ($kolom === 'nomor_pembayaran') {
                $nomorNull = $jumlah;
                $blokir[] = "{$jumlah} kewajiban pajak tidak punya nomor pembayaran — "
                    .'memulihkan NOT NULL akan gagal dan meninggalkan skema setengah bongkar';
            } else {
                $tanggalNull = $jumlah;
                $blokir[] = "{$jumlah} kewajiban pajak tidak punya tanggal pembayaran honor — "
                    .'memulihkan NOT NULL akan gagal dan meninggalkan skema setengah bongkar';
            }
        }

        return [
            'baris_provenance' => $barisProvenance,
            'nomor_pembayaran_null' => $nomorNull,
            'tanggal_pembayaran_null' => $tanggalNull,
            'blokir' => $blokir,
        ];
    }

    /**
     * Pastikan rollback boleh berjalan. Melempar exception bila ada bukti
     * keuangan yang membuat rollback tidak aman.
     *
     * Panggil sebagai langkah pertama pada `down()` M-15 — sebelum DDL.
     */
    public static function assertRollbackAman(): void
    {
        $hasil = self::periksa();

        if ($hasil['blokir'] === []) {
            return;
        }

        throw new TaxProvenanceRollbackException(
            'Rollback M-15 ditolak sebelum perubahan skema apa pun: '.implode('; ', $hasil['blokir']).'. '
            .'Skema dan data kewajiban pajak tidak diubah. Rollback yang aman hanya mungkin '
            .'sebelum ada provenance tercatat dan sebelum ada baris tanpa nomor/tanggal pembayaran.'
        );
    }

    /**
     * Penjaga perintah rollback biasa (`migrate:rollback`, `migrate:reset`).
     *
     * Tanpa penjaga ini, `migrate:reset` membongkar skema dari yang
     * terbaru: M-16 turun lebih dulu (aman), lalu M-15 menolak — skema
     * sudah setengah bongkar ketika penolakan datang. Penjaga ini
     * memeriksa **sebelum** satu pun `down()` dijalankan.
     *
     * @param  array<string, mixed>  $options
     */
    public static function jagaPerintahRollback(array $options = []): void
    {
        $nama = array_map(
            fn ($baris): string => (string) (is_array($baris) ? ($baris['migration'] ?? '') : ($baris->migration ?? '')),
            self::migrasiYangAkanDiRollback($options)
        );

        if (! in_array(self::MIGRASI_M15, $nama, true)) {
            return;
        }

        self::assertRollbackAman();
    }

    /**
     * Daftar migrasi yang akan di-rollback, mengikuti aturan yang sama
     * dengan `Migrator::getMigrationsForRollback()`.
     *
     * @param  array<string, mixed>  $options
     * @return array<int, mixed>
     */
    private static function migrasiYangAkanDiRollback(array $options): array
    {
        $repository = app('migration.repository');

        if (! array_key_exists('step', $options) && ! array_key_exists('batch', $options)) {
            return $repository->getRan();
        }

        if (($steps = (int) ($options['step'] ?? 0)) > 0) {
            return $repository->getMigrations($steps);
        }

        if (($batch = (int) ($options['batch'] ?? 0)) > 0) {
            return $repository->getMigrationsByBatch($batch);
        }

        return $repository->getLast();
    }
}
