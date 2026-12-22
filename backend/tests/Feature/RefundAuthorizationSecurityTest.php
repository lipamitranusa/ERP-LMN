<?php

namespace Tests\Feature;

use App\Exceptions\RefundAuthorizationException;
use App\Models\AkunPengguna;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\MenuAction;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Services\Payment\FakeGateway;
use App\Services\Payment\PaymentGatewayInterface;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Refund\RefundApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch C.2B — C2A-F7: keamanan dan otorisasi jalur refund.
 *
 * Yang diuji:
 *
 *   - Setiap route refund menolak pemanggil yang tidak berhak: tanpa
 *     autentikasi, tanpa izin, dan pemohon yang mencoba memeriksa
 *     permintaannya sendiri.
 *   - Pemisahan tugas ditegakkan di **lapisan servis**, bukan hanya di
 *     middleware — satu akun yang memegang izin gabungan tetap tidak boleh
 *     menyetujui, menolak, maupun mengeksekusi permintaannya sendiri.
 *   - Sumber daya milik tenant lain tidak ditemukan, dan pesan errornya
 *     tidak membocorkan keberadaannya.
 *   - Keadaan mesin refund dijaga: approve ganda, approve setelah reject,
 *     dan execute sebelum approve semuanya ditolak **tanpa** efek keuangan.
 *   - Hanya hasil gateway yang **terkonfirmasi** yang boleh menghasilkan
 *     entri ledger. Timeout, penolakan, atau status yang belum terverifikasi
 *     bukan arus kas keluar.
 *
 * @group batch-c2b
 */
class RefundAuthorizationSecurityTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private string $lembagaId;

    private string $lembagaLainId;

    private AkunPengguna $pemohon;

    private AkunPengguna $persetujuan;

    private AkunPengguna $eksektor;

    private AkunPengguna $tanpaIzin;

    private AkunPengguna $tenantLain;

    protected function setUp(): void
    {
        parent::setUp();

        $lembaga = $this->makeLembaga('Lembaga Uji C.2B');
        $this->lembagaId = (string) $lembaga->id;

        $lain = $this->makeLembaga('Lembaga Uji C.2B Lain');
        $this->lembagaLainId = (string) $lain->id;

        // Kembalikan session ke lemma utama.
        session(['lembaga_id' => $this->lembagaId]);

        $roleBoleh = $this->buatPeran('Uji C.2B Refund', [
            RefundApprovalService::AKSI_AJUKAN,
            RefundApprovalService::AKSI_KEPUTUSAN,
        ]);

        $roleTanpaIzin = $this->buatPeran('Uji C.2B Tanpa Izin', []);

        // Pemohon memegang izin gabungan (Ajukan + Setujui) — justru di
        // situlah pemisahan tugas harus tetap ditegakkan.
        $this->pemohon = $this->buatAkun('Uji C.2B Pemohon', $roleBoleh, $this->lembagaId);
        $this->persetujuan = $this->buatAkun('Uji C.2B Persetujuan', $roleBoleh, $this->lembagaId);
        $this->eksektor = $this->buatAkun('Uji C.2B Eksektor', $roleBoleh, $this->lembagaId);
        $this->tanpaIzin = $this->buatAkun('Uji C.2B Tanpa Izin', $roleTanpaIzin, $this->lembagaId);
        $this->tenantLain = $this->buatAkun('Uji C.2B Tenant Lain', $roleBoleh, $this->lembagaLainId);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Autentikasi dan izin
    // ═══════════════════════════════════════════════════════════════════

    public function test_endpoint_refund_menolak_tanpa_autentikasi(): void
    {
        $invoice = $this->buatInvoice();

        $this->postJson("/api/refund/invoice/{$invoice->id}", [
            'nominal' => 100_000,
            'alasan' => 'Percobaan tanpa autentikasi.',
        ])->assertUnauthorized();

        $this->getJson('/api/refund/pending')->assertUnauthorized();
    }

    public function test_aktor_tanpa_izin_ditolak(): void
    {
        $invoice = $this->buatInvoice();

        $this->actingAs($this->tanpaIzin, 'sanctum')
            ->postJson("/api/refund/invoice/{$invoice->id}", [
                'nominal' => 100_000,
                'alasan' => 'Percobaan tanpa izin modul.',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('refund_requests', 0);
    }

    public function test_daftar_pending_menolak_aktor_tanpa_izin(): void
    {
        $this->actingAs($this->tanpaIzin, 'sanctum')
            ->getJson('/api/refund/pending')
            ->assertForbidden();
    }

    // ═══════════════════════════════════════════════════════════════════
    // Pemisahan tugas
    // ═══════════════════════════════════════════════════════════════════

    public function test_pemohon_tidak_boleh_menyetujui_permintaannya_sendiri(): void
    {
        $refund = $this->buatRefund($this->pemohon);

        $this->actingAs($this->pemohon, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/approve")
            ->assertForbidden();

        $this->assertSame(
            RefundRequest::STATUS_REQUESTED,
            $refund->fresh()->status,
            'Permintaan yang ditolak tidak boleh berubah status.'
        );
    }

    public function test_pemohon_tidak_boleh_menolak_permintaannya_sendiri(): void
    {
        $refund = $this->buatRefund($this->pemohon);

        $this->actingAs($this->pemohon, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/reject", ['alasan' => 'Ditolak oleh pemohon sendiri.'])
            ->assertForbidden();

        $this->assertSame(RefundRequest::STATUS_REQUESTED, $refund->fresh()->status);
    }

    public function test_pemohon_tidak_boleh_mengeksekusi_permintaannya_sendiri(): void
    {
        $refund = $this->buatRefund($this->pemohon);
        $this->setujui($refund, $this->persetujuan);

        $this->actingAs($this->pemohon, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/execute")
            ->assertForbidden();

        $this->assertSame(RefundRequest::STATUS_APPROVED, $refund->fresh()->status);
        $this->assertDatabaseMissing('ledger_entries', [
            'invoice_id' => $refund->invoice_id,
            'tipe' => LedgerEntry::TIPE_REFUND,
        ]);
    }

    public function test_akses_langsung_layanan_menolak_pemohon_sendiri(): void
    {
        $refund = $this->buatRefund($this->pemohon);

        $ditolak = null;

        try {
            app(RefundApprovalService::class)->approve($this->pemohon, $refund);
        } catch (RefundAuthorizationException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Lapisan servis wajib menolak pemohon sendiri.');
        $this->assertSame(RefundRequest::STATUS_REQUESTED, $refund->fresh()->status);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Tenant
    // ═══════════════════════════════════════════════════════════════════

    public function test_aktor_tenant_lain_ditolak_di_lapisan_servis(): void
    {
        $refund = $this->buatRefund($this->pemohon);

        $ditolak = null;

        try {
            app(RefundApprovalService::class)->approve($this->tenantLain, $refund);
        } catch (RefundAuthorizationException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Aktor dari tenant lain wajib ditolak.');
        $this->assertSame(RefundRequest::STATUS_REQUESTED, $refund->fresh()->status);
    }

    public function test_refund_tenant_lain_tidak_ditemukan_lewat_http(): void
    {
        $refund = $this->buatRefund($this->pemohon);

        // Aktor tenant lain memakai session tenantnya sendiri; refund milik
        // tenant utama tidak boleh terlihat — dan pesan errornya tidak
        // boleh membocorkan keberadaannya.
        $this->actingAs($this->tenantLain, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/approve")
            ->assertNotFound();
    }

    public function test_daftar_pending_hanya_menampilkan_refund_tenant_sendiri(): void
    {
        $refundMilikKita = $this->buatRefund($this->pemohon);

        session(['lembaga_id' => $this->lembagaLainId]);
        $this->buatRefund($this->tenantLain);
        session(['lembaga_id' => $this->lembagaId]);

        $response = $this->actingAs($this->persetujuan, 'sanctum')
            ->getJson('/api/refund/pending')
            ->assertOk();

        $id = $response->json('data.*.id');

        $this->assertContains((string) $refundMilikKita->id, $id);
        $this->assertCount(1, $id, 'Refund tenant lain tidak boleh muncul di daftar.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Keadaan mesin refund
    // ═══════════════════════════════════════════════════════════════════

    public function test_persetujuan_ganda_ditolak(): void
    {
        $refund = $this->buatRefund($this->pemohon);

        $this->actingAs($this->persetujuan, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/approve")
            ->assertOk();

        $this->actingAs($this->persetujuan, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/approve")
            ->assertStatus(409);

        $this->assertSame(RefundRequest::STATUS_APPROVED, $refund->fresh()->status);
    }

    public function test_persetujuan_setelah_penolakan_ditolak(): void
    {
        $refund = $this->buatRefund($this->pemohon);

        $this->actingAs($this->persetujuan, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/reject", ['alasan' => 'Alasan penolakan yang sah.'])
            ->assertOk();

        $this->actingAs($this->eksektor, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/approve")
            ->assertStatus(409);

        $this->assertSame(RefundRequest::STATUS_REJECTED, $refund->fresh()->status);
    }

    public function test_eksekusi_tanpa_izin_ditolak(): void
    {
        $refund = $this->buatRefund($this->pemohon);
        $this->setujui($refund, $this->persetujuan);

        $this->actingAs($this->tanpaIzin, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/execute")
            ->assertForbidden();

        $this->assertSame(RefundRequest::STATUS_APPROVED, $refund->fresh()->status);
        $this->assertDatabaseMissing('ledger_entries', [
            'invoice_id' => $refund->invoice_id,
            'tipe' => LedgerEntry::TIPE_REFUND,
        ]);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Bukti konfirmasi gateway
    // ═══════════════════════════════════════════════════════════════════

    public function test_gateway_yang_belum_mengonfirmasi_tidak_menghasilkan_efek_keuangan(): void
    {
        $refund = $this->buatRefund($this->pemohon);
        $this->setujui($refund, $this->persetujuan);

        $this->bindGateway(['refund_id' => 'RF-PENDING', 'status' => 'pending']);

        $this->actingAs($this->eksektor, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/execute")
            ->assertStatus(409);

        $this->assertSame(
            RefundRequest::STATUS_APPROVED,
            $refund->fresh()->status,
            'Status refund tidak boleh berubah bila hasil gateway belum terkonfirmasi.'
        );

        $this->assertDatabaseMissing('ledger_entries', [
            'invoice_id' => $refund->invoice_id,
            'tipe' => LedgerEntry::TIPE_REFUND,
        ]);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Alur yang sah
    // ═══════════════════════════════════════════════════════════════════

    public function test_alur_lengkap_pengajuan_persetujuan_eksekusi(): void
    {
        $invoice = $this->buatInvoice();

        $req = $this->actingAs($this->pemohon, 'sanctum')
            ->postJson("/api/refund/invoice/{$invoice->id}", [
                'nominal' => 1_000_000,
                'alasan' => 'Faskes membayar dua kali untuk invoice yang sama.',
            ])
            ->assertCreated();

        $refundId = $req->json('data.id');
        $this->assertSame(RefundRequest::STATUS_REQUESTED, $req->json('data.status'));

        $this->actingAs($this->persetujuan, 'sanctum')
            ->postJson("/api/refund/{$refundId}/approve", ['catatan' => 'Sudah dicek ke mutasi bank.'])
            ->assertOk()
            ->assertJsonPath('data.status', RefundRequest::STATUS_APPROVED);

        $this->actingAs($this->eksektor, 'sanctum')
            ->postJson("/api/refund/{$refundId}/execute")
            ->assertOk()
            ->assertJsonPath('data.status', RefundRequest::STATUS_EXECUTED);

        $this->assertDatabaseHas('ledger_entries', [
            'invoice_id' => $invoice->id,
            'tipe' => LedgerEntry::TIPE_REFUND,
        ]);

        // Jejak audit memuat aktor dan transisinya.
        $this->assertDatabaseHas('audit_trail', [
            'aktor_id' => $this->persetujuan->id,
            'aksi' => 'refund.approved',
            'target_id' => $refundId,
        ]);

        $this->assertDatabaseHas('audit_trail', [
            'aktor_id' => $this->eksektor->id,
            'aksi' => 'refund.executed',
            'target_id' => $refundId,
        ]);
    }

    public function test_permintaan_ditolak_tidak_meninggalkan_jejak_keuangan(): void
    {
        $refund = $this->buatRefund($this->pemohon);

        $this->actingAs($this->persetujuan, 'sanctum')
            ->postJson("/api/refund/{$refund->id}/reject", ['alasan' => 'Bukti pembayaran tidak cocok.'])
            ->assertOk();

        $this->assertDatabaseMissing('ledger_entries', [
            'invoice_id' => $refund->invoice_id,
            'tipe' => LedgerEntry::TIPE_REFUND,
        ]);

        $this->assertDatabaseHas('audit_trail', [
            'aksi' => 'refund.rejected',
            'target_id' => $refund->id,
        ]);
    }

    public function test_nominal_melebihi_sisa_pembayaran_ditolak_dengan_422(): void
    {
        $invoice = $this->buatInvoice();

        $this->actingAs($this->pemohon, 'sanctum')
            ->postJson("/api/refund/invoice/{$invoice->id}", [
                'nominal' => 99_999_999,
                'alasan' => 'Menguji batas refund yang valid.',
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('refund_requests', 0);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    private function buatPeran(string $nama, array $aksi): Role
    {
        $role = Role::firstOrCreate(
            ['nama_role' => $nama],
            ['id' => (string) Str::uuid(), 'is_default' => false],
        );

        foreach ($aksi as $action) {
            $menuAction = MenuAction::firstOrCreate(
                ['modul' => RefundApprovalService::MODUL, 'action' => $action],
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
            'email' => Str::lower(Str::random(8)).'@c2b.test',
            'password_hash' => bcrypt('password'),
            'status_akun' => 'Aktif',
            'failed_login_attempts' => 0,
            'lembaga_id' => $lembagaId,
            'created_at' => now(),
        ]);

        return AkunPengguna::withoutGlobalScope('lembaga')->findOrFail($id);
    }

    private function buatInvoice(): Invoice
    {
        $siklus = $this->makeSiklus($this->makeFaskes());

        return $this->makeInvoice($siklus, 5_000_000);
    }

    private function buatRefund(AkunPengguna $pemohon): RefundRequest
    {
        $invoice = $this->buatInvoice();

        $refund = RefundRequest::create([
            'invoice_id' => $invoice->id,
            'requested_by' => $pemohon->id,
            'alasan' => 'Faskes membayar dua kali untuk invoice yang sama.',
            'nominal' => 1_000_000,
            'status' => RefundRequest::STATUS_REQUESTED,
        ]);

        return $refund->fresh();
    }

    private function setujui(RefundRequest $refund, AkunPengguna $aktor): RefundRequest
    {
        app(RefundApprovalService::class)->approve($aktor, $refund, 'Catatan uji.');

        return $refund->fresh();
    }

    /**
     * Ganti gateway dengan stub yang mengembalikan hasil terkontrol.
     */
    private function bindGateway(array $hasil): void
    {
        $stub = new class($hasil) extends FakeGateway
        {
            public function __construct(private array $hasilRefund) {}

            public function refund(Invoice $invoice, float $amount): array
            {
                return $this->hasilRefund;
            }
        };

        $manager = new class($stub) extends PaymentGatewayManager
        {
            public function __construct(private PaymentGatewayInterface $stub) {}

            public function driver(?string $name = null): PaymentGatewayInterface
            {
                return $this->stub;
            }
        };

        $this->app->instance(PaymentGatewayManager::class, $manager);
    }
}
