<?php

/**
 * Worker konkurensi Batch C.3A (pajak & akuntansi).
 *
 * Dijalankan sebagai **proses PHP terpisah** — seperti
 * `worker_reservasi.php` (C.2A) dan `worker_c2b.php` (C.2B). Pengujian
 * konkurensi di dalam satu proses PHP tidak menguji apa pun: dua permintaan
 * dalam satu proses selalu diserialisasi, jadi perebutan kunci baris tidak
 * pernah terjadi.
 *
 * ## Skenario
 *
 *   - `akrual`        — pengakuan beban honor (jurnal GL + kewajiban PPh 21)
 *   - `akrual_gagal`  — pengakuan dengan kegagalan subledger yang disengaja
 *   - `setor`         — setor PPh 21 (jurnal bank keluar)
 *   - `tutup_periode` — penutupan buku untuk satu periode
 *
 * ## Aturan yang dijaga worker ini
 *
 *   1. **Identitas database diverifikasi sebelum tindakan apa pun.** Kalau
 *      nama database yang terhubung berbeda dari yang diharapkan, worker
 *      berhenti tanpa menyentuh data.
 *   2. **Barrier.** Semua worker menunggu file barrier yang sama, yang
 *      dibuat oleh test induk setelah semua worker siap.
 *   3. **Hasil ditulis per worker** ke file terpisah.
 *   4. **Tidak ada kredensial di artefak.** Yang ditulis ke disk hanya
 *      pesan galat, nomor jurnal, dan identitas database.
 *
 * Pemakaian:
 *
 *   php tests/Concurrency/worker_c3a.php <payload.json>
 */

use App\Models\HutangPajak;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\HutangPajakService;
use App\Services\Keuangan\PeriodeTutupService;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Keuangan\TaxRemittanceEvidenceService;
use App\Services\Keuangan\TaxRemittanceProof;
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
        'database.default' => 'c3a_worker',
        'database.connections.c3a_worker' => $konfigurasi,
    ]);

    DB::purge('c3a_worker');

    // ── Verifikasi identitas database yang benar-benar terhubung ─────
    $pdo = DB::connection('c3a_worker')->getPdo();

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
    $aktorId = isset($payload['actor_id']) && $payload['actor_id'] !== ''
        ? (string) $payload['actor_id']
        : null;

    // Session tenant disetel eksplisit: beberapa layanan (mis.
    // `PeriodeTutupService`) membaca `session('lembaga_id')` dan akan
    // menolak bekerja tanpa konteks tenant.
    session(['lembaga_id' => $lembagaId]);

    $skenario = (string) $payload['skenario'];

    switch ($skenario) {
        case 'akrual':
            $entry = LedgerEntry::withoutGlobalScope('lembaga')
                ->whereKey((string) $payload['ledger_entry_id'])
                ->first();

            if (! $entry) {
                throw new RuntimeException('Ledger entry tidak ditemukan.');
            }

            $hasil['status'] = 'sukses';
            $hasil['pesan'] = 'Pengakuan beban honor diproses.';

            $jurnal = app(AccrualJournalService::class)->recordBebanHonor($entry, $aktorId);

            $hasil['rincian'] = [
                'jurnal_id' => (string) ($jurnal?->id ?? ''),
                'jurnal_nomor' => (string) ($jurnal?->nomor ?? ''),
                'jurnal_tanggal' => (string) ($jurnal?->tanggal ?? ''),
                'hutang_id' => (string) HutangPajakService::idObyekPajak($entry->id),
            ];

            break;

        case 'akrual_gagal':
            // Kegagalan subledger yang disengaja: membuktikan bahwa jurnal
            // GL ikut tergulung, sehingga tidak ada kewajiban yang diakui
            // tanpa rincian di subledger (ACC-07).
            app()->instance(HutangPajakService::class, new class extends HutangPajakService
            {
                public function sinkronkanDariAkrual(LedgerEntry $entry, JurnalUmum $jurnal, ?string $userId = null): ?HutangPajak
                {
                    throw new RuntimeException('Kegagalan pencatatan subledger yang disengaja.');
                }
            });

            $entry = LedgerEntry::withoutGlobalScope('lembaga')
                ->whereKey((string) $payload['ledger_entry_id'])
                ->first();

            if (! $entry) {
                throw new RuntimeException('Ledger entry tidak ditemukan.');
            }

            try {
                app(AccrualJournalService::class)->recordBebanHonor($entry, $aktorId);
                $hasil['status'] = 'sukses';
                $hasil['pesan'] = 'Pengakuan tidak gagal seperti yang diharapkan.';
            } catch (Throwable $e) {
                $hasil['status'] = 'ditolak';
                $hasil['pesan'] = $e->getMessage();
            }

            break;

        case 'setor':
            $hutang = HutangPajak::withoutGlobalScope('lembaga')
                ->whereKey((string) $payload['hutang_id'])
                ->first();

            if (! $hutang) {
                throw new RuntimeException('Kewajiban pajak tidak ditemukan.');
            }

            $hasil['status'] = 'sukses';
            $hasil['pesan'] = 'Setor PPh 21 diproses.';

            $jurnal = app(SettlementJournalService::class)->recordApPajakSettlement(
                $hutang,
                isset($payload['bank_coa_id']) ? (string) $payload['bank_coa_id'] : null,
                $aktorId,
            );

            $hasil['rincian'] = [
                'jurnal_id' => (string) ($jurnal?->id ?? ''),
                'jurnal_nomor' => (string) ($jurnal?->nomor ?? ''),
            ];

            break;

        case 'verifikasi_bukti':
            // Verifikasi bukti setor dari dua proses untuk kewajiban
            // yang sama. Bukti yang bertentangan harus ditolak, dan
            // hanya satu jejak bukti yang boleh tersisa.
            $hutangBukti = HutangPajak::withoutGlobalScope('lembaga')
                ->whereKey((string) $payload['hutang_id'])
                ->first();

            if (! $hutangBukti) {
                throw new RuntimeException('Kewajiban pajak tidak ditemukan.');
            }

            try {
                $bukti = app(TaxRemittanceEvidenceService::class)->verifikasi(
                    $hutangBukti,
                    [
                        'nominal_setor' => (string) ($payload['nominal_setor'] ?? ''),
                        'nomor_referensi' => (string) ($payload['nomor_referensi'] ?? ''),
                        'tanggal_setor' => (string) ($payload['tanggal_setor'] ?? ''),
                        'jenis_bukti' => TaxRemittanceProof::JENIS_BUKTI_BANK,
                    ],
                    $aktorId,
                );

                $hasil['status'] = 'sukses';
                $hasil['pesan'] = 'Bukti setor diverifikasi.';
                $hasil['rincian'] = [
                    'nomor_referensi' => $bukti->nomorReferensi,
                    'nominal_setor' => $bukti->nominalSetor,
                    'tanggal_setor' => $bukti->tanggalSetor,
                ];
            } catch (Throwable $e) {
                $hasil['status'] = 'ditolak';
                $hasil['pesan'] = $e->getMessage();
                $hasil['kelas_exceptions'] = $e::class;
            }

            break;

        case 'tutup_periode':
            $hasil['status'] = 'sukses';
            $hasil['pesan'] = 'Penutupan periode diproses.';

            $hasilRincian = app(PeriodeTutupService::class)->tutup(
                (int) $payload['tahun'],
                (int) $payload['bulan'],
                $aktorId,
                'Penutupan periode pada uji konkurensi C.3A.',
            );

            $hasil['rincian'] = [
                'berhasil' => (bool) ($hasilRincian['success'] ?? false),
                'pesan' => (string) ($hasilRincian['message'] ?? ($hasilRincian['error'] ?? '')),
                'blocker' => array_map(
                    fn ($b) => (string) $b,
                    (array) ($hasilRincian['cek']['blocker'] ?? [])
                ),
            ];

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
