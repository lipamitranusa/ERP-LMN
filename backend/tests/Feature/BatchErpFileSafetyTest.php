<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\DokumenPermohonan;
use App\Models\MenuAction;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch ERP — ERP-06: keamanan berkas (upload & unduh).
 *
 * Fokus: sanitasi nama berkas, batas ukuran, daftar mime yang diizinkan,
 * dan perilaku saat berkas hilang di storage.
 *
 * @group batch-erp
 */
class BatchErpFileSafetyTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private string $lembagaId;

    private AkunPengguna $aktor;

    private string $siklusId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('r2');

        $this->lembagaId = (string) $this->makeLembaga('Lembaga ERP Berkas')->id;
        session(['lembaga_id' => $this->lembagaId]);

        $role = $this->buatPeran('ERP Uji Berkas', [
            ['Pendaftaran & Validasi Dokumen', 'Lihat'],
            ['Pendaftaran & Validasi Dokumen', 'Tambah'],
        ]);

        $this->aktor = $this->buatAkun('ERP Aktor Berkas', $role, $this->lembagaId);

        $this->siklusId = (string) $this->makeSiklus($this->makeFaskes('Faskes ERP Berkas'), $this->lembagaId)->id;
    }

    public function test_nama_berbahaya_disanitasi_dan_tidak_membuat_path_traversal(): void
    {
        $respons = $this->actingAs($this->aktor, 'sanctum')
            ->post("/api/pendaftaran/siklus/{$this->siklusId}/dokumen", [
                'jenis_dokumen' => 'surat_permohonan',
                'file' => UploadedFile::fake()->create('../../../../etc/passwd.pdf', 10, 'application/pdf'),
            ]);

        $respons->assertCreated();

        $dokumen = DokumenPermohonan::withoutGlobalScopes()
            ->orderByDesc('versi')
            ->firstOrFail();

        $path = (string) $dokumen->path_file;

        // Path harus berada di dalam modul/tahun/bulan dan tidak boleh
        // memuat segmen `..` maupun slash tambahan.
        $this->assertStringStartsWith('dokumen/', $path);
        $this->assertStringNotContainsString('..', $path);
        $this->assertSame(4, count(explode('/', $path)));

        // Nama asli tetap disimpan untuk ditampilkan, tapi nama berkas di
        // storage harus aman: seluruh karakter di luar [a-zA-Z0-9._-]
        // diganti, sehingga `../../` tidak pernah jadi segmen path.
        $this->assertMatchesRegularExpression('#^[a-zA-Z0-9._-]+$#', basename($path));
    }

    public function test_ukuran_berkas_melebihi_batas_ditolak(): void
    {
        $respons = $this->actingAs($this->aktor, 'sanctum')
            ->post("/api/pendaftaran/siklus/{$this->siklusId}/dokumen", [
                'jenis_dokumen' => 'surat_permohonan',
                'file' => UploadedFile::fake()->create('besar.pdf', 11 * 1024, 'application/pdf'),
            ]);

        $respons->assertStatus(422);
        $respons->assertJsonValidationErrors('file');

        $this->assertSame(0, DokumenPermohonan::withoutGlobalScopes()->count());
    }

    public function test_jenis_berkas_di_luar_daftar_ditolak(): void
    {
        $respons = $this->actingAs($this->aktor, 'sanctum')
            ->post("/api/pendaftaran/siklus/{$this->siklusId}/dokumen", [
                'jenis_dokumen' => 'surat_permohonan',
                'file' => UploadedFile::fake()->create('skrip.php', 10, 'application/x-php'),
            ]);

        $respons->assertStatus(422);
        $respons->assertJsonValidationErrors('file');

        $this->assertSame(0, DokumenPermohonan::withoutGlobalScopes()->count());
    }

    public function test_jenis_dokumen_tidak_dikenal_ditolak(): void
    {
        $respons = $this->actingAs($this->aktor, 'sanctum')
            ->post("/api/pendaftaran/siklus/{$this->siklusId}/dokumen", [
                'jenis_dokumen' => 'jenis_ngawur',
                'file' => UploadedFile::fake()->create('surat.pdf', 10, 'application/pdf'),
            ]);

        $respons->assertStatus(422);
        $respons->assertJsonValidationErrors('jenis_dokumen');
    }

    public function test_unduh_berkas_yang_hilang_di_storage_menghasilkan_404(): void
    {
        $dokumen = $this->buatDokumenTanpaBerkas();

        $this->actingAs($this->aktor, 'sanctum')
            ->getJson("/api/pendaftaran/dokumen/{$dokumen->id}/download")
            ->assertNotFound();

        $this->actingAs($this->aktor, 'sanctum')
            ->getJson("/api/pendaftaran/dokumen/{$dokumen->id}/serve")
            ->assertNotFound();
    }

    public function test_nama_berkas_asli_dengan_kutip_tidak_merusak_header_content_disposition(): void
    {
        $namaAsli = 'laporan "penting".pdf';

        $dokumen = $this->buatDokumenDenganBerkas($namaAsli);

        $respons = $this->actingAs($this->aktor, 'sanctum')
            ->get("/api/pendaftaran/dokumen/{$dokumen->id}/download");

        $respons->assertOk();

        $disposition = (string) $respons->headers->get('Content-Disposition');

        // Header harus tetap berupa satu parameter filename yang utuh.
        $this->assertSame(1, substr_count($disposition, 'filename='));
        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString("\n", $disposition);
    }

    public function test_unggah_dokumen_pada_siklus_tenant_lain_ditolak(): void
    {
        $lembagaLain = (string) $this->makeLembaga('Lembaga ERP Berkas B')->id;

        session(['lembaga_id' => $lembagaLain]);
        $siklusLain = (string) $this->makeSiklus($this->makeFaskes('Faskes Tenant Lain'), $lembagaLain)->id;
        session(['lembaga_id' => $this->lembagaId]);

        $respons = $this->actingAs($this->aktor, 'sanctum')
            ->post("/api/pendaftaran/siklus/{$siklusLain}/dokumen", [
                'jenis_dokumen' => 'surat_permohonan',
                'file' => UploadedFile::fake()->create('surat.pdf', 10, 'application/pdf'),
            ]);

        $respons->assertNotFound();

        $this->assertSame(0, DokumenPermohonan::withoutGlobalScopes()->count());
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    private function buatDokumenTanpaBerkas(): DokumenPermohonan
    {
        return DokumenPermohonan::withoutGlobalScopes()->create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $this->siklusId,
            'jenis_dokumen' => 'surat_permohonan',
            'versi' => 1,
            'nama_file_asli' => 'hilang.pdf',
            'path_file' => 'dokumen/2026/12/hilang.pdf',
            'ukuran_file' => 100,
            'mime_type' => 'application/pdf',
            'diunggah_oleh' => $this->aktor->id,
        ]);
    }

    private function buatDokumenDenganBerkas(string $namaAsli): DokumenPermohonan
    {
        $path = 'dokumen/2026/12/uji.pdf';
        Storage::disk('r2')->put($path, 'isi berkas uji');

        return DokumenPermohonan::withoutGlobalScopes()->create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $this->siklusId,
            'jenis_dokumen' => 'surat_permohonan',
            'versi' => 1,
            'nama_file_asli' => $namaAsli,
            'path_file' => $path,
            'ukuran_file' => 100,
            'mime_type' => 'application/pdf',
            'diunggah_oleh' => $this->aktor->id,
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
}
