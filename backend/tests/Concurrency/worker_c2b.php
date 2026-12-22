<?php

/**
 * Worker konkurensi Batch C.2B.
 *
 * Dijalankan sebagai **proses PHP terpisah** — seperti
 * `worker_reservasi.php` (C.2A), karena pengujian konkurensi di dalam satu
 * proses PHP tidak menguji apa pun: dua permintaan dalam satu proses selalu
 * diserialisasi, jadi perebutan kunci baris tidak pernah terjadi.
 *
 * ## Perbedaan dari worker C.2A
 *
 * Worker ini menambah skenario yang khusus Batch C.2B:
 *
 *   - `bank_masuk`            — pencatatan jurnal Bank Masuk untuk satu bukti
 *   - `koreksi`               — koreksi nominal invoice
 *   - `eksekusi_refund`       — eksekusi pengembalian dana kredit pelanggan
 *   - `catat_tanggal_bank`    — pencatatan tanggal transaksi bank terverifikasi
 *
 * ## Aturan yang dijaga worker ini
 *
 *   1. **Identitas database diverifikasi sebelum tindakan apa pun.** Kalau
 *      nama database yang terhubung berbeda dari yang diharapkan, worker
 *      berhenti tanpa menyentuh data.
 *   2. **Barrier.** Semua worker menunggu file barrier yang sama, yang
 *      dibuat oleh test induk setelah semua worker siap.
 *   3. **Hasil ditulis per worker** ke file terpisah.
 *   4. **Penyedia pembayaran memakai `FakeGateway` bawaan repositori.**
 *      Ini membuktikan perilaku *aplikasi* di bawah konkurensi — bukan
 *      perilaku penyedia pembayaran eksternal, yang memang tidak diuji di
 *      sini. Identitas penyedia ikut ditulis ke hasil worker supaya buktinya
 *      tidak ambigu.
 *
 * Pemakaian:
 *
 *   php tests/Concurrency/worker_c2b.php <payload.json>
 */

use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\CustomerCreditReservation;
use App\Models\Invoice;
use App\Services\Keuangan\CustomerCreditMonetaryCorrectionService;
use App\Services\Keuangan\CustomerCreditRefundService;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Keuangan\TanggalTransaksiBankService;
use App\Services\Payment\FakeGateway;
use App\Services\Payment\PaymentGatewayInterface;
use App\Services\Payment\PaymentGatewayManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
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
    'penyedia_pembayaran' => null,
    'durasi_ms' => 0,
];

$mulai = microtime(true);

try {
    // ── Bootstrap aplikasi ────────────────────────────────────────────
    require __DIR__.'/../../vendor/autoload.php';

    $app = require_once __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    // Kalau konfigurasi ter-cache, `config()` di bawah tidak berlaku dan
    // worker bisa diam-diam memakai koneksi bawaan `.env` — yang bisa
    // mengarah ke database pengembangan. Karena itu worker berhenti dulu.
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
    // nama encoding yang sah di sana — koneksi ditolak sebelum worker
    // sempat menulis tanda "siap".
    if ($driver === 'mysql') {
        $konfigurasi['charset'] = 'utf8mb4';
        $konfigurasi['collation'] = 'utf8mb4_unicode_ci';
    }

    config([
        'database.default' => 'c2b_worker',
        'database.connections.c2b_worker' => $konfigurasi,
    ]);

    DB::purge('c2b_worker');

    // ── Verifikasi identitas database yang benar-benar terhubung ─────
    $pdo = DB::connection('c2b_worker')->getPdo();

    $namaDatabase = $driver === 'pgsql'
        ? $pdo->query('SELECT current_database()')->fetchColumn()
        : $pdo->query('SELECT DATABASE()')->fetchColumn();

    // Host dan port pada PostgreSQL dibaca lewat fungsi Address, bukan
    // `current_setting()`. `host` adalah parameter koneksi, bukan GUC.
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

    // ── Penyedia pembayaran: FakeGateway bawaan repositori ───────────
    //
    // Worker **tidak** memanggil penyedia eksternal. Perilaku penyedia yang
    // eksternal memang tidak diuji di Batch C.2B; yang diuji adalah
    // perilaku aplikasi — penguncian, idempotensi, dan penghitungan jurnal.
    app()->instance(PaymentGatewayManager::class, new class extends PaymentGatewayManager
    {
        public function driver(?string $name = null): PaymentGatewayInterface
        {
            return new FakeGateway;
        }
    });

    $hasil['penyedia_pembayaran'] = 'fake';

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
    // menolak bekerja tanpa konteks tenant.
    session(['lembaga_id' => $lembagaId]);

    $aktor = AkunPengguna::withoutGlobalScope('lembaga')->find($payload['actor_id']);

    if (! $aktor) {
        throw new RuntimeException('Aktor tidak ditemukan.');
    }

    $skenario = (string) $payload['skenario'];

    /**
     * Ambil invoice milik tenant yang diminta.
     *
     * `invoice` tidak punya kolom `lembaga_id` — kepemilikan tenant ada di
     * `siklus_akreditasi`. Karena itu filter tenant dilakukan lewat relasi
     * siklus, bukan lewat kolom yang tidak ada.
     */
    $ambilInvoice = function () use ($lembagaId, $payload): Invoice {
        $invoice = Invoice::withoutGlobalScope('lembaga')
            ->whereKey((string) $payload['invoice_id'])
            ->with('siklus')
            ->first();

        if (! $invoice) {
            throw new RuntimeException('Invoice tidak ditemukan.');
        }

        if ((string) ($invoice->siklus?->lembaga_id ?? '') !== $lembagaId) {
            throw new RuntimeException('Invoice bukan milik tenant yang diminta.');
        }

        return $invoice;
    };

    switch ($skenario) {
        case 'bank_masuk':
            $invoice = $ambilInvoice();

            $hasil['status'] = 'sukses';
            $hasil['pesan'] = 'Jurnal bank masuk diproses.';

            $rincian = app(SettlementJournalService::class)->recordArBankMasuk(
                $invoice,
                isset($payload['bank_coa_id']) ? (string) $payload['bank_coa_id'] : null,
                $aktor->id,
                isset($payload['bukti_id']) ? (string) $payload['bukti_id'] : null,
                isset($payload['tanggal_transaksi']) ? (string) $payload['tanggal_transaksi'] : null,
            );

            $hasil['rincian'] = [
                'jurnal_baru' => count($rincian['created']),
                'dilewati' => count($rincian['skipped']),
                'galat' => count($rincian['errors']),
                'pesan_galat' => array_map(fn ($e) => (string) ($e['error'] ?? ''), $rincian['errors']),
            ];

            break;

        case 'koreksi':
            $invoice = $ambilInvoice();

            $hasil['status'] = 'sukses';
            $hasil['pesan'] = 'Koreksi moneter diproses.';

            $rincian = app(CustomerCreditMonetaryCorrectionService::class)->koreksi(
                $aktor,
                $lembagaId,
                $invoice,
                (string) $payload['nominal_baru'],
                (string) $payload['idempotency_key'],
            );

            $hasil['rincian'] = [
                'dibuat' => (bool) $rincian['dibuat'],
                'delta' => (string) $rincian['delta'],
                'jurnal_id' => (string) ($rincian['jurnal']?->id ?? ''),
            ];

            break;

        case 'eksekusi_refund':
            $reservasi = CustomerCreditReservation::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->whereKey((string) $payload['reservation_id'])
                ->first();

            if (! $reservasi) {
                throw new RuntimeException('Reservasi tidak ditemukan pada tenant yang diminta.');
            }

            $hasil['status'] = 'sukses';
            $hasil['pesan'] = 'Pengembalian dana diproses.';

            $rincian = app(CustomerCreditRefundService::class)->eksekusiRefund($aktor, $lembagaId, $reservasi);

            $hasil['rincian'] = [
                'mutasi_id' => (string) $rincian['mutasi']->id,
                'jurnal_id' => (string) $rincian['jurnal']->id,
                'refund_id' => (string) (data_get($rincian['jurnal'], 'audit.refund_id') ?? ''),
            ];

            break;

        case 'catat_tanggal_bank':
            $hasil['status'] = 'sukses';
            $hasil['pesan'] = 'Tanggal transaksi bank dicatat.';

            app(TanggalTransaksiBankService::class)->catat(
                lembagaId: $lembagaId,
                aktorId: $aktor->id,
                targetType: (string) ($payload['target_type'] ?? TanggalTransaksiBankService::TARGET_BUKTI),
                targetId: (string) $payload['target_id'],
                tanggal: Carbon::parse((string) $payload['tanggal']),
                sumber: (string) $payload['sumber'],
                bukti: [],
            );

            break;

        case 'verifikasi_bukti':
            // Verifikasi bukti pembayaran — status naik ke `diterima`.
            //
            // `bukti_pembayaran` tidak punya kolom `lembaga_id`; kepemilikan
            // tenant ada di invoice → siklus.
            $bukti = BuktiPembayaran::withoutGlobalScope('lembaga')
                ->whereKey((string) $payload['bukti_id'])
                ->with('invoice.siklus')
                ->first();

            if (! $bukti) {
                throw new RuntimeException('Bukti pembayaran tidak ditemukan.');
            }

            if ((string) ($bukti->invoice?->siklus?->lembaga_id ?? '') !== $lembagaId) {
                throw new RuntimeException('Bukti pembayaran bukan milik tenant yang diminta.');
            }

            $bukti->forceFill([
                'status_verifikasi' => BuktiPembayaran::STATUS_DITERIMA,
                'diverifikasi_oleh' => $aktor->id,
                'tanggal_verifikasi' => (string) ($payload['tanggal_verifikasi'] ?? now()->toDateString()),
            ])->save();

            $hasil['status'] = 'sukses';
            $hasil['pesan'] = 'Bukti pembayaran diverifikasi.';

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
