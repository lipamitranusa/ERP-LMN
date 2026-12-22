<?php

namespace App\Console\Commands;

use App\Models\Lembaga;
use App\Services\Keuangan\PeriodeAkuntansiService;
use Illuminate\Console\Command;

/**
 * Mendaftarkan periode akuntansi (master) untuk satu atau beberapa tahun.
 *
 * Perintah ini hanya MENYISIPKAN baris master periode yang belum ada —
 * tidak mengubah, tidak menghapus, dan tidak menyentuh tabel lain. Aman
 * dijalankan di produksi: perintah yang sama dijalankan dua kali tidak
 * menghasilkan baris ganda.
 */
class MasterPeriodeAkuntansiCommand extends Command
{
    protected $signature = 'akuntansi:master-periode
        {--tahun=* : Tahun yang didaftarkan (bisa beberapa, mis. 2025 2026)}
        {--lembaga= : Batasi ke satu lemma (uuid). Kosong = semua lemma}
        {--perbarui : Tulis ulang periode yang sudah terdaftar}';

    protected $description = 'Mendaftarkan master periode akuntansi (tahun/bulan) per lemma';

    public function handle(PeriodeAkuntansiService $svc): int
    {
        $tahun = $this->option('tahun');
        $tahun = array_map('intval', (array) $tahun);

        if ($tahun === []) {
            $tahun = [(int) now()->year];
        }

        $query = Lembaga::query();
        if ($this->option('lembaga')) {
            $query->where('id', $this->option('lembaga'));
        }

        $lembagaIds = $query->pluck('id')->all();

        if ($lembagaIds === []) {
            $this->error('Tidak ada lemma yang cocok.');

            return self::FAILURE;
        }

        $total = 0;

        foreach ($lembagaIds as $lembagaId) {
            foreach ($tahun as $th) {
                $hasil = $svc->daftarPeriode(
                    (string) $lembagaId,
                    $th,
                    1,
                    12,
                    null,
                    (bool) $this->option('perbarui'),
                );

                $total += count($hasil);

                $this->line(sprintf(
                    'Lemma %s — tahun %d: %d periode didaftarkan.',
                    substr((string) $lembagaId, 0, 8),
                    $th,
                    count($hasil),
                ));
            }
        }

        $this->info(sprintf('%d baris master periode didaftarkan.', $total));

        return self::SUCCESS;
    }
}
