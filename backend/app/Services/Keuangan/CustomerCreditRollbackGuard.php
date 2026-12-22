<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditRollbackException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pemeriksaan prasyarat rollback untuk fondasi customer credit (Batch C.1B-M).
 *
 * M-7 (tiga tabel `customer_credit*`) dan M-12 (kolom pemetaan COA per
 * tenant) membentuk **satu** unit skema. Keduanya dealing dengan bukti
 * keuangan: mutasi yang sudah diposting, reservasi yang sudah diputuskan,
 * saldo pelanggan, dan pemetaan akun kendali per tenant.
 *
 * Rollback yang membongkar salah satu lebih dulu akan meninggalkan skema
 * setengah bongkar: misalnya kolom pemetaan sudah hilang sementara
 * mutasi masih menunjuk jurnal yang tidak lagi punya akun kendali.
 *
 * Gard ini dipanggil sebagai **langkah pertama** pada setiap `down()` M-7
 * maupun M-12, sebelum DDL apa pun dieksekusi, dan juga sebagai penjaga
 * perintah `migrate:rollback` / `migrate:reset` sebelum satu pun `down()`
 * berjalan. Dengan begitu rollback yang tidak aman ditolak tanpa
 * menyentuh skema maupun data.
 *
 * Pemeriksaan bersifat read-only.
 */
final class CustomerCreditRollbackGuard
{
    /** Nama berkas migrasi M-7 (tanpa ekstensi). */
    public const MIGRASI_M7 = '2026_12_08_100000_create_customer_credit_tables';

    /** Nama berkas migrasi M-12 (tanpa ekstensi). */
    public const MIGRASI_M12 = '2026_12_08_100001_add_customer_credit_liability_coa_id_to_lembaga_table';

    /** Kunci pemetaan COA per tenant (M-12). */
    public const KOLOM_PEMETAAN = 'customer_credit_liability_coa_id';

    /**
     * Kumpulkan bukti keuangan customer credit tanpa mengubah apa pun.
     *
     * @return array{
     *     mutasi: int,
     *     reservasi: int,
     *     header: int,
     *     pemetaan_coa: int,
     *     blokir: list<string>
     * }
     */
    public static function periksa(): array
    {
        $mutasi = 0;
        $reservasi = 0;
        $header = 0;
        $pemetaan = 0;
        $blokir = [];

        if (Schema::hasTable('customer_credit_mutation')) {
            $mutasi = (int) DB::table('customer_credit_mutation')->count();

            if ($mutasi > 0) {
                $blokir[] = "tabel mutasi berisi {$mutasi} baris keuangan yang sudah diposting "
                    .'— riwayat mutasi append-only tidak boleh dibuang';
            }
        }

        if (Schema::hasTable('customer_credit_reservation')) {
            $reservasi = (int) DB::table('customer_credit_reservation')->count();

            if ($reservasi > 0) {
                $blokir[] = "tabel reservasi berisi {$reservasi} baris permintaan yang sudah diputuskan "
                    .'— jejak persetujuan tidak boleh dibuang';
            }
        }

        if (Schema::hasTable('customer_credit')) {
            $header = (int) DB::table('customer_credit')->count();

            if ($header > 0) {
                $blokir[] = "tabel header saldo berisi {$header} baris pelanggan "
                    .'— saldo pelanggan tidak boleh hilang bersama skema';
            }
        }

        if (Schema::hasTable('lembaga') && Schema::hasColumn('lembaga', self::KOLOM_PEMETAAN)) {
            $pemetaan = (int) DB::table('lembaga')
                ->whereNotNull(self::KOLOM_PEMETAAN)
                ->count();

            if ($pemetaan > 0) {
                $blokir[] = "{$pemetaan} tenant sudah memetakan akun kendali customer credit "
                    .'— menghapus pemetaan memutus akun kewajiban yang sudah ditugaskan ke tenant';
            }
        }

        return [
            'mutasi' => $mutasi,
            'reservasi' => $reservasi,
            'header' => $header,
            'pemetaan_coa' => $pemetaan,
            'blokir' => $blokir,
        ];
    }

    /**
     * Pastikan rollback boleh berjalan. Melempar exception bila ada bukti
     * keuangan yang membuat rollback tidak aman.
     *
     * Panggil sebagai langkah pertama pada setiap `down()` — sebelum DDL.
     */
    public static function assertRollbackAman(): void
    {
        $hasil = self::periksa();

        if ($hasil['blokir'] === []) {
            return;
        }

        throw new CustomerCreditRollbackException(
            'Rollback ditolak sebelum perubahan skema apa pun: '.implode('; ', $hasil['blokir']).'. '
            .'Skema dan data customer credit tidak diubah. Rollback yang aman hanya mungkin '
            .'sebelum ada mutasi, reservasi, saldo pelanggan, atau pemetaan COA.'
        );
    }

    /**
     * Penjaga perintah rollback biasa (`migrate:rollback`, `migrate:reset`).
     *
     * Tanpa penjaga ini, `migrate:reset` membongkar skema dari yang
     * terbaru: migrasi customer credit dibongkar lebih dulu, dan baru
     * kemudian `down()` menolak — sehingga skema sudah setengah bongkar
     * ketika penolakan datang.
     *
     * Penjaga dipanggil pada event `MigrationsStarted` dengan metode
     * `down`, yaitu **sebelum** satu pun `down()` dijalankan. Bila
     * rollback yang diminta memang menyertakan M-7 atau M-12, pemeriksaan
     * prasyarat dijalankan lebih dulu dan penolakan terjadi tanpa
     * perubahan skema.
     *
     * @param  array<string, mixed>  $options
     */
    public static function jagaPerintahRollback(array $options = []): void
    {
        $nama = array_map(
            fn ($baris): string => (string) (is_array($baris) ? ($baris['migration'] ?? '') : ($baris->migration ?? '')),
            self::migrasiYangAkanDiRollback($options)
        );

        $sentuh = array_intersect($nama, [self::MIGRASI_M7, self::MIGRASI_M12]);

        if ($sentuh === []) {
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

        // `migrate:reset` membongkar **seluruh** migrasi yang sudah
        // dijalankan, bukan hanya batch terakhir. Perintahnya tidak
        // mengirim opsi step/batch sama sekali, sehingga ketiadaan kedua
        // kunci itu dipakai sebagai penanda reset penuh.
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
