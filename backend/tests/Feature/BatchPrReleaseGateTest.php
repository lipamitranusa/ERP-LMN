<?php

namespace Tests\Feature;

use App\Exceptions\TaxRuleNotFoundException;
use App\Models\AkunPengguna;
use App\Models\AuditTrail;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\Laporan;
use App\Models\LaporanVerifikasi;
use App\Models\LedgerEntry;
use App\Models\MenuAction;
use App\Models\Penugasan;
use App\Models\Role;
use App\Models\TenagaAhli;
use App\Models\VerifikasiItem;
use App\Services\Keuangan\InMemoryTaxRuleRepository;
use App\Services\Keuangan\TaxCalculationRequest;
use App\Services\Keuangan\TaxConfigurationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch PR — Gerbang rilis (release gate).
 *
 * Kelas ini **bukan** audit akuntansi baru. Isinya adalah bukti fail-closed
 * untuk jalur yang harus terkunci sebelum produksi, ditambah regresi untuk
 * dua kebocoran lintas tenant yang ditemukan pada Batch PR:
 *
 *   - BA-PR-01: endpoint jejak audit tidak dibatasi lembaga → jejak audit
 *     lembaga lain bisa dibaca akun berprivilege pada lembaga berbeda.
 *   - BA-PR-02: global scope per-lembaga dilewati bila session lemma kosong
 *     (akun tanpa lemma) → akun tersebut melihat seluruh data semua lemma.
 *
 * Jalur yang sengaja **tidak** dibuka di sini (tetap terkunci / pending
 * kebijakan): penutupan tahunan (AF-R09/AF-R11), activation aturan pajak
 * tanpa evidence (AF-R03), dan seluruh 8 aturan pajak yang belum lolos
 * gerbang bukti.
 *
 * @group batch-pr
 */
class BatchPrReleaseGateTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private string $lembagaId;

    private string $lembagaLainId;

    private AkunPengguna $adminA;

    private AkunPengguna $keuanganA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lembagaId = (string) $this->makeLembaga('Lembaga PR A')->id;
        $this->lembagaLainId = (string) $this->makeLembaga('Lembaga PR B')->id;

        session(['lembaga_id' => $this->lembagaId]);

        $roleAudit = $this->buatPeran('PR Uji Audit', [
            ['Pengaturan Hak Akses', 'Lihat'],
        ]);
        $roleKeuangan = $this->buatPeran('PR Uji Keuangan', [
            ['Ledger/Keuangan', 'Lihat'],
            ['Ledger/Keuangan', 'Tambah'],
        ]);

        $this->adminA = $this->buatAkun('PR Admin A', $roleAudit, $this->lembagaId);
        $this->keuanganA = $this->buatAkun('PR Keuangan A', $roleKeuangan, $this->lembagaId);
    }

    // ═══════════════════════════════════════════════════════════════════
    // BA-PR-01 — jejak audit wajib terbatas pada lembaga aktif
    // ═══════════════════════════════════════════════════════════════════

    public function test_jejak_audit_tenant_lain_tidak_terbaca(): void
    {
        $auditB = $this->buatAuditTrailTenantB();

        $respons = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/admin/audit-trail')
            ->assertOk();

        $json = json_encode($respons->json(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString((string) $auditB->id, (string) $json);
        $this->assertStringNotContainsString('PR Aksi Tenant B', (string) $json);
        $this->assertStringNotContainsString($this->lembagaLainId, (string) $json);
    }

    public function test_jejak_audit_lembaga_aktif_tetap_terbaca(): void
    {
        $auditA = $this->buatAuditTrailLembagaA();

        $respons = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/admin/audit-trail')
            ->assertOk();

        $this->assertStringContainsString((string) $auditA->id, json_encode($respons->json(), JSON_UNESCAPED_UNICODE));
    }

    // ═══════════════════════════════════════════════════════════════════
    // BA-PR-02 — tanpa lemma yang bisa dibuktikan, request ditolak
    // ═══════════════════════════════════════════════════════════════════

    public function test_akun_tanpa_lembaga_aktif_ditolak_dengan_403(): void
    {
        // Jalur pemulihan: profil & ganti lemma tetap boleh dilayani supaya
        // akun tanpa lemma bisa memilih lemma — endpoint ini tidak
        // mengembalikan data tenant.
        // Akun tanpa faskes, tanpa tenaga ahli, dan tanpa lemma: session
        // lemma tidak pernah terisi, sehingga global scope dilewati.
        $role = $this->buatPeran('PR Uji Tanpa Lembaga', [
            ['Ledger/Keuangan', 'Lihat'],
        ]);
        $tanpaLembaga = $this->buatAkunTanpaLembaga('PR Tanpa Lembaga', $role);

        $this->actingAs($tanpaLembaga, 'sanctum')
            ->getJson('/api/keuangan/accounting/jurnal')
            ->assertForbidden();
    }

    public function test_akun_tanpa_lembaga_aktif_tetap_bisa_mengakses_endpoint_pemilihan_lemma(): void
    {
        $role = $this->buatPeran('PR Uji Tanpa Lembaga Profil', [
            ['Ledger/Keuangan', 'Lihat'],
        ]);
        $tanpaLembaga = $this->buatAkunTanpaLembaga('PR Tanpa Lembaga Profil', $role);

        // /api/auth/me tidak mengembalikan data tenant — harus tetap bisa
        // dilayani agar akun tersebut punya jalur memilih lemma.
        $this->actingAs($tanpaLembaga, 'sanctum')
            ->getJson('/api/auth/me')
            ->assertOk();

        // Endpoint data tetap fail-closed.
        $this->actingAs($tanpaLembaga, 'sanctum')
            ->getJson('/api/keuangan/accounting/jurnal')
            ->assertForbidden();
    }

    // ═══════════════════════════════════════════════════════════════════
    // AF-R09 / AF-R11 — penutupan tahunan tetap read-only
    // ═══════════════════════════════════════════════════════════════════

    public function test_tidak_ada_rute_tulis_untuk_penutupan_tahunan(): void
    {
        $metodeTulis = ['POST', 'PUT', 'PATCH', 'DELETE'];
        $ditemukan = [];

        foreach (Route::getRoutes() as $rute) {
            $uri = $rute->uri();
            $metode = array_map('strtoupper', $rute->methods());

            if (! str_contains($uri, 'tutup-buku/tahun')) {
                continue;
            }

            if (array_intersect($metode, $metodeTulis) !== []) {
                $ditemukan[] = $uri.' ['.implode(',', $metode).']';
            }
        }

        $this->assertSame(
            [],
            $ditemukan,
            'Penutupan tahunan tidak boleh punya rute tulis via HTTP: '.implode('; ', $ditemukan),
        );

        // Penutupan bulanan (pembekuan periode) tetap fungsi dan bukan bagian
        // dari gerbang ini.
        $metodeBulanan = [];

        foreach (Route::getRoutes() as $rute) {
            if ($rute->uri() === 'api/keuangan/tutup-buku') {
                $metodeBulanan = array_merge($metodeBulanan, array_map('strtoupper', $rute->methods()));
            }
        }

        $this->assertContains(
            'POST',
            $metodeBulanan,
            'Penutupan bulanan harus tetap punya rute tulis.',
        );
    }

    public function test_service_penutupan_tahunan_tidak_dipakai_oleh_controller_http(): void
    {
        $folder = app_path('Http/Controllers');
        $pemakai = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder));

        foreach ($iterator as $berkas) {
            if (! $berkas->isFile() || $berkas->getExtension() !== 'php') {
                continue;
            }

            $isi = (string) file_get_contents($berkas->getPathname());

            // Panggilan method penulisan jurnal penutupan tahunan. Pemanggilan
            // baca (`pratinjau`) tetap boleh ada.
            if (str_contains($isi, '->tutupTahun(')) {
                $pemakai[] = $berkas->getFilename();
            }
        }

        $this->assertSame(
            [],
            $pemakai,
            'PenutupanTahunService::tutupTahun() tidak boleh dipanggil dari controller HTTP tanpa persetujuan terpisah.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // AF-R03 — menulis master pajak tidak boleh mengaktifkan mesin pajak
    // ═══════════════════════════════════════════════════════════════════

    public function test_menulis_konfigurasi_pajak_tidak_mengaktifkan_mesin_pajak_terverifikasi(): void
    {
        $this->actingAs($this->keuanganA, 'sanctum')
            ->postJson('/api/keuangan/konfigurasi-pajak', [
                'jenis_pajak' => 'pph21',
                'tarif_persen' => 5,
                'berlaku_sejak' => '2026-01-01',
                'keterangan' => 'Uji gerbang rilis',
            ])
            ->assertCreated();

        // Master tarif legacy tidak boleh membuat mesin pajak evidence-gated
        // aktif. Mesin harus tetap gagal tertutup.
        $konfigurasi = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        try {
            $konfigurasi->hitung(new TaxCalculationRequest(
                tenantId: $this->lembagaId,
                eventId: 'event-batch-pr',
                jenisPajak: 'pph21',
                kategoriPajak: 'bukan_pegawai',
                nilaiDasar: '1000000.00',
                tanggalEkonomi: '2026-03-05',
                dihitungPada: '2026-03-05 09:00:00',
            ));

            $this->fail('Mesin pajak seharusnya tetap gagal tertutup tanpa aturan terverifikasi.');
        } catch (TaxRuleNotFoundException $e) {
            $this->assertStringContainsString('pajak', strtolower($e->getMessage()));
        }
    }

    // ═══════════════════════════════════════════════════════════════════
    // Isolasi tenant pada jalur keuangan
    // ═══════════════════════════════════════════════════════════════════

    public function test_jurnal_tenant_lain_tidak_terbaca_lewat_endpoint_jurnal(): void
    {
        $jurnalB = $this->buatJurnalTenantB();

        $daftar = $this->actingAs($this->keuanganA, 'sanctum')
            ->getJson('/api/keuangan/accounting/jurnal')
            ->assertOk();

        $json = json_encode($daftar->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString((string) $jurnalB->id, (string) $json);

        $this->actingAs($this->keuanganA, 'sanctum')
            ->getJson("/api/keuangan/accounting/jurnal/{$jurnalB->id}")
            ->assertNotFound();
    }

    public function test_entri_honor_tenant_lain_tidak_muncul_di_daftar_outstanding(): void
    {
        $entryB = $this->buatHonorEntryTenantB();

        $respons = $this->actingAs($this->keuanganA, 'sanctum')
            ->getJson('/api/keuangan/ap-honor/outstanding')
            ->assertOk();

        $json = json_encode($respons->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString((string) $entryB->id, (string) $json);
        $this->assertStringNotContainsString($this->lembagaLainId, (string) $json);
    }

    // ═══════════════════════════════════════════════════════════════════
    // BA-ERP-07 — workspace verifikasi (SPA Verifikator)
    // ═══════════════════════════════════════════════════════════════════

    public function test_workspace_verifikasi_hanya_menampilkan_penugasan_milik_sendiri(): void
    {
        $akun = $this->buatAkunVerifikator('PR Verifikator A', $this->lembagaId);
        $lvA = $this->buatWorkspaceVerifikasi($akun, $this->lembagaId, 'PR Workspace A');
        $lvB = $this->buatWorkspaceVerifikasiLain($this->lembagaLainId, 'PR Workspace B');

        $respons = $this->actingAs($akun, 'sanctum')
            ->getJson('/api/verifikasi/workspace')
            ->assertOk();

        $json = json_encode($respons->json(), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString((string) $lvA->id, $json);
        $this->assertStringNotContainsString((string) $lvB->id, $json);
    }

    public function test_workspace_verifikasi_menampilkan_hanya_item_punya_penugasan_sendiri(): void
    {
        $akun = $this->buatAkunVerifikator('PR Verifikator Item', $this->lembagaId);
        $lvA = $this->buatWorkspaceVerifikasi($akun, $this->lembagaId, 'PR Workspace Item A');
        $lvB = $this->buatWorkspaceVerifikasiLain($this->lembagaLainId, 'PR Workspace Item B');

        $respons = $this->actingAs($akun, 'sanctum')
            ->getJson('/api/verifikasi/workspace/'.$lvA->id)
            ->assertOk();

        $json = json_encode($respons->json(), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString((string) $lvA->id, $json);
        $this->assertStringNotContainsString((string) $lvB->id, $json);
    }

    public function test_workspace_verifikasi_tenant_lain_tidak_dapat_diambil_langsung(): void
    {
        $akun = $this->buatAkunVerifikator('PR Verifikator Isolasi', $this->lembagaId);
        $lvB = $this->buatWorkspaceVerifikasiLain($this->lembagaLainId, 'PR Workspace Isolasi');

        $this->actingAs($akun, 'sanctum')
            ->getJson('/api/verifikasi/workspace/'.$lvB->id)
            ->assertNotFound();
    }

    public function test_workspace_verifikasi_milik_verifikator_lain_di_lembaga_sama_tidak_dapat_dibuka(): void
    {
        $akun = $this->buatAkunVerifikator('PR Verifikator Horizontal', $this->lembagaId);
        $lvLain = $this->buatWorkspaceVerifikasiLain($this->lembagaId, 'PR Workspace Horizontal');

        // Akses horizontal: verifikator lain di lemma yang sama.
        $this->actingAs($akun, 'sanctum')
            ->getJson('/api/verifikasi/workspace/'.$lvLain->id)
            ->assertForbidden();

        $this->actingAs($akun, 'sanctum')
            ->getJson('/api/verifikasi/'.$lvLain->id.'/preview-final')
            ->assertForbidden();
    }

    public function test_item_verifikasi_milik_verifikator_lain_tidak_dapat_diubah(): void
    {
        $akun = $this->buatAkunVerifikator('PR Verifikator Horizontal Item', $this->lembagaId);
        $lvLain = $this->buatWorkspaceVerifikasiLain($this->lembagaId, 'PR Workspace Horizontal Item');

        $item = VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lvLain->id,
            'kode_elemen' => 'H01',
            'nama_elemen' => 'Elemen Horizontal',
            'nilai_default' => 'MK',
            'nilai_final' => null,
        ]);

        $this->actingAs($akun, 'sanctum')
            ->putJson('/api/verifikasi/items/'.$item->id.'/nilai', ['nilai_final' => 'BK'])
            ->assertForbidden();

        $this->actingAs($akun, 'sanctum')
            ->putJson('/api/verifikasi/items/'.$item->id.'/nilai-sama')
            ->assertForbidden();

        $this->assertNull($item->fresh()->nilai_final);
    }

    /**
     * Preview-final harus mencerminkan penolakan server: kalau siklus sudah
     * selesai, finalisasi pasti ditolak (422) sehingga UI harus menonaktifkan
     * tombol dan menjelaskan alasannya.
     */
    public function test_preview_final_menolak_siklus_yang_sudah_selesai(): void
    {
        $akun = $this->buatAkunVerifikator('PR Verifikator Preview', $this->lembagaId);
        $lv = $this->buatWorkspaceVerifikasi($akun, $this->lembagaId, 'PR Workspace Preview');

        VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'P01',
            'nama_elemen' => 'Elemen Preview',
            'nilai_default' => 'MK',
            'nilai_final' => 'MK',
            'nilai_sesuai' => true,
        ]);

        $siklus = $lv->verifikasiPenugasan->siklus()->withoutGlobalScope('lembaga')->firstOrFail();
        $siklus->forceFill(['status' => 'selesai'])->save();

        $respons = $this->actingAs($akun, 'sanctum')
            ->getJson('/api/verifikasi/'.$lv->id.'/preview-final')
            ->assertOk();

        $respons->assertJsonPath('can_final', false);
        $this->assertStringContainsString(
            'Siklus sudah selesai',
            (string) $respons->json('alasan_tidak_bisa_final')
        );
    }

    public function test_preview_final_mengizinkan_finalisasi_siklus_aktif_yang_item_terisi(): void
    {
        $akun = $this->buatAkunVerifikator('PR Verifikator Preview_OK', $this->lembagaId);
        $lv = $this->buatWorkspaceVerifikasi($akun, $this->lembagaId, 'PR Workspace Preview OK');

        VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'P02',
            'nama_elemen' => 'Elemen Preview OK',
            'nilai_default' => 'MK',
            'nilai_final' => 'MK',
            'nilai_sesuai' => true,
        ]);

        $respons = $this->actingAs($akun, 'sanctum')
            ->getJson('/api/verifikasi/'.$lv->id.'/preview-final')
            ->assertOk();

        $respons->assertJsonPath('can_final', true);
        $this->assertNull($respons->json('alasan_tidak_bisa_final'));
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Akun Verifikator (tenaga ahli) pada satu lembaga, dengan privilege
     * Verifikasi Lihat/Ubah/Final.
     */
    private function buatAkunVerifikator(string $nama, string $lembagaId): AkunPengguna
    {
        $role = $this->buatPeran('PR Uji Verifikator', [
            ['Verifikasi', 'Lihat'],
            ['Verifikasi', 'Ubah'],
            ['Verifikasi', 'Final'],
        ]);

        $tenagaAhli = TenagaAhli::create([
            'id' => (string) Str::uuid(),
            'nomor_induk_surveior' => 'NIS-'.Str::upper(Str::random(6)),
            'nama' => $nama,
            'peran' => 'verifikator',
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
            'lembaga_id' => $lembagaId,
        ]);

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
            'tenaga_ahli_id' => $tenagaAhli->id,
            'created_at' => now(),
        ]);

        $akun = AkunPengguna::withoutGlobalScope('lembaga')->findOrFail($id);
        $akun->lembagas()->syncWithoutDetaching([$lembagaId]);

        return $akun;
    }

    /**
     * Workspace verifikasi milik tenaga ahli pada akun Verifikator.
     */
    private function buatWorkspaceVerifikasi(AkunPengguna $akun, string $lembagaId, string $nama): LaporanVerifikasi
    {
        $faskes = $this->makeFaskes('Faskes '.$nama);
        $siklus = $this->makeSiklus($faskes, $lembagaId);

        $survei = Penugasan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tenaga_ahli_id' => $akun->tenaga_ahli_id,
            'jenis' => 'survei',
            'status' => 'selesai',
        ]);

        $laporan = Laporan::create([
            'id' => (string) Str::uuid(),
            'penugasan_id' => $survei->id,
            'tipe' => 'survei',
            'submitted_at' => now(),
        ]);

        $verifikasi = Penugasan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tenaga_ahli_id' => $akun->tenaga_ahli_id,
            'jenis' => 'verifikasi',
            'status' => 'menunggu',
        ]);

        return LaporanVerifikasi::create([
            'id' => (string) Str::uuid(),
            'laporan_id' => $laporan->id,
            'verifikasi_penugasan_id' => $verifikasi->id,
            'status_final' => 'draft',
        ]);
    }

    /**
     * Workspace verifikasi milik tenaga ahli pada lemma lain.
     */
    private function buatWorkspaceVerifikasiLain(string $lembagaId, string $nama): LaporanVerifikasi
    {
        $faskes = $this->makeFaskes('Faskes '.$nama);
        $siklus = $this->makeSiklus($faskes, $lembagaId);

        $tenagaAhli = TenagaAhli::create([
            'id' => (string) Str::uuid(),
            'nomor_induk_surveior' => 'NIS-'.Str::upper(Str::random(6)),
            'nama' => $nama,
            'peran' => 'verifikator',
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
            'lembaga_id' => $lembagaId,
        ]);

        $survei = Penugasan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tenaga_ahli_id' => $tenagaAhli->id,
            'jenis' => 'survei',
            'status' => 'selesai',
        ]);

        $laporan = Laporan::create([
            'id' => (string) Str::uuid(),
            'penugasan_id' => $survei->id,
            'tipe' => 'survei',
            'submitted_at' => now(),
        ]);

        $verifikasi = Penugasan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tenaga_ahli_id' => $tenagaAhli->id,
            'jenis' => 'verifikasi',
            'status' => 'menunggu',
        ]);

        return LaporanVerifikasi::create([
            'id' => (string) Str::uuid(),
            'laporan_id' => $laporan->id,
            'verifikasi_penugasan_id' => $verifikasi->id,
            'status_final' => 'draft',
        ]);
    }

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
     * Akun tanpa faskes, tanpa tenaga ahli, dan tanpa lemma.
     */
    private function buatAkunTanpaLembaga(string $nama, Role $role): AkunPengguna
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
            'lembaga_id' => null,
            'created_at' => now(),
        ]);

        return AkunPengguna::withoutGlobalScope('lembaga')->findOrFail($id);
    }

    private function buatAuditTrailLembagaA(): AuditTrail
    {
        return AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $this->adminA->id,
            'aksi' => 'uji.audit.tenant.a',
            'target_type' => 'Lembaga',
            'target_id' => $this->lembagaId,
            'data_sebelum' => null,
            'data_sesudah' => null,
            'lembaga_id' => $this->lembagaId,
        ]);
    }

    private function buatAuditTrailTenantB(): AuditTrail
    {
        return AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $this->adminA->id,
            'aksi' => 'uji.audit.tenant.b',
            'target_type' => 'Lembaga',
            'target_id' => $this->lembagaLainId,
            'data_sebelum' => null,
            'data_sesudah' => ['nama' => 'PR Aksi Tenant B'],
            'lembaga_id' => $this->lembagaLainId,
        ]);
    }

    private function buatJurnalTenantB(): object
    {
        session(['lembaga_id' => $this->lembagaLainId]);

        $faskes = $this->makeFaskes('Faskes PR B');
        $siklus = $this->makeSiklus($faskes, $this->lembagaLainId);
        $coa = $this->makeCoa('1-1000', 'Kas PR B', 'Aset');

        $jurnal = JurnalUmum::create([
            'id' => (string) Str::uuid(),
            'nomor' => 'PR/UJI/B/2026/01/0001',
            'tanggal' => '2026-01-15',
            'keterangan' => 'Jurnal tenant B',
            'total_debit' => 1000,
            'total_kredit' => 1000,
            'lembaga_id' => $this->lembagaLainId,
            'created_at' => now(),
        ]);

        JurnalUmumDetail::create([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnal->id,
            'coa_id' => $coa->id,
            'debit' => 1000,
            'kredit' => 0,
            'keterangan' => 'Debit tenant B',
        ]);

        session(['lembaga_id' => $this->lembagaId]);

        return $jurnal;
    }

    private function buatHonorEntryTenantB(): LedgerEntry
    {
        session(['lembaga_id' => $this->lembagaLainId]);

        $faskes = $this->makeFaskes('Faskes PR Honor B');
        $siklus = $this->makeSiklus($faskes, $this->lembagaLainId);
        $entry = $this->makeHonorEntry($siklus);

        session(['lembaga_id' => $this->lembagaId]);

        return $entry;
    }
}
