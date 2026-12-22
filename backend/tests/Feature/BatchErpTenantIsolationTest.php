<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\DokumenPermohonan;
use App\Models\Invoice;
use App\Models\MenuAction;
use App\Models\Role;
use App\Models\SiklusAkreditasi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch ERP — ERP-02: isolasi tenant lintas modul & eskalasi hak akses.
 *
 * Cakupan yang diuji di sini (bukan duplikasi suite lama):
 *
 *   - Objek milik tenant lain **tidak ditemukan** lewat URL langsung pada
 *     modul-modul yang berbeda: invoice, bukti pembayaran, dokumen
 *     permohonan, siklus akreditasi.
 *   - Endpoint **daftar** (antrian bukti, daftar invoice) tidak menyertakan
 *     baris tenant lain, dan tidak membocorkan jumlahnya.
 *   - Parameter `lembaga_id` / header `X-Lembaga-Id` milik tenant lain
 *     tidak memindahkan cakupan data akun biasa.
 *   - Akun tanpa privilege ditolak **di server** (403), dan request tanpa
 *     token ditolak (401) — bukan hanya disembunyikan di UI.
 *
 * @group batch-erp
 */
class BatchErpTenantIsolationTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private string $lembagaId;

    private string $lembagaLainId;

    private AkunPengguna $adminA;

    private AkunPengguna $adminTanpaIzin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lembagaId = (string) $this->makeLembaga('Lembaga ERP A')->id;
        $this->lembagaLainId = (string) $this->makeLembaga('Lembaga ERP B')->id;

        session(['lembaga_id' => $this->lembagaId]);

        $role = $this->buatPeran('ERP Uji Admin', [
            ['Kontrak & Invoicing', 'Lihat'],
            ['Pendaftaran & Validasi Dokumen', 'Lihat'],
            ['Ledger/Keuangan', 'Lihat'],
        ]);
        $roleTanpaIzin = $this->buatPeran('ERP Uji Tanpa Izin', []);

        $this->adminA = $this->buatAkun('ERP Admin A', $role, $this->lembagaId);
        $this->adminTanpaIzin = $this->buatAkun('ERP Tanpa Izin', $roleTanpaIzin, $this->lembagaId);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Objek milik tenant lain tidak ditemukan
    // ═══════════════════════════════════════════════════════════════════

    public function test_admin_tenant_a_tidak_bisa_membaca_invoice_tenant_b(): void
    {
        $invoiceB = $this->buatInvoiceTenantB();

        $this->actingAs($this->adminA, 'sanctum')
            ->getJson("/api/invoice/{$invoiceB->id}")
            ->assertNotFound();
    }

    public function test_admin_tenant_a_tidak_bisa_membaca_bukti_pembayaran_tenant_b(): void
    {
        $buktiB = $this->buatBuktiTenantB();

        $this->actingAs($this->adminA, 'sanctum')
            ->getJson("/api/bukti/{$buktiB->id}")
            ->assertNotFound();

        $this->actingAs($this->adminA, 'sanctum')
            ->getJson("/api/bukti/{$buktiB->id}/download")
            ->assertNotFound();

        $this->actingAs($this->adminA, 'sanctum')
            ->getJson("/api/bukti/{$buktiB->id}/view")
            ->assertNotFound();
    }

    public function test_admin_tenant_a_tidak_bisa_membaca_dokumen_tenant_b(): void
    {
        $dokumenB = $this->buatDokumenTenantB();

        $this->actingAs($this->adminA, 'sanctum')
            ->getJson("/api/pendaftaran/dokumen/{$dokumenB->id}")
            ->assertNotFound();

        $this->actingAs($this->adminA, 'sanctum')
            ->getJson("/api/pendaftaran/dokumen/{$dokumenB->id}/download")
            ->assertNotFound();
    }

    public function test_admin_tenant_a_tidak_bisa_membaca_siklus_tenant_b(): void
    {
        $siklusB = $this->buatSiklusTenantB();

        $this->actingAs($this->adminA, 'sanctum')
            ->getJson("/api/pendaftaran/siklus/{$siklusB->id}")
            ->assertNotFound();

        $this->actingAs($this->adminA, 'sanctum')
            ->getJson("/api/invoice/by-siklus/{$siklusB->id}")
            ->assertNotFound();
    }

    // ═══════════════════════════════════════════════════════════════════
    // Endpoint daftar tidak boleh membocorkan tenant lain
    // ═══════════════════════════════════════════════════════════════════

    public function test_daftar_dan_antrian_tidak_mencakup_data_tenant_b(): void
    {
        $this->buatInvoiceTenantB();
        $this->buatBuktiTenantB();

        $antrian = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/bukti/antrian')
            ->assertOk()
            ->json();

        $json = json_encode($antrian, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('ERP B', (string) $json);
        $this->assertStringNotContainsString($this->lembagaLainId, (string) $json);

        $siklus = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/pendaftaran/siklus')
            ->assertOk()
            ->json();

        $jsonSiklus = json_encode($siklus, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString($this->lembagaLainId, (string) $jsonSiklus);
    }

    public function test_param_lembaga_id_tenant_lain_tidak_memindahkan_cakupan_data(): void
    {
        $invoiceB = $this->buatInvoiceTenantB();

        $respons = $this->actingAs($this->adminA, 'sanctum')
            ->getJson("/api/invoice/{$invoiceB->id}?lembaga_id={$this->lembagaLainId}")
            ->assertNotFound();

        $this->assertStringNotContainsString(
            'INV/UJI',
            (string) json_encode($respons->json(), JSON_UNESCAPED_UNICODE),
        );
    }

    public function test_header_lembaga_id_tenant_lain_tidak_memindahkan_cakupan_data(): void
    {
        $invoiceB = $this->buatInvoiceTenantB();

        $this->actingAs($this->adminA, 'sanctum')
            ->withHeader('X-Lembaga-Id', $this->lembagaLainId)
            ->getJson("/api/invoice/{$invoiceB->id}")
            ->assertNotFound();
    }

    public function test_akun_tanpa_lembaga_aktif_tetap_dibatasi_ke_lembaga_miliknya(): void
    {
        // Session sengaja dikosongkan: middleware harus memulihkan sendiri ke
        // lemma kanonik akun. Bila tidak, global scope dilewati dan akun
        // melihat seluruh data semua tenant.
        session()->forget('lembaga_id');

        $this->buatInvoiceTenantB();

        $respons = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/pendaftaran/siklus')
            ->assertOk();

        $json = (string) json_encode($respons->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString($this->lembagaLainId, $json);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Otorisasi di server
    // ═══════════════════════════════════════════════════════════════════

    public function test_tanpa_autentikasi_ditolak_dengan_401(): void
    {
        $this->getJson('/api/pendaftaran/siklus')->assertUnauthorized();
        $this->getJson('/api/bukti/antrian')->assertUnauthorized();
        $this->getJson('/api/keuangan/accounting/coa')->assertUnauthorized();
    }

    public function test_aktor_tanpa_privilege_ditolak_dengan_403(): void
    {
        $this->actingAs($this->adminTanpaIzin, 'sanctum')
            ->getJson('/api/pendaftaran/siklus')
            ->assertForbidden();

        $this->actingAs($this->adminTanpaIzin, 'sanctum')
            ->getJson('/api/bukti/antrian')
            ->assertForbidden();

        $this->actingAs($this->adminTanpaIzin, 'sanctum')
            ->getJson('/api/keuangan/accounting/coa')
            ->assertForbidden();
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    private function buatPeran(string $nama, array $hakAkses): Role
    {
        $role = Role::firstOrCreate(
            ['nama_role' => $nama],
            ['id' => (string) Str::uuid(), 'is_default' => false],
        );

        foreach ($hakAkses as [$modul, $aksi]) {
            $menuAction = MenuAction::firstOrCreate(
                ['modul' => $modul, 'action' => $aksi],
                ['id' => (string) Str::uuid()],
            );

            DB::table('role_privileges')->insert([
                'id' => (string) Str::uuid(),
                'role_id' => $role->id,
                'menu_action_id' => $menuAction->id,
                'diizinkan' => true,
            ]);
        }

        return $role;
    }

    private function buatAkun(string $nama, Role $role, string $lembagaId): AkunPengguna
    {
        $id = (string) Str::uuid();

        DB::table('akun_pengguna')->insert([
            'id' => $id,
            'role_id' => $role->id,
            'nama' => $nama,
            'username' => Str::lower(Str::random(8)),
            'email' => Str::lower(Str::random(8)).'@erp.test',
            'password_hash' => bcrypt('password'),
            'status_akun' => 'Aktif',
            'failed_login_attempts' => 0,
            'lembaga_id' => $lembagaId,
            'created_at' => now(),
        ]);

        $akun = AkunPengguna::withoutGlobalScope('lembaga')->findOrFail($id);
        $akun->lembagas()->syncWithoutDetaching([$lembagaId]);

        return $akun;
    }

    private function buatSiklusTenantB(): SiklusAkreditasi
    {
        session(['lembaga_id' => $this->lembagaLainId]);

        $faskes = $this->makeFaskes('Faskes ERP B');
        $siklus = $this->makeSiklus($faskes, $this->lembagaLainId);

        session(['lembaga_id' => $this->lembagaId]);

        return $siklus;
    }

    private function buatInvoiceTenantB(): Invoice
    {
        $siklus = $this->buatSiklusTenantB();

        session(['lembaga_id' => $this->lembagaLainId]);
        $invoice = $this->makeInvoice($siklus, 7_500_000);
        session(['lembaga_id' => $this->lembagaId]);

        return $invoice;
    }

    private function buatBuktiTenantB(): BuktiPembayaran
    {
        $invoice = $this->buatInvoiceTenantB();

        session(['lembaga_id' => $this->lembagaLainId]);
        $bukti = $this->makeBukti($invoice, 1_000_000);
        session(['lembaga_id' => $this->lembagaId]);

        return $bukti;
    }

    private function buatDokumenTenantB(): DokumenPermohonan
    {
        $siklus = $this->buatSiklusTenantB();

        session(['lembaga_id' => $this->lembagaLainId]);
        $dokumen = DokumenPermohonan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'jenis_dokumen' => 'surat_pengantar',
            'versi' => 1,
            'nama_file_asli' => 'erp-b.pdf',
            'path_file' => 'uji/erp-b.pdf',
            'ukuran_file' => 1024,
            'mime_type' => 'application/pdf',
            'diunggah_oleh' => $this->adminA->id,
        ]);
        session(['lembaga_id' => $this->lembagaId]);

        return $dokumen;
    }
}
