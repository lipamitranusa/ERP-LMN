<?php

namespace App\Console\Commands;

use App\Exceptions\JurnalKodePenomoranException;
use App\Models\Lembaga;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Onboarding kode penomoran jurnal tenant.
 *
 * Kode penomoran jurnal bersifat immutable: hanya boleh diisi satu kali
 * dan tidak dapat diubah afterward. Perintah ini adalah jalur operator
 * untuk mengisi kode tenant lama sebelum numbering format baru diaktifkan.
 *
 * Perintah ini TIDAK pernah mengassign kode secara otomatis ke seluruh
 * tenant — pemetaan kode untuk tenant yang sudah ada harus disetujui
 * terlebih dahulu (lihat `jurnal:kode propose`).
 */
class AssignJurnalKodeCommand extends Command
{
    protected $signature = 'jurnal:kode
                            {action : propose|status|assign}
                            {lembaga? : ID atau nama tenant}
                            {kode? : Kode penomoran jurnal (1-12 karakter huruf/angka)}';

    protected $description = 'Kelola kode penomoran jurnal tenant (immutable, unik lintas tenant)';

    public function handle(): int
    {
        $action = (string) $this->argument('action');

        // Kolom kode belum ada berarti tahap migrasi `kode_tenant` belum
        // dijalankan. Pesan yang jelas jauh lebih berguna daripada galat
        // "Unknown column" dari database.
        if (! Schema::hasColumn('lembaga', 'kode_penomoran_jurnal')) {
            $this->error(
                'Migrasi tahap kode_tenant belum dijalankan: kolom lembaga.kode_penomoran_jurnal belum ada. '
                .'Jalankan `php artisan jurnal:migrate:stage run kode_tenant` lebih dulu.'
            );

            return self::FAILURE;
        }

        return match ($action) {
            'propose' => $this->propose(),
            'status' => $this->status(),
            'assign' => $this->assign(),
            default => $this->unknownAction($action),
        };
    }

    private function propose(): int
    {
        $tanpaKode = Lembaga::query()->whereNull('kode_penomoran_jurnal')->orderBy('nama')->get();

        if ($tanpaKode->isEmpty()) {
            $this->info('Semua tenant sudah memiliki kode penomoran jurnal.');

            return self::SUCCESS;
        }

        $this->warn('Usulan kode berikut HANYA proposal dan belum ditulis ke database:');
        $this->table(
            ['ID', 'Nama', 'Jurnal', 'Usulan kode'],
            $tanpaKode->map(fn (Lembaga $lembaga) => [
                $lembaga->id,
                $lembaga->nama,
                $lembaga->jurnalUmum()->count(),
                $this->usulkan($lembaga),
            ])->all()
        );
        $this->line('Setujui pemetaan dulu, lalu jalankan: php artisan jurnal:kode assign <id> <KODE>');

        return self::SUCCESS;
    }

    private function status(): int
    {
        $lembaga = Lembaga::query()->orderBy('nama')->get();

        $this->table(
            ['ID', 'Nama', 'Status', 'Kode', 'Jurnal'],
            $lembaga->map(fn (Lembaga $l) => [
                $l->id,
                $l->nama,
                $l->kode_penomoran_jurnal ? 'siap' : 'belum ada kode',
                $l->kode_penomoran_jurnal ?? '-',
                $l->jurnalUmum()->count(),
            ])->all()
        );

        return self::SUCCESS;
    }

    private function assign(): int
    {
        $identitas = $this->argument('lembaga');
        $kode = $this->argument('kode');

        if (! $identitas || ! $kode) {
            $this->error('Pemakaian: php artisan jurnal:kode assign <id-atau-nama> <KODE>');

            return self::FAILURE;
        }

        // Kolom id bertipe uuid: pencarian dengan nama tidak boleh
        // dikirim ke kolom id (PostgreSQL akan menolak tipe datanya).
        $lembaga = preg_match('/^[0-9a-f\-]{36}$/i', (string) $identitas)
            ? Lembaga::query()->find($identitas)
            : Lembaga::query()->where('nama', $identitas)->first();

        if (! $lembaga) {
            $this->error("Tenant tidak ditemukan: {$identitas}");

            return self::FAILURE;
        }

        try {
            $lembaga->assignKodePenomoranJurnal((string) $kode);
        } catch (JurnalKodePenomoranException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Kode penomoran jurnal tenant {$lembaga->nama} ({$lembaga->id}) diset ke {$lembaga->kode_penomoran_jurnal}.");

        return self::SUCCESS;
    }

    private function usulkan(Lembaga $lembaga): string
    {
        try {
            return Lembaga::usulkanKodePenomoranJurnal($lembaga->id);
        } catch (JurnalKodePenomoranException) {
            return '— (tidak ada usulan otomatis)';
        }
    }

    private function unknownAction(string $action): int
    {
        $this->error("Aksi tidak dikenal: {$action}. Gunakan propose|status|assign.");

        return self::FAILURE;
    }
}
