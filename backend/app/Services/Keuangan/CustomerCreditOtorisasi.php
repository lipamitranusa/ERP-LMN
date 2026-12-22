<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditAuthorizationException;
use App\Models\AkunPengguna;
use App\Models\MenuAction;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Otorisasi jalur customer credit.
 *
 * ## Prinsip
 *
 *   - **Default deny.** Tanpa actor yang sah, tanpa izin, tanpa tenant, atau
 *     tanpa keanggotaan tenant → operasi ditolak.
 *   - **Tenant eksplisit.** Setiap pemeriksaan menerima `lembagaId` dari
 *     pemanggil; tidak ada fallback ke session.
 *   - **Pemisahan tugas ditegakkan di sini, bukan hanya di middleware.**
 *     Pemohon tidak boleh menyetujui permintaannya sendiri. Karena satu
 *     akun bisa memegang izin gabungan, aturan ini harus hidup di lapisan
 *     servis — bukan bergantung pada `privilege` middleware.
 *   - **Tanpa kebocoran lintas tenant.** Sumber daya milik tenant lain tidak
 *     boleh "ditemukan" lewat pesan error yang membocorkan keberadaannya.
 *
 * ## Pendaftaran peran dan izin
 *
 * `daftarkan()` **hanya** boleh dipanggil pada lingkungan `testing`.
 * Tidak ada seed operasional, tidak ada hibah otomatis ke peran yang
 * sudah ada, dan tidak ada provisioning akun COA. Peran dan izin dibuat
 * sebagai fixture sekali pakai supaya batch ini bisa diuji tanpa
 * menyentuh data operasional.
 */
class CustomerCreditOtorisasi
{
    /**
     * Daftarkan aksi izin, peran, dan hibahannya.
     *
     * Idempotent: aman dipanggil berkali-kali.
     *
     * @throws CustomerCreditAuthorizationException bila dipanggil di luar
     *                                              lingkungan testing
     */
    public function daftarkan(): void
    {
        $this->assertLingkunganTesting();

        DB::transaction(function (): void {
            $menuActionIds = [];

            foreach (CustomerCreditHakAkses::SEMUA_AKSI as $aksi) {
                $menuActionIds[$aksi] = $this->menuActionId($aksi);
            }

            foreach (CustomerCreditHakAkses::IZIN_PERAN as $namaPeran => $izin) {
                $roleId = $this->roleId($namaPeran);

                foreach ($izin as $aksi) {
                    $this->beriIzin($roleId, $menuActionIds[$aksi]);
                }
            }
        });
    }

    /**
     * Id menu_action untuk satu aksi, dibuat bila belum ada.
     */
    private function menuActionId(string $aksi): string
    {
        $ada = MenuAction::where('modul', CustomerCreditHakAkses::MODUL)
            ->where('action', $aksi)
            ->first();

        if ($ada) {
            return (string) $ada->id;
        }

        $id = (string) Str::uuid();

        DB::table('menu_actions')->insert([
            'id' => $id,
            'modul' => CustomerCreditHakAkses::MODUL,
            'action' => $aksi,
        ]);

        return $id;
    }

    /**
     * Id peran, dibuat bila belum ada.
     */
    private function roleId(string $namaPeran): string
    {
        $ada = Role::where('nama_role', $namaPeran)->first();

        if ($ada) {
            return (string) $ada->id;
        }

        $id = (string) Str::uuid();

        DB::table('roles')->insert([
            'id' => $id,
            'nama_role' => $namaPeran,
            'is_default' => false,
        ]);

        return $id;
    }

    /**
     * Beri satu izin ke satu peran.
     */
    private function beriIzin(string $roleId, string $menuActionId): void
    {
        $ada = DB::table('role_privileges')
            ->where('role_id', $roleId)
            ->where('menu_action_id', $menuActionId)
            ->first();

        if ($ada) {
            if (! $ada->diizinkan) {
                DB::table('role_privileges')
                    ->where('id', $ada->id)
                    ->update(['diizinkan' => true]);
            }

            return;
        }

        DB::table('role_privileges')->insert([
            'id' => (string) Str::uuid(),
            'role_id' => $roleId,
            'menu_action_id' => $menuActionId,
            'diizinkan' => true,
        ]);
    }

    /**
     * Akunpegawai harus punya izin `aksi` dan anggota tenant `lembagaId`.
     *
     * @throws CustomerCreditAuthorizationException
     */
    public function assertIzin(AkunPengguna $aktor, string $aksi, string $lembagaId): void
    {
        $this->assertAksiSah($aksi);
        $this->assertAnggotaLembaga($aktor, $lembagaId);

        if (! $aktor->hasPrivilege(CustomerCreditHakAkses::MODUL, $aksi)) {
            throw new CustomerCreditAuthorizationException(sprintf(
                'Akun tidak memiliki izin "%s" pada modul "%s".',
                $aksi,
                CustomerCreditHakAkses::MODUL,
            ));
        }
    }

    /**
     * Akunpegawai harus anggota tenant yang diminta.
     *
     * Keanggotaan dicek lewat `akun_pengguna_lembaga.akun_pengguna_id` —
     * pivot multi-lembaga — atau lewat `lembaga_id` langsung untuk akun
     * single-lembaga.
     *
     * @throws CustomerCreditAuthorizationException
     */
    public function assertAnggotaLembaga(AkunPengguna $aktor, string $lembagaId): void
    {
        if (trim($lembagaId) === '') {
            throw new CustomerCreditAuthorizationException(
                'Tenant wajib disebutkan eksplisit, operasi customer credit ditolak.'
            );
        }

        if (! $aktor->belongsToLembaga($lembagaId)) {
            throw new CustomerCreditAuthorizationException(
                'Akun bukan anggota tenant yang diminta, operasi customer credit ditolak.'
            );
        }
    }

    /**
     * Pemohon tidak boleh menjadi pemberi persetujuan atas permintaannya
     * sendiri.
     *
     * Aturan ini berlaku untuk `Setujui` dan `Tolak` — bukan hanya Setujui.
     * Penolakan atas permintaan sendiri sama-sama melanggar pemisahan
     * tugas, dan menolak permintaan sendiri bisa dipakai untuk membebaskan
     * dana tanpa jejak.
     *
     * @throws CustomerCreditAuthorizationException
     */
    public function assertBukanPemohon(AkunPengguna $aktor, string $requestedBy, string $lembagaId): void
    {
        $this->assertAnggotaLembaga($aktor, $lembagaId);

        if ((string) $requestedBy === (string) $aktor->id) {
            throw new CustomerCreditAuthorizationException(
                'Permintaan tidak boleh diputuskan oleh pemohonnya sendiri. '
                .'Pemisahan tugas menuntut pemberi persetujuan yang berbeda dari pemohon.'
            );
        }
    }

    /**
     * Aksi yang diminta harus termasuk dalam daftar izin yang sah.
     *
     * @throws CustomerCreditAuthorizationException
     */
    public function assertAksiSah(string $aksi): void
    {
        if (! in_array($aksi, CustomerCreditHakAkses::SEMUA_AKSI, true)) {
            throw new CustomerCreditAuthorizationException(sprintf(
                'Izin "%s" tidak dikenal pada modul "%s".',
                $aksi,
                CustomerCreditHakAkses::MODUL,
            ));
        }
    }

    /**
     * Sumber daya harus milik tenant yang diminta.
     *
     * @throws CustomerCreditAuthorizationException
     */
    public function assertMilikTenant(mixed $sumber, string $lembagaId, string $label): void
    {
        $milik = null;

        if (is_object($sumber) && isset($sumber->lembaga_id)) {
            $milik = (string) $sumber->lembaga_id;
        }

        if ($milik === null || $milik !== (string) $lembagaId) {
            throw new CustomerCreditAuthorizationException(sprintf(
                '%s tidak ditemukan pada tenant yang diminta, operasi customer credit ditolak.',
                $label,
            ));
        }
    }

    /**
     * Pendaftaran peran hanya sah di lingkungan testing.
     *
     * @throws CustomerCreditAuthorizationException
     */
    private function assertLingkunganTesting(): void
    {
        if (! app()->environment('testing')) {
            throw new CustomerCreditAuthorizationException(
                'Pendaftaran peran dan izin customer credit hanya sah pada lingkungan testing. '
                .'Peran dan izin operasional adalah langkah provisioning terpisah yang belum diizinkan.'
            );
        }
    }
}
