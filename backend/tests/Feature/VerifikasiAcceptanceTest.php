<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\Laporan;
use App\Models\LaporanVerifikasi;
use App\Models\Lembaga;
use App\Models\NotifikasiTagihan;
use App\Models\Penugasan;
use App\Models\Role;
use App\Models\SiklusAkreditasi;
use App\Models\TenagaAhli;
use App\Models\VerifikasiItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Fixtures\WorkflowFixtures;
use Tests\TestCase;

class VerifikasiAcceptanceTest extends TestCase
{
    use RefreshDatabase, WorkflowFixtures;

    private ?string $testVerifikatorId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorkflowFixtures();

        // FR-3.7: keluarkan seluruh tenaga ahli hasil seeder dari antrean
        // supaya kandidat milik test adalah satu-satunya yang tersisa.
        // Daftar nominal seeding lama (NS-0001, SRV-0002, ...) cepat usang.
        $this->excludeSeededTenagaAhliFromQueue();
    }

    private function actingAsAdmin(): static
    {
        return $this->actingAs(AkunPengguna::where('email', 'admin@erp.local')->firstOrFail(), 'sanctum');
    }

    private function actingAsVerifikator(): static
    {
        $user = AkunPengguna::where('tenaga_ahli_id', $this->testVerifikatorId)->firstOrFail();

        return $this->actingAs($user, 'sanctum');
    }

    private function createSiklusWithSurveyReport(): array
    {
        $lembaga = $this->workflowLembaga();
        $faskesUser = AkunPengguna::where('email', 'klinik-sejahtera@faskes.local')->first();
        $faskes = $faskesUser->faskes;

        $siklus = SiklusAkreditasi::create([
            'id' => (string) Str::uuid(),
            'faskes_id' => $faskes->id,
            'lembaga_id' => $lembaga->id,
            'tanggal_pengajuan' => now()->toDateString(),
            'status' => 'menunggu_dokumen',
            'status_kelengkapan' => 'lengkap',
            'created_at' => now(),
        ]);

        // Surveyor assignment
        $surveior = TenagaAhli::create([
            'id' => (string) Str::uuid(),
            'nomor_induk_surveior' => 'NIS-AC4-1',
            'nama' => 'Surveior Test',
            'peran' => 'surveior',
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
        ]);

        $surveyAssignment = Penugasan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tenaga_ahli_id' => $surveior->id,
            'jenis' => 'survei',
            'status' => 'selesai',
        ]);

        // Survey report submitted
        $laporan = Laporan::create([
            'id' => (string) Str::uuid(),
            'penugasan_id' => $surveyAssignment->id,
            'tipe' => 'survei',
            'submitted_at' => now(),
        ]);

        // Verifikator assignment
        $verifikator = TenagaAhli::create([
            'id' => (string) Str::uuid(),
            'nomor_induk_surveior' => 'NIS-AC4-2',
            'nama' => 'Verifikator Test',
            'peran' => 'verifikator',
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
        ]);

        $verifikasiAssignment = Penugasan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tenaga_ahli_id' => $verifikator->id,
            'jenis' => 'verifikasi',
            'status' => 'menunggu',
        ]);

        // Link verifikator account (create manually since verifikator@demo.local is not in AkunPenggunaSeeder)
        $verifRole = Role::where('nama_role', 'Verifikator')->first();
        $verifUser = AkunPengguna::create([
            'id' => (string) Str::uuid(),
            'email' => 'verif-test-'.$verifikator->id.'@test.local',
            'password_hash' => Hash::make('password'),
            'role_id' => $verifRole?->id,
            'nama' => 'Verifikator Test',
            'tenaga_ahli_id' => $verifikator->id,
            'faskes_id' => null,
            'status_akun' => 'Aktif',
        ]);
        $this->testVerifikatorId = $verifikator->id;

        // LaporanVerifikasi
        $lv = LaporanVerifikasi::create([
            'id' => (string) Str::uuid(),
            'laporan_id' => $laporan->id,
            'verifikasi_penugasan_id' => $verifikasiAssignment->id,
            'status_final' => 'draft',
        ]);

        return [
            'siklus' => $siklus,
            'laporan' => $laporan,
            'lv' => $lv,
            'verifikator' => $verifikator,
            'verifikasi_assignment' => $verifikasiAssignment,
        ];
    }

    // ─── AC-3: No comment on score change → blocked ───────────────────────

    public function test_ac3_score_change_without_comment_is_rejected(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];
        $verifikator = $data['verifikator'];

        $item = VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-1.1',
            'nama_elemen' => 'Pelayanan yang人为本',
            'nilai_default' => 'MK',
            'nilai_final' => null,
            'catatan' => null,
        ]);

        // Attempt: change score without comment
        $this->actingAsVerifikator();
        $resp = $this->actingAsVerifikator()->putJson("/api/verifikasi/items/{$item->id}/nilai", [
            'nilai_final' => 'Tidak MK',
            'nilai_sesuai' => false,
            // catatan missing
        ]);

        $resp->assertStatus(422)
            ->assertJsonPath('message', 'Kolom komentar WAJIB diisi jika nilai diubah.');

        // Verify item unchanged
        $item->refresh();
        $this->assertNull($item->nilai_final);
        $this->assertNull($item->catatan);
    }

    public function test_ac3_score_change_with_comment_succeeds(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];

        $item = VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-1.1',
            'nama_elemen' => 'Pelayanan yang人为本',
            'nilai_default' => 'MK',
            'nilai_final' => null,
        ]);

        $resp = $this->actingAsVerifikator()->putJson("/api/verifikasi/items/{$item->id}/nilai", [
            'nilai_final' => 'Tidak MK',
            'nilai_sesuai' => false,
            'catatan' => 'Berdasarkan observasi, ditemukan ketidaksesuaian dengan standar.',
        ]);

        $resp->assertOk();

        $item->refresh();
        $this->assertEquals('Tidak MK', $item->nilai_final);
        $this->assertEquals('Berdasarkan observasi, ditemukan ketidaksesuaian dengan standar.', $item->catatan);
    }

    public function test_ac3_same_value_no_comment_required(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];

        $item = VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-2.1',
            'nama_elemen' => 'Mutu dan Keselamatan',
            'nilai_default' => 'MK',
            'nilai_final' => null,
        ]);

        // "Nilai sama" — no comment needed
        $resp = $this->actingAsVerifikator()->putJson("/api/verifikasi/items/{$item->id}/nilai-sama", []);

        $resp->assertOk();

        $item->refresh();
        $this->assertEquals('MK', $item->nilai_final);
        $this->assertTrue($item->nilai_sesuai);
        $this->assertNull($item->catatan);
    }

    public function test_ac3_cannot_finalize_with_unfilled_items(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];

        // Only one item filled, one still null
        VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-1.1',
            'nama_elemen' => 'Pelayanan',
            'nilai_default' => 'MK',
            'nilai_final' => 'MK',
            'nilai_sesuai' => true,
        ]);
        VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-2.1',
            'nama_elemen' => 'Mutu',
            'nilai_default' => 'MK',
            'nilai_final' => null, // unfilled
        ]);

        $resp = $this->actingAsVerifikator()->postJson("/api/verifikasi/{$lv->id}/final", []);

        $resp->assertStatus(422)
            ->assertJsonPath('message', 'Semua item harus terisi sebelum final.');
    }

    public function test_ac3_final_blocked_for_unauthenticated(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];

        $this->postJson("/api/verifikasi/{$lv->id}/final", [])->assertStatus(401);
    }

    public function test_ac3_final_blocked_without_privilege(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];

        $faskesUser = AkunPengguna::where('email', 'klinik-sejahtera@faskes.local')->firstOrFail();
        $this->actingAs($faskesUser, 'sanctum')
            ->postJson("/api/verifikasi/{$lv->id}/final", [])
            ->assertStatus(403);
    }

    // ─── AC-4: Final locks document + triggers billing notification ──────────

    public function test_ac4_final_locks_verifikasi_permanently(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];

        // Fill all items
        foreach (['EP-1.1', 'EP-2.1', 'EP-3.1'] as $kode) {
            VerifikasiItem::create([
                'id' => (string) Str::uuid(),
                'laporan_verifikasi_id' => $lv->id,
                'kode_elemen' => $kode,
                'nama_elemen' => "Elemen {$kode}",
                'nilai_default' => 'MK',
                'nilai_final' => 'MK',
                'nilai_sesuai' => true,
            ]);
        }

        $resp = $this->actingAsVerifikator()->postJson("/api/verifikasi/{$lv->id}/final", []);

        $resp->assertOk()
            ->assertJsonPath('data.status_final', 'final');

        // Verify locked
        $lv->refresh();
        $this->assertEquals('final', $lv->status_final);
        $this->assertNotNull($lv->finalized_at);

        // Attempt to change after final → must be blocked
        $item = $lv->items->first();
        $this->actingAsVerifikator()->putJson("/api/verifikasi/items/{$item->id}/nilai", [
            'nilai_final' => 'Tidak MK',
            'nilai_sesuai' => false,
            'catatan' => 'Attempted change after final',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Verifikasi sudah final, tidak dapat diubah.');
    }

    public function test_ac4_notifikasi_tagihan_keuangan_dibuat_setelah_rekomendasi_disetujui(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];
        $verifikasiAssignment = $data['verifikasi_assignment'];

        foreach (['EP-1.1', 'EP-2.1'] as $kode) {
            VerifikasiItem::create([
                'id' => (string) Str::uuid(),
                'laporan_verifikasi_id' => $lv->id,
                'kode_elemen' => $kode,
                'nama_elemen' => "Elemen {$kode}",
                'nilai_default' => 'MK',
                'nilai_final' => 'MK',
                'nilai_sesuai' => true,
            ]);
        }

        $this->actingAsVerifikator()->postJson("/api/verifikasi/{$lv->id}/final", [])->assertOk();

        // Kontrak aplikasi: AP honor dan notifikasi tagihan ditunda sampai
        // rekomendator menyetujui (LedgerService::triggerHonorSetelahRekomendasi).
        $this->assertNull(
            NotifikasiTagihan::where('penugasan_id', $verifikasiAssignment->id)->first(),
            'NotifikasiTagihan tidak boleh dibuat sebelum rekomendasi disetujui.',
        );

        $reksa = $this->makeDefaultReksa();
        $this->actingAs($reksa, 'sanctum')
            ->postJson("/api/rekomendasi/{$lv->id}/setujui", [])
            ->assertOk();

        $notifikasi = NotifikasiTagihan::where('penugasan_id', $verifikasiAssignment->id)->first();

        $this->assertNotNull($notifikasi, 'NotifikasiTagihan harus dibuat setelah rekomendasi disetujui');
        $this->assertEquals('honor_verifikator', $notifikasi->jenis);
        $this->assertEquals('menunggu', $notifikasi->status);
        $this->assertEquals($data['siklus']->id, $notifikasi->siklus_id);
        $this->assertArrayHasKey('rekomendator_nama', $notifikasi->detail);
        $this->assertArrayHasKey('disetujui_pada', $notifikasi->detail);
        $this->assertArrayHasKey('jumlah_ta', $notifikasi->detail);
    }

    public function test_ac4_final_updates_penugasan_to_selesai(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];
        $verifikasiAssignment = $data['verifikasi_assignment'];

        VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-1.1',
            'nama_elemen' => 'Pelayanan',
            'nilai_default' => 'MK',
            'nilai_final' => 'MK',
            'nilai_sesuai' => true,
        ]);

        $this->actingAsVerifikator()->postJson("/api/verifikasi/{$lv->id}/final", []);

        $verifikasiAssignment->refresh();
        $this->assertEquals('selesai', $verifikasiAssignment->status);
    }

    public function test_ac4_preview_final_shows_unfilled_and_changed_items(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];

        VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-1.1',
            'nama_elemen' => 'Pelayanan',
            'nilai_default' => 'MK',
            'nilai_final' => 'MK',
            'nilai_sesuai' => true,
        ]);
        $changed = VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-2.1',
            'nama_elemen' => 'Mutu',
            'nilai_default' => 'MK',
            'nilai_final' => 'Tidak MK',
            'nilai_sesuai' => false,
            'catatan' => 'Ketidaksesuaian ditemukan.',
        ]);
        VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-3.1',
            'nama_elemen' => 'Keselamatan',
            'nilai_default' => 'MK',
            'nilai_final' => null, // unfilled
        ]);

        $resp = $this->actingAsVerifikator()->getJson("/api/verifikasi/{$lv->id}/preview-final");

        $resp->assertOk()
            ->assertJsonPath('can_final', false)
            ->assertJsonPath('unfilled_count', 1)
            ->assertJsonPath('changed_count', 1)
            ->assertJsonPath('total_items', 3);

        $changedItems = $resp->json('changed_items');
        $this->assertCount(1, $changedItems);
        $this->assertEquals('EP-2.1', $changedItems[0]['kode_elemen']);
        $this->assertEquals('Tidak MK', $changedItems[0]['nilai_final']);
        $this->assertEquals('Ketidaksesuaian ditemukan.', $changedItems[0]['catatan']);
    }

    public function test_ac4_cannot_finalize_same_verifikasi_twice(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];

        VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-1.1',
            'nama_elemen' => 'Pelayanan',
            'nilai_default' => 'MK',
            'nilai_final' => 'MK',
        ]);

        // First finalize
        $this->actingAsVerifikator()->postJson("/api/verifikasi/{$lv->id}/final", [])
            ->assertOk();

        // Second finalize attempt
        $this->actingAsVerifikator()->postJson("/api/verifikasi/{$lv->id}/final", [])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Verifikasi sudah final.');
    }

    public function test_ac4_notifikasi_tagihan_detail_contains_required_fields(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];

        VerifikasiItem::create([
            'id' => (string) Str::uuid(),
            'laporan_verifikasi_id' => $lv->id,
            'kode_elemen' => 'EP-1.1',
            'nama_elemen' => 'Pelayanan',
            'nilai_default' => 'MK',
            'nilai_final' => 'MK',
        ]);

        $this->actingAsVerifikator()->postJson("/api/verifikasi/{$lv->id}/final", [])->assertOk();

        $reksa = $this->makeDefaultReksa();
        $this->actingAs($reksa, 'sanctum')
            ->postJson("/api/rekomendasi/{$lv->id}/setujui", [])
            ->assertOk();

        $notifikasi = NotifikasiTagihan::where('penugasan_id', $data['verifikasi_assignment']->id)->first();

        $this->assertNotNull($notifikasi);
        $detail = $notifikasi->detail;
        $this->assertArrayHasKey('rekomendator_id', $detail);
        $this->assertArrayHasKey('rekomendator_nama', $detail);
        $this->assertArrayHasKey('siklus_id', $detail);
        $this->assertArrayHasKey('jumlah_ta', $detail);
        $this->assertArrayHasKey('disetujui_pada', $detail);
        $this->assertEquals($reksa->tenaga_ahli_id, $detail['rekomendator_id']);
        $this->assertEquals($data['siklus']->id, $detail['siklus_id']);
    }

    public function test_s1_invalid_verification_assignment_has_no_side_effects(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];
        $assignment = $data['verifikasi_assignment'];
        $original = $data['siklus']->status;
        $counts = [];
        foreach (['notifikasi_tagihan', 'ledger_entries', 'jurnal_umum'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $this->actingAsVerifikator();
        $assignment->update(['status' => Penugasan::STATUS_DIBATALKAN]);
        $this->postJson("/api/verifikasi/{$lv->id}/final")->assertUnprocessable();
        $assignment->update(['status' => Penugasan::STATUS_MENUNGGU]);
        $other = TenagaAhli::where('id', '!=', $assignment->tenaga_ahli_id)->firstOrFail();
        $assignment->update(['tenaga_ahli_id' => $other->id]);
        $this->postJson("/api/verifikasi/{$lv->id}/final")->assertForbidden();
        $foreignTenant = Lembaga::where('id', '!=', session('lembaga_id'))->firstOrFail();
        $other->forceFill(['lembaga_id' => $foreignTenant->id])->save();
        $this->postJson("/api/verifikasi/{$lv->id}/final")->assertNotFound();
        Penugasan::addGlobalScope('s1_invisible_assignment', fn ($q) => $q->where('penugasan.id', '!=', $assignment->id));
        $this->postJson("/api/verifikasi/{$lv->id}/final")->assertNotFound();
        $this->assertTrue($lv->fresh()->isDraft());
        $this->assertSame($original, $data['siklus']->fresh()->status);
        $this->assertNull($lv->fresh()->finalized_at);
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_s1_late_cycle_failure_rolls_back_report_and_assignment(): void
    {
        $data = $this->createSiklusWithSurveyReport();
        $lv = $data['lv'];
        $error = new \RuntimeException('QA cycle write interrupted');
        SiklusAkreditasi::updating(static fn () => throw $error);
        $this->withoutExceptionHandling();
        try {
            $this->actingAsVerifikator()->postJson("/api/verifikasi/{$lv->id}/final");
            $this->fail('Cycle failure should propagate.');
        } catch (\RuntimeException $caught) {
            $this->assertSame($error, $caught);
        }
        $this->assertTrue($lv->fresh()->isDraft());
        $this->assertNull($lv->fresh()->finalized_at);
        $this->assertSame(Penugasan::STATUS_MENUNGGU, $data['verifikasi_assignment']->fresh()->status);
        $this->assertDatabaseMissing('audit_trail', ['target_id' => $lv->id, 'aksi' => 'verifikasi.final']);
    }
}
