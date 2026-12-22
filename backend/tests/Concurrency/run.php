<?php

/**
 * Harness konkurensi Batch B — driver.
 *
 * Menjalankan banyak proses worker terpisah (koneksi database sendiri)
 * dengan barrier sinkronisasi, lalu memverifikasi:
 *   - tidak ada nomor jurnal terbit yang duplikat,
 *   - tidak ada counter yang hilang (counter akhir = jumlah commit),
 *   - hanya satu baris counter per partisi,
 *   - tidak ada jurnal yatim / tidak seimbang.
 *
 * Pemakaian:
 *   DB_CONNECTION=mysql DB_DATABASE=... php tests/Concurrency/run.php \
 *       --scenario=1 --workers=10 --rounds=1
 */
$base = dirname(__DIR__, 2);

require $base.'/vendor/autoload.php';

$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Models\Coa;
use App\Models\KategoriJurnal;
use App\Models\Lembaga;
use App\Services\Keuangan\JurnalNomorService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$opsi = getopt('', ['scenario:', 'workers:', 'rounds:', 'out:', 'timeout:']);

$scenario = (int) ($opsi['scenario'] ?? 1);
$jumlahWorker = (int) ($opsi['workers'] ?? 10);
$jumlahRonde = (int) ($opsi['rounds'] ?? 1);
$timeout = (int) ($opsi['timeout'] ?? 180);
$workerScript = $base.'/tests/Concurrency/worker.php';

/**
 * Buat tenant beserta dua akun standar untuk posting jurnal.
 *
 * @return array{0: string, 1: string} id tenant dan kode penomoran
 */
function siapkanTenant(string $nama): array
{
    $lembaga = new Lembaga;
    $lembaga->forceFill(['id' => (string) Str::uuid(), 'nama' => $nama, 'status' => 'aktif']);
    $lembaga->save();

    session(['lembaga_id' => $lembaga->id]);

    foreach ([['1101', 'Kas Tunai', Coa::JENIS_AKTIVA_LANCAR, Coa::KELOMPOK_DEBIT],
        ['4101', 'Pendapatan Uji', Coa::JENIS_PENDAPATAN, Coa::KELOMPOK_KREDIT]] as [$kode, $namaCoa, $jenis, $kelompok]) {
        Coa::create([
            'id' => (string) Str::uuid(),
            'kode' => $kode,
            'nama' => $namaCoa,
            'jenis' => $jenis,
            'kelompok' => $kelompok,
            'is_aktif' => true,
            'urutan' => 0,
            'lembaga_id' => $lembaga->id,
        ]);
    }

    return [$lembaga->id, (string) $lembaga->kode_penomoran_jurnal];
}

/**
 * Jalankan sekumpulan worker paralel dengan barrier bersama.
 *
 * @param  list<array<string, string>>  $spesifikasi  argumen worker per proses
 * @return array{hasil: list<array<string, mixed>>, durasi: float, timeout: bool}
 */
function jalankanWorker(array $spesifikasi, string $workerScript, string $base, int $timeout): array
{
    $mulai = microtime(true);
    $barrier = $mulai + 1.5;
    $proses = [];

    foreach ($spesifikasi as $idx => $argumen) {
        $perintah = [PHP_BINARY, $workerScript];

        foreach ($argumen as $kunci => $nilai) {
            $perintah[] = '--'.$kunci.'='.$nilai;
        }

        $perintah[] = '--start='.$barrier;

        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $handle = proc_open($perintah, $descriptor, $pipe, $base);

        if (! is_resource($handle)) {
            fwrite(STDERR, "gagal menjalankan worker {$idx}\n");
            exit(3);
        }

        fclose($pipe[0]);
        stream_set_blocking($pipe[1], false);
        stream_set_blocking($pipe[2], false);

        $proses[$idx] = ['handle' => $handle, 'pipe' => $pipe, 'out' => '', 'err' => ''];
    }

    $deadline = microtime(true) + $timeout;
    $habis = false;

    while (microtime(true) < $deadline) {
        $aktif = 0;

        foreach ($proses as $idx => $w) {
            $proses[$idx]['out'] .= (string) stream_get_contents($w['pipe'][1]);
            $proses[$idx]['err'] .= (string) stream_get_contents($w['pipe'][2]);

            if (proc_get_status($w['handle'])['running']) {
                $aktif++;
            }
        }

        if ($aktif === 0) {
            $habis = true;
            break;
        }

        usleep(20000);
    }

    foreach ($proses as $idx => $w) {
        $proses[$idx]['out'] .= (string) stream_get_contents($w['pipe'][1]);
        $proses[$idx]['err'] .= (string) stream_get_contents($w['pipe'][2]);
        proc_terminate($w['handle']);
        proc_close($w['handle']);
    }

    $hasil = [];

    foreach ($proses as $idx => $w) {
        $baris = trim($w['out']);
        $decoded = json_decode($baris, true);

        $hasil[] = is_array($decoded)
            ? $decoded
            : ['worker' => $idx, 'nomor' => [], 'error' => ['output tidak valid: '.$baris.' | stderr: '.$w['err']]];
    }

    return ['hasil' => $hasil, 'durasi' => microtime(true) - $mulai, 'timeout' => ! $habis];
}

/**
 * @return array{counter: int, baris: int}
 */
function hitungCounter(string $lembagaId, string $prefix, int $tahun, int $bulan): array
{
    $baris = DB::table('jurnal_nomor_urut')
        ->where('lembaga_id', $lembagaId)
        ->where('prefix', $prefix)
        ->where('tahun', $tahun)
        ->where('bulan', $bulan)
        ->get();

    return [
        'counter' => $baris->isEmpty() ? 0 : (int) $baris->first()->nomor_urut,
        'baris' => $baris->count(),
    ];
}

$laporan = [
    'driver' => DB::connection()->getDriverName(),
    'versi' => DB::selectOne('select version() as v')->v,
    'database' => DB::connection()->getDatabaseName(),
    'scenario' => $scenario,
    'worker_per_ronde' => $jumlahWorker,
    'ronde' => $jumlahRonde,
    'rincian' => [],
];

for ($ronde = 1; $ronde <= $jumlahRonde; $ronde++) {
    $sebelum = DB::table('jurnal_nomor_urut')->count();
    $spesifikasi = [];
    $meta = [];

    switch ($scenario) {
        case 1: // Counter belum ada — alokasi pertama bersamaan.
        case 9: // Inisialisasi bersamaan, tidak boleh ada baris counter ganda.
            [$tenant, $kode] = siapkanTenant('Skenario '.$scenario.' Ronde '.$ronde);

            for ($i = 0; $i < $jumlahWorker; $i++) {
                $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'JU', 'tanggal' => '2026-11-20', 'count' => 1, 'worker' => $i, 'mode' => 'post'];
            }

            $meta = ['tenant' => $tenant, 'kode' => $kode, 'prefix' => 'JU', 'tahun' => 2026, 'bulan' => 11, 'target' => $jumlahWorker];
            break;

        case 2: // Counter sudah ada — tidak boleh ada lost increment.
            [$tenant, $kode] = siapkanTenant('Skenario 2 Ronde '.$ronde);
            app(JurnalNomorService::class)->generate($tenant, 'JU', Carbon\Carbon::parse('2026-11-20'));

            for ($i = 0; $i < $jumlahWorker; $i++) {
                $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'JU', 'tanggal' => '2026-11-20', 'count' => 1, 'worker' => $i, 'mode' => 'post'];
            }

            $meta = ['tenant' => $tenant, 'kode' => $kode, 'prefix' => 'JU', 'tahun' => 2026, 'bulan' => 11, 'target' => $jumlahWorker + 1];
            break;

        case 3: // Beberapa tenant, prefix dan periode sama.
            for ($t = 0; $t < 3; $t++) {
                [$tenant, $kode] = siapkanTenant('Skenario 3 Tenant '.$t.' Ronde '.$ronde);
                $meta['tenant'.$t] = ['id' => $tenant, 'kode' => $kode];

                for ($i = 0; $i < $jumlahWorker; $i++) {
                    $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'JU', 'tanggal' => '2026-11-20', 'count' => 1, 'worker' => $t * 1000 + $i, 'mode' => 'post'];
                }
            }

            break;

        case 4: // Satu tenant, dua prefix.
            [$tenant, $kode] = siapkanTenant('Skenario 4 Ronde '.$ronde);

            // Kategori bkm supaya prefix BKM benar-benar dipakai jalur
            // produksi (AccountingService menurunkan prefix dari jenis kategori).
            $kategoriBkm = KategoriJurnal::create([
                'id' => (string) Str::uuid(),
                'nama' => 'Bukti Kas Masuk Uji',
                'jenis' => KategoriJurnal::JENIS_BKM,
                'urutan' => 0,
                'is_aktif' => true,
                'lembaga_id' => $tenant,
            ]);

            for ($i = 0; $i < $jumlahWorker; $i++) {
                $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'JU', 'tanggal' => '2026-11-20', 'count' => 1, 'worker' => $i, 'mode' => 'post'];
                $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'BKM', 'tanggal' => '2026-11-20', 'count' => 1, 'worker' => 1000 + $i, 'mode' => 'post', 'kategori' => $kategoriBkm->id];
            }

            $meta = ['tenant' => $tenant, 'kode' => $kode];
            break;

        case 5: // Satu tenant, dua bulan.
            [$tenant, $kode] = siapkanTenant('Skenario 5 Ronde '.$ronde);

            for ($i = 0; $i < $jumlahWorker; $i++) {
                $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'JU', 'tanggal' => '2026-11-20', 'count' => 1, 'worker' => $i, 'mode' => 'post'];
                $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'JU', 'tanggal' => '2026-12-01', 'count' => 1, 'worker' => 1000 + $i, 'mode' => 'post'];
            }

            $meta = ['tenant' => $tenant, 'kode' => $kode];
            break;

        case 6: // Transaksi sukses dan gagal bercampur.
            [$tenant, $kode] = siapkanTenant('Skenario 6 Ronde '.$ronde);

            for ($i = 0; $i < $jumlahWorker; $i++) {
                $mode = $i % 2 === 0 ? 'post' : 'fail';
                $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'JU', 'tanggal' => '2026-11-20', 'count' => 1, 'worker' => $i, 'mode' => $mode];
            }

            $meta = ['tenant' => $tenant, 'kode' => $kode, 'prefix' => 'JU', 'tahun' => 2026, 'bulan' => 11, 'target' => (int) ceil($jumlahWorker / 2)];
            break;

        case 7: // Ref identik bersamaan — hanya satu boleh committing.
            [$tenant, $kode] = siapkanTenant('Skenario 7 Ronde '.$ronde);
            $ref = (string) Str::uuid();

            for ($i = 0; $i < $jumlahWorker; $i++) {
                $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'JU', 'tanggal' => '2026-11-20', 'count' => 1, 'worker' => $i, 'mode' => 'ref', 'ref' => $ref];
            }

            $meta = ['tenant' => $tenant, 'kode' => $kode, 'ref' => $ref, 'prefix' => 'JU', 'tahun' => 2026, 'bulan' => 11, 'target' => 1];
            break;

        case 8: // Tutup periode bersamaan dengan posting.
            // Periode lampau (Oktober 2026) — periode berjalan tidak boleh ditutup.
            [$tenant, $kode] = siapkanTenant('Skenario 8 Ronde '.$ronde);
            $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'JU', 'tanggal' => '2026-10-20', 'count' => 1, 'worker' => 0, 'mode' => 'tutup'];

            for ($i = 1; $i < $jumlahWorker; $i++) {
                $spesifikasi[] = ['tenant' => $tenant, 'prefix' => 'JU', 'tanggal' => '2026-10-20', 'count' => 1, 'worker' => $i, 'mode' => 'post'];
            }

            $meta = ['tenant' => $tenant, 'kode' => $kode];
            break;

        default:
            fwrite(STDERR, "scenario tidak dikenal\n");
            exit(2);
    }

    $hasil = jalankanWorker($spesifikasi, $workerScript, $base, $timeout);

    $semuaNomor = [];
    $semuaError = [];

    foreach ($hasil['hasil'] as $h) {
        foreach ($h['nomor'] ?? [] as $n) {
            $semuaNomor[] = $n;
        }

        foreach ($h['error'] ?? [] as $e) {
            $semuaError[] = $e;
        }
    }

    $duplikat = array_values(array_diff_assoc($semuaNomor, array_unique($semuaNomor)));

    $rincian = [
        'ronde' => $ronde,
        'durasi_detik' => round($hasil['durasi'], 2),
        'timeout' => $hasil['timeout'],
        'worker' => count($spesifikasi),
        'nomor_terbit' => count($semuaNomor),
        'nomor_duplikat' => count($duplikat),
        'contoh_duplikat' => array_slice($duplikat, 0, 5),
        'error_worker' => count($semuaError),
        'contoh_error' => array_slice($semuaError, 0, 5),
        'counter_baris_sebelum' => $sebelum,
        'counter_baris_sesudah' => DB::table('jurnal_nomor_urut')->count(),
    ];

    if (isset($meta['tenant'], $meta['prefix'])) {
        $hitung = hitungCounter($meta['tenant'], $meta['prefix'], $meta['tahun'], $meta['bulan']);
        $rincian['counter_nilai'] = $hitung['counter'];
        $rincian['counter_baris_partisi'] = $hitung['baris'];
        $rincian['target_counter'] = $meta['target'] ?? null;
        $rincian['counter_sesuai_target'] = isset($meta['target']) ? ($hitung['counter'] === $meta['target']) : null;
    }

    if ($scenario === 3) {
        foreach (['tenant0', 'tenant1', 'tenant2'] as $kunci) {
            if (! isset($meta[$kunci])) {
                continue;
            }

            $hitung = hitungCounter($meta[$kunci]['id'], 'JU', 2026, 11);
            $rincian['counter_'.$kunci] = $hitung['counter'];
            $rincian['counter_'.$kunci.'_sesuai'] = $hitung['counter'] === $jumlahWorker;
        }
    }

    if ($scenario === 4) {
        foreach (['JU', 'BKM'] as $prefix) {
            $hitung = hitungCounter($meta['tenant'], $prefix, 2026, 11);
            $rincian['counter_'.$prefix] = $hitung['counter'];
            $rincian['counter_'.$prefix.'_sesuai'] = $hitung['counter'] === $jumlahWorker;
        }
    }

    if ($scenario === 5) {
        foreach ([['JU', 2026, 11], ['JU', 2026, 12]] as [$prefix, $tahun, $bulan]) {
            $hitung = hitungCounter($meta['tenant'], $prefix, $tahun, $bulan);
            $rincian["counter_{$tahun}_{$bulan}"] = $hitung['counter'];
            $rincian["counter_{$tahun}_{$bulan}_sesuai"] = $hitung['counter'] === $jumlahWorker;
        }
    }

    if ($scenario === 7) {
        $jumlahRef = DB::table('jurnal_umum')->where('ref_type', 'uji_konkurensi')->where('ref_id', $meta['ref'])->count();
        $rincian['jurnal_dengan_ref'] = $jumlahRef;
        $rincian['idempoten'] = $jumlahRef === 1;
    }

    if ($scenario === 8) {
        $periode = DB::table('periode_tutup')->where('lembaga_id', $meta['tenant'])->where('tahun', 2026)->where('bulan', 10)->value('status');
        $rincian['status_periode'] = $periode;
        $rincian['jurnal_diperiode_tutup'] = $periode === 'tertutup'
            ? DB::table('jurnal_umum')->where('lembaga_id', $meta['tenant'])->where('tanggal', '2026-10-20')->count()
            : 0;
    }

    // Integritas keuangan: header seimbang, tidak ada jurnal yatim.
    $rincian['jurnal_tidak_seimbang'] = DB::table('jurnal_umum')
        ->whereRaw('ABS(total_debit - total_kredit) > 0.009')
        ->count();
    $rincian['jurnal_tanpa_detail'] = DB::table('jurnal_umum')
        ->whereNotExists(function ($q) {
            $q->select(DB::raw(1))->from('jurnal_umum_detail')
                ->whereColumn('jurnal_umum_detail.jurnal_umum_id', 'jurnal_umum.id');
        })
        ->count();

    $laporan['rincian'][] = $rincian;
}

$laporan['ringkasan'] = [
    'total_duplikat' => array_sum(array_column($laporan['rincian'], 'nomor_duplikat')),
    'total_timeout' => count(array_filter($laporan['rincian'], fn ($r) => $r['timeout'])),
];

$json = json_encode($laporan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
echo $json."\n";

if (! empty($opsi['out'])) {
    file_put_contents($opsi['out'], $json."\n");
}
