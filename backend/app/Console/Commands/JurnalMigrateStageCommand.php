<?php

namespace App\Console\Commands;

use App\Services\Keuangan\JurnalMigrationStage;
use App\Services\Keuangan\JurnalRollbackGuard;
use Illuminate\Console\Command;
use Throwable;

/**
 * Operator untuk menjalankan migrasi penomoran jurnal secara bertahap.
 *
 * `php artisan migrate --force` menjalankan seluruh migrasi pending dalam
 * satu perintah. Untuk rantai migrasi penomoran jurnal, itu berbahaya:
 * tahap contract (lepas unique global) bisa ikut jalan sebelum operator
 * selesai menetapkan kode tenant.
 *
 * Perintah ini menjalankan **satu** tahap per invocasi, berurutan, dan
 * menolak jalan bila prasyarat tahap sebelumnya belum terpenuhi.
 */
class JurnalMigrateStageCommand extends Command
{
    protected $signature = 'jurnal:migrate:stage
        {action=status : status | run | verify | rollback-check}
        {tahap? : Nama tahap (kode_tenant, counter, protect, unique, contract)}
        {--force : Jalankan tanpa interaksi (wajib di production)}
        {--dry-run : Tampilkan rencana tanpa mengubah skema}';

    protected $description = 'Jalankan migrasi penomoran jurnal tahap demi tahap dengan verifikasi prasyarat.';

    public function handle(): int
    {
        $action = (string) $this->argument('action');

        return match ($action) {
            'status' => $this->tampilkanStatus(),
            'run' => $this->jalankanTahap(),
            'verify' => $this->verifikasi(),
            'rollback-check' => $this->periksaRollback(),
            default => $this->unknownAction($action),
        };
    }

    private function tampilkanStatus(): int
    {
        $this->line('Tahap migrasi penomoran jurnal:');
        $this->newLine();

        foreach (JurnalMigrationStage::status() as $tahap => $info) {
            $tanda = $info['terpasang'] ? '[terpasang]' : '[pending ]';
            $kritis = in_array($tahap, JurnalMigrationStage::TAHAP_KRITIS, true) ? '  (kritis)' : '';
            $this->line("  {$tanda} {$tahap}{$kritis}  {$info['file']}");
        }

        $this->newLine();
        $this->line('Perintah: php artisan jurnal:migrate:stage run <tahap>');

        return self::SUCCESS;
    }

    private function jalankanTahap(): int
    {
        $tahap = (string) $this->argument('tahap');

        if ($tahap === '') {
            $this->error('Nama tahap wajib diisi. Lihat `jurnal:migrate:stage status`.');

            return self::FAILURE;
        }

        if (! isset(JurnalMigrationStage::TAHAP[$tahap])) {
            $this->error("Tahap tidak dikenal: {$tahap}. Pilihan: ".implode(', ', JurnalMigrationStage::urutan()));

            return self::FAILURE;
        }

        $periksa = JurnalMigrationStage::periksa($tahap);

        if (! $periksa['siap']) {
            $this->error("Tahap {$tahap} tidak boleh dijalankan:");
            foreach ($periksa['alasan'] as $alasan) {
                $this->line("  - {$alasan}");
            }

            return self::FAILURE;
        }

        if (in_array($tahap, JurnalMigrationStage::TAHAP_KRITIS, true) && ! $this->option('force')) {
            $this->error("Tahap {$tahap} mengubah semantik keunikan dan memerlukan --force.");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->line("Dry-run: akan menjalankan berkas {$tahap} tanpa mengubah skema.");
        }

        try {
            JurnalMigrationStage::jalankan($tahap, $dryRun);
        } catch (Throwable $e) {
            $this->error("Tahap {$tahap} gagal: ".$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Tahap {$tahap} selesai.");

        return self::SUCCESS;
    }

    private function verifikasi(): int
    {
        $this->line('Verifikasi kesiapan aktivasi penomoran baru:');
        $this->newLine();

        $gagal = [];

        foreach (JurnalMigrationStage::status() as $tahap => $info) {
            if (! $info['terpasang']) {
                $gagal[] = "tahap {$tahap} belum terpasang";
            }
        }

        $tenantTanpaKode = JurnalMigrationStage::tenantPemilikJurnalTanpaKode();

        if ($tenantTanpaKode !== []) {
            $gagal[] = 'tenant pemilik jurnal historis belum punya kode penomoran: '
                .implode(', ', $tenantTanpaKode);
        }

        if (! JurnalMigrationStage::indexAda('jurnal_umum', 'jurnal_umum_lembaga_id_nomor_unique')) {
            $gagal[] = 'unique komposit (lembaga_id, nomor) belum aktif';
        }

        if ($gagal === []) {
            $this->info('Siap. Penomoran format baru dapat diaktifkan.');

            return self::SUCCESS;
        }

        $this->error('Belum siap:');

        foreach ($gagal as $item) {
            $this->line("  - {$item}");
        }

        return self::FAILURE;
    }

    private function periksaRollback(): int
    {
        $hasil = JurnalRollbackGuard::ringkas();

        $this->line('Pemeriksaan rollback migrasi penomoran jurnal:');
        $this->newLine();
        $this->line('  nomor format baru terbit : '.$hasil['nomor_baru']['jumlah']);
        $this->line('  baris counter             : '.$hasil['counter']['baris']
            .' (terpakai: '.$hasil['counter']['terpakai'].')');
        $this->line('  tenant berkode            : '.$hasil['tenant_berkode']);
        $this->line('  nomor bentrok lintas tenant: '.$hasil['duplikat_global']);
        $this->newLine();

        if ($hasil['aman']) {
            $this->info('Rollback aman: belum ada bukti penerbitan yang menghalangi.');

            return self::SUCCESS;
        }

        $this->error('Rollback akan ditolak:');

        foreach ($hasil['alasan'] as $alasan) {
            $this->line("  - {$alasan}");
        }

        return self::FAILURE;
    }

    private function unknownAction(string $action): int
    {
        $this->error("Aksi tidak dikenal: {$action}. Pilihan: status, run, verify, rollback-check.");

        return self::FAILURE;
    }
}
