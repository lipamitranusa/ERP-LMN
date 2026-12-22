<?php

namespace App\Services\Keuangan;

use App\Exceptions\JurnalRollbackException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pemeriksaan prasyarat rollback untuk migrasi penomoran jurnal (Batch B.1).
 *
 * Migrasi Batch B membentuk rantai kontrak:
 *
 *   113420 (expand: kolom kode tenant)
 *   113421 (expand: tabel counter)
 *   113422 (expand: unique komposit)
 *   113423 (contract: lepas unique global)
 *
 * Rollback berjalan dari yang terbaru. Bila salah satu `down()` berjalan
 * sementara bukti penerbitan sudah ada, skema akan dibongkar sebagian:
 * unique global dipulihkan, unique komposit dilepas, lalu tabel counter
 * dihapus — sementara jurnal dan nomor terbitnya tetap ada. Data uangnya
 * utuh, tetapi skema tidak lagi konsisten dengan data tersebut.
 *
 * Gard ini dipanggil sebagai **langkah pertama** pada setiap `down()`,
 * sebelum DDL apa pun dieksekusi. Dengan begitu rollback yang tidak aman
 * ditolak tanpa menyentuh skema, counter, maupun data.
 *
 * Pemeriksaan bersifat read-only.
 */
final class JurnalRollbackGuard
{
    /**
     * Cakupan pemeriksaan yang menentukan subprocess mana yang memblokir
     * rollback.
     *
     * - `semua`: bukti penerbitan apa pun memblokir rollback mana pun.
     * - `kode_tenant`: tambahan, kode tenant yang sudah ditetapkan juga
     *   memblokir rollback kolom kode (memutus jejak identitas nomor).
     */
    public const CAKUPAN_SEMUA = 'semua';

    public const CAKUPAN_KODE_TENANT = 'kode_tenant';

    /**
     * Kumpulkan bukti penerbitan tanpa mengubah apa pun.
     *
     * @return array{
     *     nomor_baru: array{jumlah: int, contoh: string|null},
     *     counter: array{baris: int, terpakai: int, nilai_maks: int},
     *     tenant_berkode: int,
     *     duplikat_global: int,
     *     blokir: list<string>,
     *     blokir_kode_tenant: list<string>
     * }
     */
    public static function periksa(): array
    {
        $nomorBaru = ['jumlah' => 0, 'contoh' => null];
        $counter = ['baris' => 0, 'terpakai' => 0, 'nilai_maks' => 0];
        $tenantBerkode = 0;
        $duplikatGlobal = 0;
        $blokir = [];
        $blokirKodeTenant = [];

        // 1. Nomor jurnal berformat baru (4 pemisah) — bukti bahwa format
        //    penomoran baru sudah dipakai dan tidak boleh dilacak balik.
        if (Schema::hasTable('jurnal_umum') && Schema::hasColumn('jurnal_umum', 'nomor')) {
            $contoh = DB::table('jurnal_umum')
                ->whereRaw("(LENGTH(nomor) - LENGTH(REPLACE(nomor, '/', ''))) >= 4")
                ->value('nomor');

            $nomorBaru['jumlah'] = (int) DB::table('jurnal_umum')
                ->whereRaw("(LENGTH(nomor) - LENGTH(REPLACE(nomor, '/', ''))) >= 4")
                ->count();
            $nomorBaru['contoh'] = $contoh === null ? null : (string) $contoh;

            if ($nomorBaru['jumlah'] > 0) {
                $blokir[] = "ada {$nomorBaru['jumlah']} jurnal berformat penomoran baru "
                    .'(kode tenant pada nomor) — identitas nomor sudah dipakai dan tidak boleh dilacak balik';
            }
        }

        // 2. Riwayat counter sekuens — bukti nomor pernah dialokasikan.
        if (Schema::hasTable('jurnal_nomor_urut')) {
            $counter['baris'] = (int) DB::table('jurnal_nomor_urut')->count();
            $counter['terpakai'] = (int) DB::table('jurnal_nomor_urut')
                ->where('nomor_urut', '>', 0)->count();
            $counter['nilai_maks'] = (int) (DB::table('jurnal_nomor_urut')->max('nomor_urut') ?? 0);

            if ($counter['terpakai'] > 0) {
                $blokir[] = "tabel counter berisi {$counter['terpakai']} partisi yang sudah dipakai "
                    ."(nilai tertinggi {$counter['nilai_maks']}) — riwayat penerbitan nomor tidak boleh dibuang";
            }
        }

        // 3. Kode tenant yang sudah ditetapkan — kolom kode sudah bermakna.
        if (Schema::hasTable('lembaga') && Schema::hasColumn('lembaga', 'kode_penomoran_jurnal')) {
            $tenantBerkode = (int) DB::table('lembaga')
                ->whereNotNull('kode_penomoran_jurnal')
                ->where('kode_penomoran_jurnal', '<>', '')
                ->count();

            if ($tenantBerkode > 0) {
                $blokirKodeTenant[] = "{$tenantBerkode} tenant sudah memiliki kode penomoran jurnal "
                    .'— menghapus kolom memutus jejak identitas nomor yang sudah dipakai';
            }
        }

        // 4. Konflik unique global — nomor sama di tenant berbeda.
        if (Schema::hasTable('jurnal_umum') && Schema::hasColumn('jurnal_umum', 'nomor')) {
            $duplikatGlobal = (int) DB::table('jurnal_umum')
                ->select('nomor', DB::raw('COUNT(*) as jml'))
                ->groupBy('nomor')
                ->havingRaw('COUNT(*) > 1')
                ->count();

            if ($duplikatGlobal > 0) {
                $blokir[] = "ada {$duplikatGlobal} nomor jurnal bentrok lintas tenant "
                    .'— unique global tidak dapat dipulihkan tanpa satu nomor hilang';
            }
        }

        return [
            'nomor_baru' => $nomorBaru,
            'counter' => $counter,
            'tenant_berkode' => $tenantBerkode,
            'duplikat_global' => $duplikatGlobal,
            'blokir' => $blokir,
            'blokir_kode_tenant' => $blokirKodeTenant,
        ];
    }

    /**
     * Pastikan rollback boleh berjalan. Melempar exception bila ada bukti
     * penerbitan yang membuat rollback tidak aman.
     *
     * Panggil sebagai langkah pertama pada setiap `down()` — sebelum DDL.
     */
    public static function assertRollbackAman(string $cakupan = self::CAKUPAN_SEMUA): void
    {
        $hasil = self::periksa();

        $alasan = $hasil['blokir'];

        if ($cakupan === self::CAKUPAN_KODE_TENANT) {
            $alasan = array_merge($alasan, $hasil['blokir_kode_tenant']);
        }

        if ($alasan === []) {
            return;
        }

        throw new JurnalRollbackException(
            'Rollback ditolak sebelum perubahan skema apa pun: '.implode('; ', $alasan).'. '
            .'Skema, counter, dan data jurnal tidak diubah. Rollback yang aman hanya mungkin '
            .'sebelum penerbitan nomor format baru dimulai.'
        );
    }

    /**
     * Ringkasan singkat untuk ditampilkan ke operator.
     */
    public static function ringkas(): array
    {
        $hasil = self::periksa();

        return [
            'aman' => $hasil['blokir'] === [] && $hasil['blokir_kode_tenant'] === [],
            'nomor_baru' => $hasil['nomor_baru'],
            'counter' => $hasil['counter'],
            'tenant_berkode' => $hasil['tenant_berkode'],
            'duplikat_global' => $hasil['duplikat_global'],
            'alasan' => array_merge($hasil['blokir'], $hasil['blokir_kode_tenant']),
        ];
    }

    /**
     * Penjaga perintah rollback biasa (`migrate:rollback`, `migrate:reset`).
     *
     * Tanpa penjaga ini, `migrate:reset` membongkar skema dari yang
     * terbaru: migrasi-migrasi yang lebih baru dibongkar lebih dulu, dan
     * baru kemudian `down()` migrasi penomoran menolak — sehingga skema
     * sudah setengah dibongkar ketika penolakan datang.
     *
     * Penjaga dipanggil pada event `MigrationsStarted` dengan metode
     * `down`, yaitu **sebelum** satu pun `down()` dijalankan. Bila
     * rollback yang diminta memang menyertakan migrasi penomoran jurnal,
     * pemeriksaan prasyarat dijalankan lebih dulu dan penolakan terjadi
     * tanpa perubahan skema.
     *
     * Rollback yang tidak menyertakan migrasi penomoran (mis. hanya satu
     * migrasi lama yang lain) tidak tersentuh — membongkar tabel lain
     * tidak menyentuh skema penomoran.
     *
     * @param  array<string, mixed>  $options
     */
    public static function jagaPerintahRollback(array $options = []): void
    {
        if (! class_exists(JurnalMigrationStage::class)) {
            return;
        }

        $petaTahap = [];

        foreach (JurnalMigrationStage::TAHAP as $tahap => $file) {
            $petaTahap[pathinfo($file, PATHINFO_FILENAME)] = $tahap;
        }

        $akanDiRollback = self::migrasiYangAkanDiRollback($options);

        if ($akanDiRollback === []) {
            return;
        }

        $nama = array_map(
            fn ($baris): string => (string) (is_array($baris) ? ($baris['migration'] ?? '') : ($baris->migration ?? '')),
            $akanDiRollback
        );

        $tahapTersentuh = [];

        foreach ($nama as $namaMigrasi) {
            if (isset($petaTahap[$namaMigrasi])) {
                $tahapTersentuh[] = $petaTahap[$namaMigrasi];
            }
        }

        if ($tahapTersentuh === []) {
            return;
        }

        // Bila tahap `kode_tenant` ikut tersentuh, pemeriksaan harus
        // memakai cakupan terlebar: kode tenant yang sudah ditetapkan
        // ikut menjadi penghalang, karena menghapus kolom kode memutus
        // jejak identitas nomor.
        $cakupan = in_array('kode_tenant', $tahapTersentuh, true)
            ? self::CAKUPAN_KODE_TENANT
            : self::CAKUPAN_SEMUA;

        self::assertRollbackAman($cakupan);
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
