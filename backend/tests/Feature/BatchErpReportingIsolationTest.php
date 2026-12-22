<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\MenuAction;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch ERP — ERP-02/ERP-08: isolasi tenant pada endpoint **agregat**
 * (dasbor, ekspor, daftar pilihan) — bukan hanya pada endpoint detail.
 *
 * Endpoint detail sudah diperiksa oleh `BatchErpTenantIsolationTest`. Yang
 * diuji di sini adalah tempat paling rawan bocor: agregasi dan ekspor,
 * karena satu baris milik tenant lain cukup untuk membocorkan identitas,
 * nama, atau nominal.
 *
 * @group batch-erp
 */
class BatchErpReportingIsolationTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private string $lembagaId;

    private string $lembagaLainId;

    private AkunPengguna $adminA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lembagaId = (string) $this->makeLembaga('Lembaga ERP A')->id;
        $this->lembagaLainId = (string) $this->makeLembaga('Lembaga ERP B')->id;

        session(['lembaga_id' => $this->lembagaId]);

        $role = $this->buatPeran('ERP Uji Pelaporan', [
            ['Kontrak & Invoicing', 'Lihat'],
            ['Pendaftaran & Validasi Dokumen', 'Lihat'],
            ['Ledger/Keuangan', 'Lihat'],
            ['Ledger/Keuangan', 'Ekspor'],
            ['Dasbor Eksekutif', 'Lihat'],
        ]);

        $this->adminA = $this->buatAkun('ERP Admin Pelaporan', $role, $this->lembagaId);

        // Data keuangan minimal untuk masing-masing tenant.
        $this->buatJurnalTenant($this->lembagaId, 1_000_000, 'ERP A');
        $this->buatJurnalTenant($this->lembagaLainId, 7_000_000, 'ERP B');
    }

    public function test_dasbor_keuangan_hanya_mencerminkan_tenant_sendiri(): void
    {
        $respons = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/keuangan/accounting/dashboard')
            ->assertOk();

        $json = (string) json_encode($respons->json(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('ERP B', $json);
        $this->assertStringNotContainsString($this->lembagaLainId, $json);
    }

    public function test_dasbor_piutang_tidak_mencakup_piutang_tenant_lain(): void
    {
        $respons = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/piutang/dasbor')
            ->assertOk();

        $json = (string) json_encode($respons->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString($this->lembagaLainId, $json);
    }

    public function test_rekonsiliasi_per_faskes_tidak_mencakup_faskes_tenant_lain(): void
    {
        $respons = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/dasbor/rekonsiliasi/per-faskes')
            ->assertOk();

        $json = (string) json_encode($respons->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('ERP B', $json);
    }

    public function test_ekspor_bukti_potong_tidak_memuat_baris_tenant_lain(): void
    {
        $respons = $this->actingAs($this->adminA, 'sanctum')
            ->get('/api/keuangan/bukti-potong/export-xml');

        $respons->assertOk();

        $isi = (string) $respons->getContent();
        $this->assertStringNotContainsString('ERP B', $isi);
        $this->assertStringNotContainsString($this->lembagaLainId, $isi);
    }

    public function test_opsi_lembaga_hanya_memuat_lembaga_yang_diizinkan(): void
    {
        // Tanpa privilege "Master Data, Lihat", pemilih lembaga di header
        // hanya boleh memuat lemma yang memang boleh dipakai akun ini.
        $respons = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/lembaga-opsi')
            ->assertOk();

        $json = (string) json_encode($respons->json(), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString($this->lembagaId, $json);
        $this->assertStringNotContainsString($this->lembagaLainId, $json);
        $this->assertStringNotContainsString('ERP B', $json);
    }

    public function test_akun_dengan_privilege_master_data_melihat_semua_lembaga(): void
    {
        // Kontrak yang disepakati: privilege "Master Data, Lihat" memang
        // memberi akses daftar seluruh lembaga (kebutuhan admin master).
        $role = $this->buatPeran('ERP Uji Master Data', [
            ['Master Data', 'Lihat'],
        ]);
        $akun = $this->buatAkun('ERP Admin Master Data', $role, $this->lembagaId);

        $respons = $this->actingAs($akun, 'sanctum')
            ->getJson('/api/lembaga-opsi')
            ->assertOk();

        $json = (string) json_encode($respons->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($this->lembagaLainId, $json);
    }

    public function test_endpoint_daftar_modul_adalah_stub_tanpa_data(): void
    {
        // Endpoint `/api/*-list` serves sebagai sumber menu modul di
        // frontend. Bila suatu saat berubah menjadi data nyata, Harvey
        // ini akan gagal — jadi penanda bahwa endpoint itu berubah sifat.
        $respons = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/invoice-list')
            ->assertOk();

        $this->assertSame([], $respons->json('data'));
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

    /**
     * Satu jurnal seimbang milik tenant tertentu, pada akun kas & pendapatan
     * milik tenant tersebut.
     */
    private function buatJurnalTenant(string $lembagaId, float $nominal, string $penanda): void
    {
        session(['lembaga_id' => $lembagaId]);

        $kas = Coa::create([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $lembagaId,
            'kode' => '1102',
            'nama' => 'Bank '.$penanda,
            'jenis' => Coa::JENIS_AKTIVA_LANCAR,
            'kelompok' => Coa::KELOMPOK_DEBIT,
            'is_aktif' => true,
            'urutan' => 0,
        ]);

        $pendapatan = Coa::create([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $lembagaId,
            'kode' => '4101',
            'nama' => 'Pendapatan '.$penanda,
            'jenis' => Coa::JENIS_PENDAPATAN,
            'kelompok' => Coa::KELOMPOK_KREDIT,
            'is_aktif' => true,
            'urutan' => 0,
        ]);

        $jurnal = JurnalUmum::create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/ERP/'.$penanda.'/'.Str::upper(Str::random(4)),
            'tanggal' => now()->startOfMonth()->toDateString(),
            'keterangan' => 'Jurnal '.$penanda,
            'total_debit' => $nominal,
            'total_kredit' => $nominal,
            'dibuat_oleh' => null,
        ]);

        JurnalUmumDetail::create([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnal->id,
            'coa_id' => $kas->id,
            'debit' => $nominal,
            'kredit' => 0,
        ]);

        JurnalUmumDetail::create([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnal->id,
            'coa_id' => $pendapatan->id,
            'debit' => 0,
            'kredit' => $nominal,
        ]);

        session(['lembaga_id' => $this->lembagaId]);
    }
}
