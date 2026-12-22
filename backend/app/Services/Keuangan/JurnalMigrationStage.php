<?php

namespace App\Services\Keuangan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Mekanisme migrasi bertahap untuk penomoran jurnal (Batch B.1).
 *
 * `php artisan migrate --force` menjalankan **semua** migrasi yang masih
 * pending. Untuk rantai migrasi penomoran jurnal itu berbahaya: operator
 * bisa bermaksud menjalankan tahap expand saja, tetapi perintah tersebut
 * sekaligus menjalankan tahap contract — melepas unique global sebelum
 * kode tenant ditetapkan.
 *
 * kelas ini membagi rantai migrasi menjadi tahap yang eksplisit, berurutan,
 * dan saling bergantung. Setiap tahap:
 *
 * 1. hanya menjalankan **satu** berkas migrasi (bukan seluruh direktori);
 * 2. menolak jalan bila tahap sebelumnya belum terpasang;
 * 3. menjalankan pemeriksaan prasyarat khusus tahap tersebut sebelum DDL;
 * 4. dicatat di tabel `migrations` oleh Migrator Laravel, sehingga status
 *    migrasi tetap konsisten dengan `php artisan migrate:status`.
 *
 * Tahap `contract` adalah satu-satunya tahap yang mengubah semantik
 * keunikan, dan tahap tersebut menolak jalan selama masih ada tenant
 * pemilik jurnal historis yang belum punya kode penomoran.
 */
final class JurnalMigrationStage
{
    /**
     * Tahap migrasi penomoran jurnal, berurutan.
     *
     * Setiap entri: nama tahap => berkas migrasi.
     *
     * @var array<string, string>
     */
    public const TAHAP = [
        'kode_tenant' => '2026_11_30_113420_add_kode_penomoran_jurnal_to_lembaga_table.php',
        'counter' => '2026_11_30_113421_create_jurnal_nomor_urut_table.php',
        'protect' => '2026_12_01_090000_protect_jurnal_nomor_urut_monotonic.php',
        'unique' => '2026_11_30_113422_add_unique_lembaga_id_nomor_to_jurnal_umum_table.php',
        'contract' => '2026_11_30_113423_drop_global_unique_nomor_from_jurnal_umum_table.php',
    ];

    /**
     * Tahap yang mengubah semantik keunikan — butuh persetujuan penuh.
     */
    public const TAHAP_KRITIS = ['contract'];

    /**
     * Daftar nama tahap dalam urutan eksekusi.
     *
     * @return list<string>
     */
    public static function urutan(): array
    {
        return array_keys(self::TAHAP);
    }

    /**
     * Tahap-tahap yang harus sudah terpasang sebelum tahap ini boleh jalan.
     *
     * @return list<string>
     */
    public static function prasyaratStage(string $tahap): array
    {
        $urutan = self::urutan();
        $posisi = array_search($tahap, $urutan, true);

        if ($posisi === false) {
            throw new RuntimeException("Tahap migrasi tidak dikenal: {$tahap}.");
        }

        return array_slice($urutan, 0, $posisi);
    }

    /**
     * Nama migrasi (tanpa ekstensi) untuk sebuah tahap.
     */
    public static function namaMigrasi(string $tahap): string
    {
        if (! isset(self::TAHAP[$tahap])) {
            throw new RuntimeException("Tahap migrasi tidak dikenal: {$tahap}.");
        }

        return pathinfo(self::TAHAP[$tahap], PATHINFO_FILENAME);
    }

    /**
     * Absolute path berkas migrasi sebuah tahap.
     */
    public static function pathMigrasi(string $tahap): string
    {
        if (! isset(self::TAHAP[$tahap])) {
            throw new RuntimeException("Tahap migrasi tidak dikenal: {$tahap}.");
        }

        return database_path('migrations/'.self::TAHAP[$tahap]);
    }

    /**
     * Status setiap tahap: sudah terpasang atau masih pending.
     *
     * @return array<string, array{file: string, nama: string, terpasang: bool, batch: int|null}>
     */
    public static function status(): array
    {
        $sudah = self::namaMigrasiTerpasang();
        $hasil = [];

        foreach (self::TAHAP as $tahap => $file) {
            $nama = pathinfo($file, PATHINFO_FILENAME);
            $hasil[$tahap] = [
                'file' => $file,
                'nama' => $nama,
                // `namaMigrasiTerpasang()` memetakan nama migrasi => nomor
                // batch, jadi keberadaannya harus dicek pada kuncinya.
                // Memakai `in_array` pada nilainya akan selalu salah: yang
                // tersimpan adalah nomor batch, bukan nama migrasi.
                'terpasang' => array_key_exists($nama, $sudah),
                'batch' => $sudah[$nama] ?? null,
            ];
        }

        return $hasil;
    }

    /**
     * @return array<string, int> nama migrasi => nomor batch
     */
    public static function namaMigrasiTerpasang(): array
    {
        try {
            $rows = DB::table('migrations')->where('migration', 'like', '2026_11_30_1134%')
                ->orWhere('migration', 'like', '2026_12_01_090000%')
                ->get();
        } catch (\Throwable) {
            return [];
        }

        $hasil = [];

        foreach ($rows as $row) {
            $hasil[(string) $row->migration] = (int) $row->batch;
        }

        return $hasil;
    }

    /**
     * Pastikan tahap ini boleh dijalankan: berkas ada, tahap sebelumnya sudah
     * terpasang, dan prasyarat khusus tahap terpenuhi.
     *
     * @return array{siap: bool, alasan: list<string>, tenant_tanpa_kode: list<string>}
     */
    public static function periksa(string $tahap): array
    {
        $alasan = [];
        $path = self::pathMigrasi($tahap);

        if (! is_file($path)) {
            $alasan[] = "berkas migrasi tidak ditemukan: {$path}";

            return ['siap' => false, 'alasan' => $alasan, 'tenant_tanpa_kode' => []];
        }

        $status = self::status();

        foreach (self::prasyaratStage($tahap) as $prasyarat) {
            if (! $status[$prasyarat]['terpasang']) {
                $alasan[] = "tahap prasyarat belum terpasang: {$prasyarat}";
            }
        }

        if ($status[$tahap]['terpasang']) {
            $alasan[] = "tahap sudah terpasang: {$tahap}";
        }

        $tenantTanpaKode = [];

        if ($tahap === 'contract') {
            $tenantTanpaKode = self::tenantPemilikJurnalTanpaKode();

            if ($tenantTanpaKode !== []) {
                $alasan[] = 'tenant pemilik jurnal historis belum punya kode penomoran: '
                    .implode(', ', $tenantTanpaKode);
            }

            if (! self::indexAda('jurnal_umum', 'jurnal_umum_lembaga_id_nomor_unique')) {
                $alasan[] = 'unique komposit (lembaga_id, nomor) belum aktif';
            }

            if (! Schema::hasTable('jurnal_nomor_urut')) {
                $alasan[] = 'tabel counter jurnal_nomor_urut belum ada';
            }
        }

        if ($tahap === 'protect' && ! Schema::hasTable('jurnal_nomor_urut')) {
            $alasan[] = 'tabel counter jurnal_nomor_urut belum ada';
        }

        if ($tahap === 'unique' && ! Schema::hasColumn('lembaga', 'kode_penomoran_jurnal')) {
            // Unique komposit tidak bergantung pada kode tenant, tetapi
            // tahap `kode_tenant` memang prasyaratnya — sudah dicek di atas.
            $alasan[] = 'kolom kode penomoran jurnal belum ada';
        }

        return [
            'siap' => $alasan === [],
            'alasan' => $alasan,
            'tenant_tanpa_kode' => $tenantTanpaKode,
        ];
    }

    /**
     * Daftar tenant yang memiliki jurnal historis tetapi belum punya kode
     * penomoran jurnal.
     *
     * @return list<string>
     */
    public static function tenantPemilikJurnalTanpaKode(): array
    {
        if (! Schema::hasTable('lembaga') || ! Schema::hasColumn('lembaga', 'kode_penomoran_jurnal')) {
            return ['<kolom kode penomoran jurnal belum ada>'];
        }

        if (! Schema::hasTable('jurnal_umum')) {
            return [];
        }

        return DB::table('lembaga')
            ->leftJoin('jurnal_umum', 'jurnal_umum.lembaga_id', '=', 'lembaga.id')
            ->whereNull('lembaga.kode_penomoran_jurnal')
            ->whereNotNull('jurnal_umum.id')
            ->distinct()
            ->pluck('lembaga.id')
            ->all();
    }

    /**
     * Jalankan satu tahap: hanya berkas migrasi tahap tersebut.
     *
     * @param  bool  $pretend  true = hanya tampilkan rencana (dry-run).
     */
    public static function jalankan(string $tahap, bool $pretend = false): void
    {
        $periksa = self::periksa($tahap);

        if (! $periksa['siap']) {
            throw new RuntimeException(
                "Tahap {$tahap} tidak boleh dijalankan: ".implode('; ', $periksa['alasan'])
            );
        }

        $path = self::pathMigrasi($tahap);
        $migrator = app('migrator');
        $migrator->run([$path], ['pretend' => $pretend]);
    }

    /**
     * Apakah ada migrasi penomoran jurnal yang masih pending?
     */
    public static function adaPending(): bool
    {
        foreach (self::status() as $tahap) {
            if (! $tahap['terpasang']) {
                return true;
            }
        }

        return false;
    }

    public static function indexAda(string $tabel, string $index): bool
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            return count(DB::select('SHOW INDEX FROM '.$tabel.' WHERE Key_name = ?', [$index])) > 0;
        }

        if ($driver === 'pgsql') {
            $row = DB::selectOne(
                'SELECT count(*) as jml FROM pg_indexes WHERE tablename = ? AND indexname = ?',
                [$tabel, $index]
            );

            return (int) ($row->jml ?? 0) > 0;
        }

        return false;
    }

    /**
     * Nama migrasi pada tabel `migrations` (dipakai untuk tes).
     */
    public static function namaMigrasiDariBerkas(string $file): string
    {
        return pathinfo($file, PATHINFO_FILENAME);
    }
}
