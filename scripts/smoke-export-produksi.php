<?php

$lembagaId = App\Models\Lembaga::query()->orderBy('nama')->value('id');

if (! $lembagaId) {
    fwrite(STDERR, "ERROR: tidak ada lembaga\n");

    exit(1);
}

session(['lembaga_id' => $lembagaId]);

$svc = app(App\Services\Keuangan\LaporanEksporService::class);

$tahun = (int) now()->year;
$bulan = (int) now()->month;
$coaId = App\Models\Coa::query()->value('id');

$daftar = [
    'neraca' => ['tanggal' => now()->toDateString()],
    'neraca-saldo' => ['tahun' => $tahun, 'bulan' => $bulan],
    'laba-rugi' => ['tahun' => $tahun, 'bulan' => $bulan],
    'arus-kas' => ['tahun' => $tahun, 'bulan' => $bulan],
    'rekonsiliasi' => ['tahun' => $tahun, 'bulan' => $bulan],
    'buku-besar' => ['tahun' => $tahun, 'bulan' => $bulan, 'coa_id' => $coaId],
    'jurnal-umum' => ['tahun' => $tahun, 'bulan' => $bulan],
];

foreach ($daftar as $jenis => $filters) {
    foreach (['pdf', 'xlsx'] as $format) {
        try {
            $out = $format === 'pdf'
                ? $svc->pdf($jenis, $filters)
                : $svc->xlsx($jenis, $filters);
            $head = substr($out['content'], 0, 4);
            $expect = $format === 'pdf' ? '%PDF' : "PK\x03\x04";
            $ok = substr($head, 0, 2) === substr($expect, 0, 2) ? 'OK' : 'BAD';
            printf("%-14s %-4s %-4s bytes=%d head=%s\n", $jenis, $format, $ok, strlen($out['content']), bin2hex(substr($head, 0, 2)));
        } catch (Throwable $e) {
            printf("%-14s %-4s ERROR %s: %s\n", $jenis, $format, get_class($e), $e->getMessage());
        }
    }
}
