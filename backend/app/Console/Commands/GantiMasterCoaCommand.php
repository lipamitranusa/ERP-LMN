<?php

namespace App\Console\Commands;

use App\Services\Keuangan\PenggantianMasterCoaService;
use Illuminate\Console\Command;

/**
 * Mengganti master akun lama dengan **Daftar Kode Akun LMN**
 * (`QA/Daftar-Kode-Akun.xlsx`).
 *
 * Perintah ini destruktif terhadap master lama: akun lama yang sudah tidak
 * dirujuk jurnal MANAPUN akan dihapus permanen. Karena itu `--dry-run`
 * tersedia dan WAJIB dipakai lebih dulu.
 */
class GantiMasterCoaCommand extends Command
{
    protected $signature = 'akuntansi:ganti-master-coa
        {--dry-run : Tampilkan rencana tanpa mengubah apa pun}
        {--lembaga=* : Batasi ke lemma tertentu (uuid). Kosong = semua lemma}';

    protected $description = 'Ganti master akun lama dengan Daftar Kode Akun LMN (QA/Daftar-Kode-Akun.xlsx)';

    public function handle(PenggantianMasterCoaService $svc): int
    {
        $lembagaIds = $this->option('lembaga');
        $lembagaIds = array_map('strval', (array) $lembagaIds);

        $rencana = $svc->rencana($lembagaIds ?: null);

        if ($rencana === []) {
            $this->error('Tidak ada lemma yang cocok.');

            return self::FAILURE;
        }

        foreach ($rencana as $lembagaId => $r) {
            $this->line('');
            $this->line(sprintf(
                '── Lemma %s%s ─────────────────────────────',
                substr((string) $lembagaId, 0, 8),
                $r['nama'] ? ' ('.$r['nama'].')' : '',
            ));
            $this->line(sprintf('   Akun lama : %d', $r['jumlah_akun_lama']));
            $this->line(sprintf('   Akun baru : %d', $r['jumlah_akun_baru']));
            $this->line(sprintf('   Baris jurnal dialihkan : %d', count($r['baris_remap'])));

            if ($r['akun_lama_tidak_dipetakan'] !== []) {
                $this->warn('   Akun lama tanpa peta (tetap bisa dihapus bila tidak dirujuk): '
                    .implode(', ', $r['akun_lama_tidak_dipetakan']));
            }

            foreach ($r['referensi_lembaga'] as $ref) {
                $this->line(sprintf('   Penunjuk %s: %s → %s', $ref['kolom'], $ref['kode_lama'], $ref['kode_baru']));
            }

            if ($r['baris_belum_terpetakan'] !== []) {
                $this->error(sprintf('   %d baris jurnal TIDAK bisa dipetakan:', count($r['baris_belum_terpetakan'])));

                foreach (array_slice($r['baris_belum_terpetakan'], 0, 20) as $b) {
                    $this->line(sprintf(
                        '     - jurnal %s (%s) kode lama %s',
                        $b['nomor'] ?? '-',
                        $b['ref_type'] ?? '-',
                        $b['kode_lama'],
                    ));
                }

                if (count($r['baris_belum_terpetakan']) > 20) {
                    $this->line('     … dan sisanya.');
                }
            }
        }

        if ($this->option('dry-run')) {
            $this->line('');
            $this->info('Dry-run selesai — tidak ada data yang diubah.');

            return self::SUCCESS;
        }

        $this->line('');
        $this->warn('Menjalankan penggantian master COA…');

        try {
            $hasil = $svc->jalankan($lembagaIds ?: null);
        } catch (\Throwable $e) {
            $this->error('Penggantian master COA dibatalkan: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($hasil as $lembagaId => $h) {
            $this->line(sprintf(
                'Lemma %s: %d baris dialihkan, %d akun lama dihapus, total akun akhir %d.',
                substr((string) $lembagaId, 0, 8),
                $h['baris_remap'],
                $h['akun_lama_dihapus'],
                $h['jumlah_akun_akhir'],
            ));

            foreach ($h['penunjuk_diarahkan'] as $p) {
                $this->line('   Penunjuk: '.$p);
            }
        }

        $this->info('Penggantian master COA selesai.');

        return self::SUCCESS;
    }
}
