<?php

/**
 * Worker konkurensi Batch B.
 *
 * Proses PHP terpisah (koneksi database sendiri) yang menunggu barrier
 * lalu menjalankan alokasi nomor jurnal sesuai mode yang diminta.
 *
 * Pemakaian:
 *   php tests/Concurrency/worker.php --tenant=<uuid> --prefix=JU
 *       --tanggal=2026-11-20 --count=3 --start=<unix.micro> --worker=1
 *       --mode=post|fail|ref|tutup --ref=<uuid>
 *
 * Mode:
 *   post  — jalur produksi: AccountingService::createJurnal()
 *   fail  — alokasi di dalam transaksi yang selalu rollback
 *   ref   — jurnal dengan ref_type/ref_id tetap (uji idempotensi DB)
 *   tutup — menutup periode posting (uji balanan tutup periode vs posting)
 *
 * Keluaran: satu baris JSON berisi nomor yang dialokasikan dan error.
 */
$base = dirname(__DIR__, 2);

require $base.'/vendor/autoload.php';

$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Services\Keuangan\AccountingService;
use App\Services\Keuangan\JurnalNomorService;
use App\Services\Keuangan\PeriodeTutupService;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$opsi = getopt('', [
    'tenant:', 'prefix:', 'tanggal:', 'count:', 'start:', 'worker:', 'mode:', 'ref:', 'kategori:',
]);

$tenantId = (string) ($opsi['tenant'] ?? '');
$prefix = (string) ($opsi['prefix'] ?? 'JU');
$tanggal = (string) ($opsi['tanggal'] ?? '2026-11-20');
$jumlah = (int) ($opsi['count'] ?? 1);
$startAt = (float) ($opsi['start'] ?? 0);
$nomorWorker = (int) ($opsi['worker'] ?? 0);
$mode = (string) ($opsi['mode'] ?? 'post');
$ref = (string) ($opsi['ref'] ?? '');
$kategoriId = $opsi['kategori'] ?? null;

if ($tenantId === '') {
    fwrite(STDERR, "worker: --tenant wajib diisi\n");
    exit(2);
}

// Barrier: semua worker menunggu detik yang sama sebelum mulai.
while (microtime(true) < $startAt) {
    usleep(2000);
}

session(['lembaga_id' => $tenantId]);

$nomor = [];
$error = [];
$catatan = [];

for ($i = 0; $i < $jumlah; $i++) {
    try {
        if ($mode === 'post') {
            $kas = Coa::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $tenantId)->where('kode', '1101')->first();
            $pendapatan = Coa::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $tenantId)->where('kode', '4101')->first();

            $hasil = app(AccountingService::class)->createJurnal([
                'details' => [
                    ['coa_id' => $kas->id, 'debit' => 100000, 'kredit' => 0, 'keterangan' => 'Uji konkurensi'],
                    ['coa_id' => $pendapatan->id, 'debit' => 0, 'kredit' => 100000, 'keterangan' => 'Uji konkurensi'],
                ],
                'tanggal' => $tanggal,
                'keterangan' => 'Uji konkurensi worker '.$nomorWorker,
                'kategori_id' => $kategoriId,
                'userId' => '00000000-0000-0000-0000-000000000001',
            ]);

            if (! ($hasil['success'] ?? false)) {
                $error[] = (string) ($hasil['error'] ?? 'gagal tanpa pesan');

                continue;
            }

            $nomor[] = $hasil['jurnal']->nomor;
        } elseif ($mode === 'fail') {
            // Alokasi di dalam transaksi yang selalu rollback: nomor
            // provisional tidak boleh membekukan counter.
            try {
                DB::transaction(function () use ($tenantId, $prefix, $tanggal) {
                    app(JurnalNomorService::class)
                        ->generate($tenantId, $prefix, Carbon::parse($tanggal));

                    throw new RuntimeException('rollback disengaja');
                });
            } catch (Throwable $e) {
                $catatan[] = 'rollback: '.$e->getMessage();
            }
        } elseif ($mode === 'ref') {
            DB::transaction(function () use ($tenantId, $prefix, $tanggal, $ref, &$nomor) {
                $nomorJurnal = app(JurnalNomorService::class)
                    ->generate($tenantId, $prefix, Carbon::parse($tanggal));

                $jurnal = JurnalUmum::create([
                    'id' => (string) Str::uuid(),
                    'nomor' => $nomorJurnal,
                    'tanggal' => Carbon::parse($tanggal)->toDateString(),
                    'kategori_id' => null,
                    'keterangan' => 'Uji idempotensi ref',
                    'ref_type' => 'uji_konkurensi',
                    'ref_id' => $ref,
                    'total_debit' => 100000,
                    'total_kredit' => 100000,
                    'dibuat_oleh' => '00000000-0000-0000-0000-000000000001',
                    'lembaga_id' => $tenantId,
                ]);

                $kas = Coa::withoutGlobalScope('lembaga')
                    ->where('lembaga_id', $tenantId)->where('kode', '1101')->first();
                $pendapatan = Coa::withoutGlobalScope('lembaga')
                    ->where('lembaga_id', $tenantId)->where('kode', '4101')->first();

                foreach ([[$kas->id, 100000, 0], [$pendapatan->id, 0, 100000]] as [$coaId, $debit, $kredit]) {
                    JurnalUmumDetail::create([
                        'id' => (string) Str::uuid(),
                        'jurnal_umum_id' => $jurnal->id,
                        'coa_id' => $coaId,
                        'debit' => $debit,
                        'kredit' => $kredit,
                        'keterangan' => 'Uji idempotensi ref',
                    ]);
                }

                $nomor[] = $nomorJurnal;
            });
        } elseif ($mode === 'tutup') {
            $hasil = app(PeriodeTutupService::class)->tutup(
                (int) Carbon::parse($tanggal)->year,
                (int) Carbon::parse($tanggal)->month,
                '00000000-0000-0000-0000-000000000001'
            );
            $catatan[] = 'tutup: '.json_encode($hasil);
        } else {
            $nomor[] = app(JurnalNomorService::class)
                ->generate($tenantId, $prefix, Carbon::parse($tanggal));
        }
    } catch (Throwable $e) {
        $error[] = get_class($e).': '.$e->getMessage();
    }
}

echo json_encode([
    'worker' => $nomorWorker,
    'mode' => $mode,
    'nomor' => $nomor,
    'error' => $error,
    'catatan' => $catatan,
    'selesai' => true,
], JSON_UNESCAPED_SLASHES)."\n";
