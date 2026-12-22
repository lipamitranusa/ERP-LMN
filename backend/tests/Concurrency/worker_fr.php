<?php

/**
 * Worker konkurensi Batch FR (penutupan tahunan).
 *
 * Dijalankan sebagai **proses PHP terpisah** — seperti `worker_c3a.php`
 * (C.3A). Pengujian konkurensi di dalam satu proses PHP tidak menguji
 * apa pun: dua permintaan dalam satu proses selalu diserialisasi, jadi
 * perebutan kunci baris tidak pernah terjadi.
 *
 * ## Skenario
 *
 *   - `tutup_tahun` — menutup tahun buku (jurnal penutup + kunci periode)
 *   - `post_jurnal` — memposting jurnal biasa ke bulan penutup
 *
 * ## Aturan yang dijaga worker ini
 *
 *   1. **Identitas database diverifikasi sebelum tindakan apa pun.**
 *   2. **Barrier.** Semua worker menunggu file barrier yang sama.
 *   3. **Hasil ditulis per worker** ke file terpisah.
 *   4. **Tidak ada kredensial di artefak.**
 *
 * Pemakaian:
 *
 *   php tests/Concurrency/worker_fr.php <payload.json>
 */

use App\Services\Keuangan\AccountingService;
use App\Services\Keuangan\PenutupanTahunService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$payloadPath = $argv[1] ?? null;

if ($payloadPath === null || ! is_file($payloadPath)) {
    fwrite(STDERR, "Payload worker tidak ditemukan.\n");

    exit(2);
}

$payload = json_decode((string) file_get_contents($payloadPath), true);

if (! is_array($payload)) {
    fwrite(STDERR, "Payload worker bukan JSON yang valid.\n");

    exit(2);
}

/**
 * @param  array<string, mixed>  $hasil
 */
function tulisHasil(string $path, array $hasil): void
{
    file_put_contents($path, json_encode($hasil, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

$resultPath = (string) ($payload['result'] ?? '');
$readyPath = (string) ($payload['ready'] ?? '');
$barrierPath = (string) ($payload['barrier'] ?? '');
$timeoutMs = (int) ($payload['timeout_ms'] ?? 30000);

$hasil = [
    'worker' => $payload['worker'] ?? '?',
    'skenario' => $payload['skenario'] ?? '?',
    'status' => 'gagal',
    'pesan' => '',
    'identitas_database' => null,
    'durasi_ms' => 0,
];

$mulai = microtime(true);

try {
    // ── Bootstrap aplikasi ────────────────────────────────────────────
    require __DIR__.'/../../vendor/autoload.php';

    $app = require_once __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    if ($app->configurationIsCached()) {
        $hasil['status'] = 'konfigurasi_ter_cache';
        $hasil['pesan'] = 'Konfigurasi ter-cache terdeteksi; worker berhenti sebelum menyentuh database.';
        $hasil['durasi_ms'] = (int) round((microtime(true) - $mulai) * 1000);

        tulisHasil($resultPath, $hasil);

        exit(5);
    }

    // ── Konfigurasi koneksi sesuai payload ───────────────────────────
    $koneksi = (array) $payload['db'];
    $driver = (string) $koneksi['driver'];

    $konfigurasi = [
        'driver' => $driver,
        'host' => $koneksi['host'],
        'port' => $koneksi['port'],
        'database' => $koneksi['database'],
        'username' => $koneksi['username'],
        'password' => $koneksi['password'],
        'prefix' => '',
        'strict' => true,
    ];

    if ($driver === 'mysql') {
        $konfigurasi['charset'] = 'utf8mb4';
        $konfigurasi['collation'] = 'utf8mb4_unicode_ci';
    }

    config([
        'database.default' => 'fr_worker',
        'database.connections.fr_worker' => $konfigurasi,
    ]);

    DB::purge('fr_worker');

    // ── Verifikasi identitas database yang benar-benar terhubung ─────
    $pdo = DB::connection('fr_worker')->getPdo();

    $namaDatabase = $driver === 'pgsql'
        ? $pdo->query('SELECT current_database()')->fetchColumn()
        : $pdo->query('SELECT DATABASE()')->fetchColumn();

    $namaHost = $driver === 'pgsql'
        ? $pdo->query('SELECT inet_server_addr()')->fetchColumn()
        : $pdo->query('SELECT @@hostname')->fetchColumn();

    $portTerhubung = $driver === 'pgsql'
        ? (int) $pdo->query('SELECT inet_server_port()')->fetchColumn()
        : (int) $pdo->query('SELECT @@port')->fetchColumn();

    $hasil['identitas_database'] = [
        'driver' => $driver,
        'database' => (string) $namaDatabase,
        'host' => (string) $namaHost,
        'port' => $portTerhubung,
        'server_version' => (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
    ];

    $databaseHarapan = (string) ($payload['expected_database'] ?? '');

    if ((string) $namaDatabase !== $databaseHarapan) {
        $hasil['status'] = 'identitas_database_salah';
        $hasil['pesan'] = sprintf(
            'Worker terhubung ke database "%s", bukan "%s". Tindakan dibatalkan.',
            (string) $namaDatabase,
            $databaseHarapan,
        );
        $hasil['durasi_ms'] = (int) round((microtime(true) - $mulai) * 1000);

        tulisHasil($resultPath, $hasil);

        exit(3);
    }

    // ── Tanda siap, lalu tunggu barrier ───────────────────────────────
    if ($readyPath !== '') {
        file_put_contents($readyPath, (string) ($payload['worker'] ?? '?').':'.getmypid());
    }

    $batas = microtime(true) + ($timeoutMs / 1000);

    while (! is_file($barrierPath)) {
        if (microtime(true) > $batas) {
            $hasil['status'] = 'barrier_kedaluwarsa';
            $hasil['pesan'] = 'Worker menunggu barrier terlalu lama.';
            $hasil['durasi_ms'] = (int) round((microtime(true) - $mulai) * 1000);

            tulisHasil($resultPath, $hasil);

            exit(4);
        }

        usleep(20000);
    }

    // ── Konteks tenant ───────────────────────────────────────────────
    $lembagaId = (string) $payload['lembaga_id'];
    $aktorId = isset($payload['actor_id']) && $payload['actor_id'] !== ''
        ? (string) $payload['actor_id']
        : null;

    session(['lembaga_id' => $lembagaId]);

    $skenario = (string) $payload['skenario'];

    switch ($skenario) {
        case 'tutup_tahun':
            $hasil['status'] = 'sukses';
            $hasil['pesan'] = 'Penutupan tahun buku diproses.';

            $hasilTutup = app(PenutupanTahunService::class)->tutupTahun([
                'tahun' => (int) $payload['tahun'],
                'periode_awal' => (string) $payload['periode_awal'],
                'periode_akhir' => (string) $payload['periode_akhir'],
                'tanggal' => (string) $payload['tanggal'],
                'pemetaan_ekuitas' => (array) $payload['pemetaan_ekuitas'],
                'userId' => $aktorId,
            ]);

            $hasil['rincian'] = [
                'berhasil' => (bool) ($hasilTutup['success'] ?? false),
                'idempotent' => (bool) ($hasilTutup['idempotent'] ?? false),
                'tanpa_jurnal' => (bool) ($hasilTutup['tanpa_jurnal'] ?? false),
                'jurnal_id' => (string) ($hasilTutup['jurnal']->id ?? ''),
                'jurnal_nomor' => (string) ($hasilTutup['jurnal']->nomor ?? ''),
                'pesan' => (string) ($hasilTutup['message'] ?? ($hasilTutup['error'] ?? '')),
                'blocker' => array_map(fn ($b) => (string) $b, (array) ($hasilTutup['blocker'] ?? [])),
            ];

            // Status 'sukses' berarti prosesnya selesai tanpa galat —
            // keputusan_close sendiri ada di `rincian.berhasil`.
            break;

        case 'post_jurnal':
            $hasil['status'] = 'sukses';
            $hasil['pesan'] = 'Posting jurnal diproses.';

            try {
                $hasilJurnal = app(AccountingService::class)->createJurnal([
                    'details' => (array) $payload['details'],
                    'tanggal' => (string) $payload['tanggal'],
                    'keterangan' => (string) ($payload['keterangan'] ?? 'Jurnal uji konkurensi FR'),
                    'userId' => $aktorId,
                ]);

                $hasil['rincian'] = [
                    'berhasil' => (bool) ($hasilJurnal['success'] ?? false),
                    'jurnal_id' => (string) ($hasilJurnal['jurnal']->id ?? ''),
                    'jurnal_nomor' => (string) ($hasilJurnal['jurnal']->nomor ?? ''),
                    'pesan' => (string) ($hasilJurnal['error'] ?? ''),
                ];
            } catch (Throwable $e) {
                // Posting ke periode tertutup ditolak dengan exception —
                // itu hasil sah, bukan kegagalan worker.
                $hasil['rincian'] = [
                    'berhasil' => false,
                    'jurnal_id' => '',
                    'jurnal_nomor' => '',
                    'pesan' => $e->getMessage(),
                    'kelas_exceptions' => $e::class,
                ];
            }

            break;

        default:
            throw new RuntimeException('Skenario worker tidak dikenal: '.$skenario);
    }

    if (($hasil['status'] ?? '') === 'sukses') {
        $hasil['pesan'] = $hasil['pesan'] ?: 'Tindakan berhasil.';
    }
} catch (Throwable $e) {
    $hasil['status'] = 'ditolak';
    $hasil['pesan'] = $e->getMessage();
    $hasil['kelas_exceptions'] = $e::class;
} finally {
    $hasil['durasi_ms'] = (int) round((microtime(true) - $mulai) * 1000);

    if ($resultPath !== '') {
        tulisHasil($resultPath, $hasil);
    }
}

exit($hasil['status'] === 'sukses' ? 0 : 1);
