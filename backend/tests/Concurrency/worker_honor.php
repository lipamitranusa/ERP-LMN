<?php

/**
 * Worker konkurensi Batch C.4 — honor (entitlement & pembayaran).
 *
 * Dijalankan sebagai **proses PHP terpisah**. Yang diuji di sini adalah
 * perebutan kunci baris di mesin database, jadi pemisahan proses itu wajib:
 * dua permintaan dalam satu proses akan selalu diserialisasi dan tidak akan
 * pernah benar-benar berebut.
 *
 * ## Aturan yang dijaga worker ini
 *
 *   1. **Identitas database diverifikasi sebelum tindakan apa pun.** Worker
 *      membaca nama database yang benar-benar terhubung dan membandingkannya
 *      dengan nama yang diharapkan. Kalau berbeda, worker berhenti tanpa
 *      menyentuh data apa pun — ini yang mencegah pengujian konkurensi
 *      tanpa sengaja berjalan di database pengembangan atau produksi.
 *   2. **Barrier.** Semua worker menunggu file barrier yang sama, sehingga
 *      aksi mereka benar-benar berebut.
 *   3. **Tidak ada kredensial yang ditulis.** Yang ditulis ke disk hanya
 *      pesan galat, nama skenario, dan identitas database.
 *
 * Pemakaian:
 *
 *   php tests/Concurrency/worker_honor.php <payload.json>
 */

use App\Models\LedgerEntry;
use App\Services\Keuangan\ApHonorService;
use App\Services\Keuangan\HonorEntitlementService;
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

    // `charset` hanya berlaku untuk MySQL; pada PostgreSQL Laravel
    // memakainya sebagai `client_encoding` dan `utf8mb4` bukan nama
    // encoding yang sah di sana.
    if ($driver === 'mysql') {
        $konfigurasi['charset'] = 'utf8mb4';
        $konfigurasi['collation'] = 'utf8mb4_unicode_ci';
    }

    config([
        'database.default' => 'c4_worker',
        'database.connections.c4_worker' => $konfigurasi,
    ]);

    DB::purge('c4_worker');

    $pdo = DB::connection('c4_worker')->getPdo();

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

    if ((string) $namaDatabase !== (string) ($payload['expected_database'] ?? '')) {
        $hasil['status'] = 'identitas_database_salah';
        $hasil['pesan'] = sprintf(
            'Worker terhubung ke database "%s", bukan "%s". Tindakan dibatalkan.',
            (string) $namaDatabase,
            (string) ($payload['expected_database'] ?? ''),
        );
        $hasil['durasi_ms'] = (int) round((microtime(true) - $mulai) * 1000);

        tulisHasil($resultPath, $hasil);

        exit(3);
    }

    // Konteks tenant: layanan honor memakai session untuk pembatasan
    // tenant, jadi worker harus punya session yang sama dengan test induk.
    session(['lembaga_id' => (string) ($payload['lembaga_id'] ?? '')]);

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

    $skenario = (string) ($payload['skenario'] ?? '');
    // Kunci payload dari harness: `actor_id`.
    $aktorId = (string) ($payload['actor_id'] ?? '');

    switch ($skenario) {
        case 'batal_entitlement':
            $entry = LedgerEntry::withoutGlobalScope('lembaga')->find((string) ($payload['ledger_entry_id'] ?? ''));
            if (! $entry) {
                $hasil['status'] = 'entitlement_hilang';
                $hasil['pesan'] = 'Entry honor tidak ditemukan.';
                break;
            }
            $hasil['sukses'] = app(HonorEntitlementService::class)
                ->cancelEntitlement($entry, $aktorId, (string) ($payload['alasan'] ?? 'Uji konkurensi'));
            $hasil['status'] = ($hasil['sukses']['success'] ?? false) ? 'sukses' : 'ditolak';
            $hasil['pesan'] = (string) ($hasil['sukses']['error'] ?? $hasil['sukses']['info'] ?? '');
            unset($hasil['sukses']);
            break;

        case 'batal_request':
            $hasil['sukses'] = app(ApHonorService::class)
                ->cancelPayment((string) ($payload['pembayaran_id'] ?? ''), $aktorId, (string) ($payload['alasan'] ?? 'Uji konkurensi'));
            $hasil['status'] = ($hasil['sukses']['success'] ?? false) ? 'sukses' : 'ditolak';
            $hasil['pesan'] = (string) ($hasil['sukses']['error'] ?? $hasil['sukses']['info'] ?? '');
            unset($hasil['sukses']);
            break;

        case 'setujui_request':
            $hasil['sukses'] = app(ApHonorService::class)
                ->approvePayment((string) ($payload['pembayaran_id'] ?? ''), $aktorId);
            $hasil['status'] = ($hasil['sukses']['success'] ?? false) ? 'sukses' : 'ditolak';
            $hasil['pesan'] = (string) ($hasil['sukses']['error'] ?? $hasil['sukses']['info'] ?? '');
            unset($hasil['sukses']);
            break;

        default:
            $hasil['status'] = 'skenario_tidak_dikenal';
            $hasil['pesan'] = 'Skenario worker tidak dikenal: '.$skenario;
    }
} catch (Throwable $e) {
    $hasil['status'] = 'galat';
    $hasil['pesan'] = $e->getMessage();
}

$hasil['durasi_ms'] = (int) round((microtime(true) - $mulai) * 1000);

tulisHasil($resultPath, $hasil);

exit($hasil['status'] === 'sukses' ? 0 : 1);
