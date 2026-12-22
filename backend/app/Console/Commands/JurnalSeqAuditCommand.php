<?php

namespace App\Console\Commands;

use App\Services\Keuangan\JurnalSeqAudit;
use Illuminate\Console\Command;

/**
 * Audit celah sekuens nomor jurnal — read-only.
 *
 * Perintah ini hanya membandingkan counter `jurnal_nomor_urut` dengan nomor
 * yang benar-benar terbit pada `jurnal_umum`, lalu mengklasifikasikan
 * setiap celah. Perintah ini tidak pernah mengisi celah, tidak pernah
 * menurunkan counter, dan tidak pernah mengubah data.
 */
class JurnalSeqAuditCommand extends Command
{
    protected $signature = 'jurnal:seq:audit
        {--json : Keluarkan laporan mentah sebagai JSON}
        {--partisi : Tampilkan rincian tiap partisi}';

    protected $description = 'Audit celah sekuens nomor jurnal (read-only).';

    public function handle(): int
    {
        $laporan = JurnalSeqAudit::jalankan();

        if ($this->option('json')) {
            $this->line(json_encode($laporan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line('Audit celah sekuens nomor jurnal');
        $this->newLine();

        foreach ($laporan['ringkasan'] as $kategori => $jumlah) {
            $this->line(sprintf('  %-28s %d', $kategori, $jumlah));
        }

        if ($this->option('partisi')) {
            $this->newLine();
            $this->line('Rincian partisi:');

            foreach ($laporan['partisi'] as $partisi) {
                $this->line(sprintf(
                    '  %-52s counter=%-8d jurnal=%-6d hilang=%d',
                    $partisi['partisi'],
                    $partisi['counter'],
                    $partisi['jurnal'],
                    $partisi['hilang'],
                ));
            }
        }

        if ($laporan['temuan'] !== []) {
            $this->newLine();
            $this->line('Temuan:');

            foreach ($laporan['temuan'] as $temuan) {
                $this->line('  - ['.$temuan['kategori'].'] '.$temuan['keterangan']);
            }
        }

        if ($laporan['batasan'] !== []) {
            $this->newLine();
            $this->line('Batas audit:');

            foreach ($laporan['batasan'] as $batasan) {
                $this->line('  - '.$batasan);
            }
        }

        $cacat = array_intersect_key(
            $laporan['ringkasan'],
            array_flip(['counter_kurang', 'counter_hilang', 'nomor_di_luar_counter', 'partisi_duplikat', 'partisi_tidak_valid'])
        );

        if ($cacat !== []) {
            $this->newLine();
            $this->error('Terdapat cacat integritas counter yang perlu ditinjau.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
