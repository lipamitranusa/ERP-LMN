<?php

/**
 * Worker konkurensi Batch C.2A.
 *
 * Dijalankan sebagai **proses PHP terpisah** — bukan thread, bukan
 * panggilan dalam satu proses. Yang diuji di sini adalah penguncian baris
 * yang benar-benar terjadi di mesin database, jadi pemisahan proses itu
 * wajib: dua permintaan dalam satu proses akan selalu diserialisasi oleh
 * event loop dan tidak akan pernah saling berebut kunci.
 *
 * ## Aturan yang dijaga worker ini
 *
 *   1. **Identitas database diverifikasi sebelum tindakan apa pun.** Worker
 *      membaca nama database yang benar-benar terhubung dan membandingkannya
 *      dengan nama yang diharapkan. Kalau berbeda, worker berhenti tanpa
 *      menyentuh data apa pun. Ini yang mencegah pengujian konkurensi
 *      tanpa sengaja berjalan di database pengembangan atau produksi.
 *   2. **Barrier.** Semua worker menunggu file barrier yang sama. File itu
 *      dibuat oleh test induk setelah semua worker siap, sehingga aksi
 *     mereka benar-benar berebut, bukan berjalan bergantian.
 *   3. **Hasil ditulis per worker** ke file terpisah, jadi tidak ada
 *      balapan penulisan antar worker.
 *
 * Pemakaian:
 *
 *   php tests/Concurrency/worker_reservasi.php <payload.json>
 *
 * Isi payload: lihat `CustomerCreditConcurrencyTest::payloadWorker()`.
 */

use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Services\Keuangan\CustomerCreditPostingService;
use App\Services\Keuangan\CustomerCreditReservationService;
use App\Services\Keuangan\Desimal;
use App\Services\Keuangan\PeriodeTutupService;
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
 * Tulis hasil worker — selalu dalam bentuk JSON, apa pun yang terjadi.
 *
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

    // Kalau konfigurasi ter-cache, panggilan `config()` di bawah tidak
    // berlaku dan worker bisa diam-diam memakai koneksi bawaan `.env`
    // — yang bisa mengarah ke database pengembangan. Karena itu worker
    // berhenti lebih dulu.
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

    // `charset` hanya berlaku untuk MySQL. Pada PostgreSQL Laravel
    // memakainya sebagai `client_encoding` di DSN, dan `utf8mb4` bukan
    // nama encoding yang sah di sana — koneksi akan ditolak sebelum
    // worker sempat menulis tanda "siap".
    if ($driver === 'mysql') {
        $konfigurasi['charset'] = 'utf8mb4';
        $konfigurasi['collation'] = 'utf8mb4_unicode_ci';
    }

    config([
        'database.default' => 'cc_worker',
        'database.connections.cc_worker' => $konfigurasi,
    ]);

    DB::purge('cc_worker');

    // ── Verifikasi identitas database yang benar-benar terhubung ─────
    $pdo = DB::connection('cc_worker')->getPdo();

    $namaDatabase = $driver === 'pgsql'
        ? $pdo->query('SELECT current_database()')->fetchColumn()
        : $pdo->query('SELECT DATABASE()')->fetchColumn();

    // Host dan port pada PostgreSQL dibaca lewat fungsi Address, bukan
    // `current_setting()`. `host` adalah parameter koneksi, bukan GUC, jadi
    // `current_setting('host')` selalu berakhir dengan error "unrecognized
    // configuration parameter" — padahal koneksi-nya sendiri sudah benar.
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

    // ── Tindakan yang dibentrokan ─────────────────────────────────────
    $lembagaId = (string) $payload['lembaga_id'];

    // Session tenant disetel eksplisit: beberapa layanan (mis.
    // `PeriodeTutupService`) membaca `session('lembaga_id')` dan akan
    // menolak bekerja tanpa konteks tenant. Scope global `lembaga`
    // ikut aktif karena itu.
    session(['lembaga_id' => $lembagaId]);

    $aktor = AkunPengguna::withoutGlobalScope('lembaga')->find($payload['actor_id']);

    if (! $aktor) {
        throw new RuntimeException('Aktor tidak ditemukan.');
    }

    $skenario = (string) $payload['skenario'];

    $reservasi = null;

    // Hanya skenario yang operatesi atas satu reservasi yang butuh
    // reservasi dimuat lebih dulu.
    if (in_array($skenario, ['setujui', 'eksekusi', 'batalkan'], true)) {
        $reservasi = CustomerCreditReservation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereKey($payload['reservation_id'])
            ->first();

        if (! $reservasi) {
            throw new RuntimeException('Reservasi tidak ditemukan pada tenant yang diminta.');
        }
    }

    $layanan = app(CustomerCreditReservationService::class);

    switch ($skenario) {
        case 'setujui':
            $layanan->setujui($aktor, $lembagaId, $reservasi, 'Persetujuan bersamaan (uji konkurensi)');

            break;
        case 'eksekusi':
            $layanan->eksekusi($aktor, $lembagaId, $reservasi);

            break;
        case 'batalkan':
            $layanan->batalkan($aktor, $lembagaId, $reservasi, 'Pembatalan bersamaan (uji konkurensi)');

            break;
        case 'terima':
            // Penerimaan dana kredit pelanggan. Memakai kunci idempotensi
            // yang sama dari semua worker, jadi kalau ada balapan hanya
            // satu mutasi yang boleh lahir.
            $nominal = (string) ($payload['nominal'] ?? '1000000.00');
            $coaPiutang = Coa::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->where('kode', '1105')
                ->firstOrFail();
            $coaKewajiban = Coa::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->where('kode', '2108')
                ->firstOrFail();

            app(CustomerCreditPostingService::class)->posting(
                lembagaId: $lembagaId,
                tipe: CustomerCreditMutation::TIPE_TERIMA,
                arah: CustomerCreditMutation::ARAH_TAMBAH,
                nominal: $nominal,
                idempotencyKey: (string) $payload['idempotency_key'],
                sourceType: CustomerCreditMutation::SOURCE_SETTLEMENT,
                sourceId: (string) $payload['event_id'],
                barisJurnal: [
                    [
                        'coa_id' => $coaPiutang->id,
                        'debit' => $nominal,
                        'kredit' => Desimal::nol(),
                        'keterangan' => 'Piutang usaha',
                    ],
                    [
                        'coa_id' => $coaKewajiban->id,
                        'debit' => Desimal::nol(),
                        'kredit' => $nominal,
                        'keterangan' => 'Kewajiban kredit pelanggan',
                    ],
                ],
                faskesId: (string) $payload['faskes_id'],
                userId: null,
            );

            break;
        case 'tutup_periode':
            $hasilTutup = app(PeriodeTutupService::class)->tutup(
                (int) $payload['tahun'],
                (int) $payload['bulan'],
                $aktor->id,
                'Penutupan periode bersamaan (uji konkurensi)',
            );

            if (empty($hasilTutup['success'])) {
                throw new RuntimeException(
                    'Penutupan periode tidak berhasil: '.(string) ($hasilTutup['error'] ?? 'alasan tidak diketahui')
                );
            }

            break;
        default:
            throw new RuntimeException('Skenario worker tidak dikenal: '.$payload['skenario']);
    }

    $hasil['status'] = 'sukses';
    $hasil['pesan'] = 'Tindakan berhasil.';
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
