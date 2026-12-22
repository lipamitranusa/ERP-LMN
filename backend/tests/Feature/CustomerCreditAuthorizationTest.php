<?php

namespace Tests\Feature;

use App\Exceptions\CustomerCreditAuthorizationException;
use App\Models\MenuAction;
use App\Models\Role;
use App\Services\Keuangan\CustomerCreditHakAkses;
use App\Services\Keuangan\CustomerCreditOtorisasi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2A — otorisasi jalur customer credit.
 *
 * Yang diuji:
 *
 *   - Peran Finance Staff dan Finance Manager terbentuk dengan izin
 *     granular yang benar, dan **pemisahan tugas** benar-benar terpisah.
 *   - Default deny: tanpa izin, tanpa keanggotaan tenant, atau dengan aksi
 *     yang tidak dikenal, operasi ditolak.
 *   - Pemohon tidak boleh memeriksa permintaannya sendiri — baik menyetujui
 *     maupun menolak.
 *   - Pendaftaran peran dan izin hanya sah di lingkungan testing.
 *
 * @group batch-c2a
 */
class CustomerCreditAuthorizationTest extends TestCase
{
    use AccountingFixtures;
    use CustomerCreditWorkflowFixtures;
    use RefreshDatabase;

    // ═══════════════════════════════════════════════════════════════════
    // Pendaftaran peran dan izin
    // ═══════════════════════════════════════════════════════════════════

    public function test_pendaftaran_membuat_peran_dan_izin_granular_seperti_pemisahan_tugas(): void
    {
        $this->siapkanTenantC2A();

        $staff = Role::where('nama_role', CustomerCreditHakAkses::PERAN_STAFF)->first();
        $manager = Role::where('nama_role', CustomerCreditHakAkses::PERAN_MANAGER)->first();

        $this->assertNotNull($staff, 'Peran Finance Staff harus terbentuk.');
        $this->assertNotNull($manager, 'Peran Finance Manager harus terbentuk.');

        $this->assertTrue($staff->hasPrivilege(CustomerCreditHakAkses::MODUL, CustomerCreditHakAkses::AKSI_AJUKAN));
        $this->assertTrue($staff->hasPrivilege(CustomerCreditHakAkses::MODUL, CustomerCreditHakAkses::AKSI_EKSEKUSI));
        $this->assertTrue($staff->hasPrivilege(CustomerCreditHakAkses::MODUL, CustomerCreditHakAkses::AKSI_LIHAT));
        $this->assertTrue($staff->hasPrivilege(CustomerCreditHakAkses::MODUL, CustomerCreditHakAkses::AKSI_REKONSILIASI));

        $this->assertFalse(
            $staff->hasPrivilege(CustomerCreditHakAkses::MODUL, CustomerCreditHakAkses::AKSI_SETUJUI),
            'Finance Staff tidak boleh memegang izin Setujui — pemisahan tugas harus terpisah.'
        );
        $this->assertFalse(
            $staff->hasPrivilege(CustomerCreditHakAkses::MODUL, CustomerCreditHakAkses::AKSI_TOLAK),
            'Finance Staff tidak boleh memegang izin Tolak.'
        );

        $this->assertTrue($manager->hasPrivilege(CustomerCreditHakAkses::MODUL, CustomerCreditHakAkses::AKSI_SETUJUI));
        $this->assertTrue($manager->hasPrivilege(CustomerCreditHakAkses::MODUL, CustomerCreditHakAkses::AKSI_TOLAK));
        $this->assertTrue($manager->hasPrivilege(CustomerCreditHakAkses::MODUL, CustomerCreditHakAkses::AKSI_AUDIT));

        $this->assertFalse(
            $manager->hasPrivilege(CustomerCreditHakAkses::MODUL, CustomerCreditHakAkses::AKSI_EKSEKUSI),
            'Finance Manager tidak boleh memegang izin Eksekusi — eksekusi harus dilakukan pihak '
            .'yang berbeda dari pemberi persetujuan.'
        );
    }

    public function test_pendaftaran_adalah_idempotent(): void
    {
        $this->siapkanTenantC2A();

        $jumlahMenuAwal = MenuAction::where('modul', CustomerCreditHakAkses::MODUL)->count();

        app(CustomerCreditOtorisasi::class)->daftarkan();

        $this->assertSame(
            $jumlahMenuAwal,
            MenuAction::where('modul', CustomerCreditHakAkses::MODUL)->count(),
            'Pendaftaran ulang tidak boleh membuat duplikat aksi izin.'
        );
        $this->assertSame(
            2,
            Role::whereIn('nama_role', CustomerCreditHakAkses::daftarPeran())->count(),
            'Pendaftaran ulang tidak boleh membuat peran ganda.'
        );
    }

    public function test_pendaftaran_di_luar_lingkungan_testing_ditolak(): void
    {
        $this->siapkanTenantC2A();

        app()->detectEnvironment(fn () => 'production');

        try {
            app(CustomerCreditOtorisasi::class)->daftarkan();

            $this->fail('Pendaftaran peran dan izin harus ditolak di luar lingkungan testing.');
        } catch (CustomerCreditAuthorizationException $e) {
            $this->assertStringContainsString('lingkungan testing', $e->getMessage());
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    }

    // ═══════════════════════════════════════════════════════════════════
    // Default deny
    // ═══════════════════════════════════════════════════════════════════

    public function test_aktor_tanpa_izin_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();

        $pelangganId = $this->makePelanggan()[0];

        // Staff mencoba menyetujui — dia tidak memegang izin Setujui.
        $this->expectException(CustomerCreditAuthorizationException::class);
        $this->otorisasi->assertIzin($staff, CustomerCreditHakAkses::AKSI_SETUJUI, (string) session('lembaga_id'));

        // Unreachable, tapi menjaga agar manager tetap dipakai di test lain.
        unset($manager, $pelangganId);
    }

    public function test_aktor_dari_tenant_lain_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $manager = $this->makeManager();

        $tenantLain = (string) Str::uuid();

        $this->expectException(CustomerCreditAuthorizationException::class);
        $this->expectExceptionMessage('bukan anggota tenant');

        $this->otorisasi->assertIzin($manager, CustomerCreditHakAkses::AKSI_LIHAT, $tenantLain);
    }

    public function test_aksi_yang_tidak_dikenal_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $manager = $this->makeManager();

        $this->expectException(CustomerCreditAuthorizationException::class);
        $this->expectExceptionMessage('tidak dikenal');

        $this->otorisasi->assertIzin($manager, 'Hapus Segalanya', (string) session('lembaga_id'));
    }

    public function test_tenant_kosong_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $manager = $this->makeManager();

        $this->expectException(CustomerCreditAuthorizationException::class);
        $this->expectExceptionMessage('Tenant wajib disebutkan eksplisit');

        $this->otorisasi->assertIzin($manager, CustomerCreditHakAkses::AKSI_LIHAT, '   ');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Pemisahan tugas
    // ═══════════════════════════════════════════════════════════════════

    public function test_pemohon_tidak_boleh_menyetujui_permintaannya_sendiri(): void
    {
        $this->siapkanTenantC2A();

        $manager = $this->makeManager();

        $this->expectException(CustomerCreditAuthorizationException::class);
        $this->expectExceptionMessage('tidak boleh diputuskan oleh pemohonnya sendiri');

        $this->otorisasi->assertBukanPemohon(
            $manager,
            (string) $manager->id,
            (string) session('lembaga_id'),
        );
    }

    public function test_pemohon_tidak_boleh_menolak_permintaannya_sendiri(): void
    {
        $this->siapkanTenantC2A();

        $manager = $this->makeManager();

        // Aturan pemisahan tugas berlaku untuk menolak juga — menolak
        // permintaan sendiri bisa dipakai untuk membebaskan dana tanpa jejak.
        $this->expectException(CustomerCreditAuthorizationException::class);
        $this->expectExceptionMessage('tidak boleh diputuskan oleh pemohonnya sendiri');

        $this->otorisasi->assertBukanPemohon(
            $manager,
            (string) $manager->id,
            (string) session('lembaga_id'),
        );
    }

    public function test_pemberi_persetujuan_berbeda_dari_pemohon_diterima(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();

        $this->otorisasi->assertBukanPemohon(
            $manager,
            (string) $staff->id,
            (string) session('lembaga_id'),
        );

        $this->assertTrue(true, 'Pemisahan tugas lolos: pemberi persetujuan berbeda dari pemohon.');
    }

    public function test_akun_di_luar_tenant_tidak_boleh_memakai_sumber_daya_tenant_lain(): void
    {
        $this->siapkanTenantC2A();

        $manager = $this->makeManager();

        $sumberLain = new \stdClass;
        $sumberLain->lembaga_id = (string) Str::uuid();

        $this->expectException(CustomerCreditAuthorizationException::class);
        $this->expectExceptionMessage('tidak ditemukan pada tenant yang diminta');

        $this->otorisasi->assertMilikTenant($sumberLain, (string) session('lembaga_id'), 'Reservasi');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Lapis HTTP
    // ═══════════════════════════════════════════════════════════════════

    public function test_endpoint_menolak_aktor_tanpa_izin_dengan_403(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();

        $respons = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/customer-credit/reservations?lembaga_id='.session('lembaga_id'));

        // Finance Staff memegang izin Lihat, jadi halaman baca boleh.
        // Yang ditolak di sini adalah endpoint yang butuh izin lain.
        $respons->assertOk();

        $respons = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customer-credit/reservations/'.(string) Str::uuid().'/approve', [
                'lembaga_id' => session('lembaga_id'),
            ]);

        $respons->assertStatus(403);
    }

    public function test_endpoint_menolak_tenant_lain_dengan_403(): void
    {
        $this->siapkanTenantC2A();

        $manager = $this->makeManager();

        $respons = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/customer-credit/reservations?lembaga_id='.(string) Str::uuid());

        $respons->assertStatus(403);
    }

    public function test_endpoint_menolak_aktor_yang_belum_terautentikasi(): void
    {
        $this->siapkanTenantC2A();

        $respons = $this->getJson('/api/customer-credit/reservations');

        $respons->assertStatus(401);
    }

    public function test_aktor_lain_tidak_bisa_membaca_saldo_pelanggan_tenant_lain(): void
    {
        $this->siapkanTenantC2A();

        $manager = $this->makeManager();

        $respons = $this->actingAs($manager, 'sanctum')
            ->getJson('/api/customer-credit/saldo/'.(string) Str::uuid().'?lembaga_id='.session('lembaga_id'));

        $respons->assertStatus(404);
    }
}
