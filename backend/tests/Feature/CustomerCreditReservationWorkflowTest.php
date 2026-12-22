<?php

namespace Tests\Feature;

use App\Exceptions\CustomerCreditAuthorizationException;
use App\Exceptions\CustomerCreditException;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Models\MenuAction;
use App\Services\Keuangan\CustomerCreditHakAkses;
use App\Services\Keuangan\CustomerCreditReservationService;
use App\Services\Keuangan\CustomerCreditSaldoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2A — alur reservasi (Opsi A).
 *
 * Opsi A yang diuji:
 *
 *   - `menunggu`  → **tidak** menahan dana.
 *   - `disetujui` → menahan dana (reserved).
 *   - `ditolak` / `dibatalkan` → dana dilepas.
 *   - `dieksekusi` → dana berpindah menjadi mutasi dan penahan dilepas.
 *
 * Pemisahan tugas ditegakkan: yang mengajukan tidak boleh menyetujui
 * permintaannya sendiri.
 *
 * @group batch-c2a
 */
class CustomerCreditReservationWorkflowTest extends TestCase
{
    use AccountingFixtures;
    use CustomerCreditWorkflowFixtures;
    use RefreshDatabase;

    private function reservasiService(): CustomerCreditReservationService
    {
        return app(CustomerCreditReservationService::class);
    }

    private function saldoService(): CustomerCreditSaldoService
    {
        return app(CustomerCreditSaldoService::class);
    }

    /**
     * @return array{0: string, 1: string} id pelanggan dan id faskes
     */
    private function pelangganDenganDana(string $nominal = '3000000.00'): array
    {
        return $this->makePelanggan($nominal);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Pengajuan
    // ═══════════════════════════════════════════════════════════════════

    public function test_pengajuan_membuat_reservasi_menunggu_tanpa_menahan_dana(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff,
            (string) session('lembaga_id'),
            $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI,
            '1000000.00',
            (string) $invoice->id,
            'cc:reservasi:uji-1',
        );

        $this->assertSame(CustomerCreditReservation::STATUS_MENUNGGU, $reservasi->status);
        $this->assertSame((string) $staff->id, (string) $reservasi->requested_by);

        $saldo = $this->saldoService()->saldo((string) session('lembaga_id'), $pelangganId);

        $this->assertSame('3000000.00', $saldo['posted']);
        $this->assertSame(
            '0.00',
            $saldo['reserved'],
            'Reservasi berstatus menunggu tidak boleh menahan dana (Opsi A).'
        );
        $this->assertSame('3000000.00', $saldo['available']);
    }

    public function test_pengajuan_dengan_kunci_sama_idempotent(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$pelangganId] = $this->pelangganDenganDana();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $pertama = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:idem',
        );

        $kedua = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:idem',
        );

        $this->assertSame((string) $pertama->id, (string) $kedua->id);
        $this->assertSame(
            1,
            CustomerCreditReservation::withoutGlobalScope('lembaga')->count(),
            'Pengajuan dengan kunci sama tidak boleh menggandakan reservasi.'
        );
    }

    public function test_pengajuan_alokasi_tanpa_invoice_tujuan_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$pelangganId] = $this->pelangganDenganDana();

        $this->expectException(CustomerCreditException::class);

        $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            null, 'cc:reservasi:tanpa-invoice',
        );
    }

    public function test_pengajuan_nominal_nol_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$pelangganId] = $this->pelangganDenganDana();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $this->expectException(CustomerCreditException::class);

        $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '0.00',
            (string) $invoice->id, 'cc:reservasi:nol',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Persetujuan
    // ═══════════════════════════════════════════════════════════════════

    public function test_persetujuan_menahan_dana(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:setuju',
        );

        $disetujui = $this->reservasiService()->setujui(
            $manager, (string) session('lembaga_id'), $reservasi, 'Dana tersedia',
        );

        $this->assertSame(CustomerCreditReservation::STATUS_DISETUJUI, $disetujui->status);
        $this->assertSame((string) $manager->id, (string) $disetujui->decided_by);
        $this->assertNotNull($disetujui->decided_at);

        $saldo = $this->saldoService()->saldo((string) session('lembaga_id'), $pelangganId);

        $this->assertSame('1000000.00', $saldo['reserved'], 'Reservasi disetujui harus menahan dana.');
        $this->assertSame('2000000.00', $saldo['available']);
    }

    public function test_pemohon_tidak_boleh_menyetujui_permintaannya_sendiri(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$pelangganId] = $this->pelangganDenganDana();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:self-approve',
        );

        // Staff memegang izin Ajukan, bukan Setujui.aksinya ditambah
        // secara artificial supaya uji ini murni menguji aturan
        // pemisahan tugas, bukan aturan izin.
        $this->beriIzinTambahan($staff, CustomerCreditHakAkses::AKSI_SETUJUI);

        $this->expectException(CustomerCreditAuthorizationException::class);
        $this->expectExceptionMessage('tidak boleh diputuskan oleh pemohonnya sendiri');

        $this->reservasiService()->setujui($staff, (string) session('lembaga_id'), $reservasi);
    }

    public function test_persetujuan_tanpa_saldo_cukup_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('500000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:kurang',
        );

        $this->expectException(CustomerCreditException::class);
        $this->expectExceptionMessage('Dana tidak cukup');

        $this->reservasiService()->setujui($manager, (string) session('lembaga_id'), $reservasi);
    }

    public function test_persetujuan_kedua_sampai_saldo_tidak_cukup_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $pertama = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '2000000.00',
            (string) $invoice->id, 'cc:reservasi:a',
        );

        $kedua = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '2000000.00',
            (string) $invoice->id, 'cc:reservasi:b',
        );

        $this->reservasiService()->setujui($manager, (string) session('lembaga_id'), $pertama);

        $this->expectException(CustomerCreditException::class);
        $this->expectExceptionMessage('Dana tidak cukup');

        $this->reservasiService()->setujui($manager, (string) session('lembaga_id'), $kedua);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Penolakan dan pembatalan
    // ═══════════════════════════════════════════════════════════════════

    public function test_penolakan_melepas_dana(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:tolak',
        );

        $ditolak = $this->reservasiService()->tolak(
            $manager, (string) session('lembaga_id'), $reservasi, 'Saldo pelanggan tidak mencukupi',
        );

        $this->assertSame(CustomerCreditReservation::STATUS_DITOLAK, $ditolak->status);

        $saldo = $this->saldoService()->saldo((string) session('lembaga_id'), $pelangganId);
        $this->assertSame('0.00', $saldo['reserved']);
        $this->assertSame('3000000.00', $saldo['available']);
    }

    public function test_penolakan_tanpa_alasan_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:tolak-alasan',
        );

        $this->expectException(CustomerCreditException::class);
        $this->expectExceptionMessage('Alasan penolakan wajib diisi');

        $this->reservasiService()->tolak($manager, (string) session('lembaga_id'), $reservasi, '   ');
    }

    public function test_pembatalan_oleh_pemohon_melepas_dana(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:batal',
        );

        $disetujui = $this->reservasiService()->setujui(
            $manager, (string) session('lembaga_id'), $reservasi,
        );

        $dibatalkan = $this->reservasiService()->batalkan(
            $staff, (string) session('lembaga_id'), $disetujui, 'Pelanggan membatalkan',
        );

        $this->assertSame(CustomerCreditReservation::STATUS_DIBATALKAN, $dibatalkan->status);

        $saldo = $this->saldoService()->saldo((string) session('lembaga_id'), $pelangganId);
        $this->assertSame('0.00', $saldo['reserved'], 'Pembatalan harus melepas dana yang tertahan.');
    }

    public function test_status_terminal_tidak_bisa_dibuka_lagi(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:terminal',
        );

        $ditolak = $this->reservasiService()->tolak(
            $manager, (string) session('lembaga_id'), $reservasi, 'Ditolak',
        );

        $this->expectException(CustomerCreditException::class);
        $this->expectExceptionMessage('tidak dalam status');

        $this->reservasiService()->setujui($manager, (string) session('lembaga_id'), $ditolak);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Eksekusi
    // ═══════════════════════════════════════════════════════════════════

    public function test_reservasi_refund_wajib_menunjuk_invoice_sumber_dana(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$pelangganId] = $this->pelangganDenganDana();

        // Tanpa invoice sumber, tidak ada pembayaran yang bisa ditunjukkan
        // sebagai asal uang yang dikembalikan — pengajuan ditolak.
        $this->expectException(CustomerCreditException::class);
        $this->expectExceptionMessage('invoice sumber dana');

        $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_REFUND, '1000000.00',
            null, 'cc:reservasi:refund',
        );
    }

    public function test_eksekusi_alokasi_memindahkan_dana_dan_melepas_penahan(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:eksekusi',
        );

        $disetujui = $this->reservasiService()->setujui(
            $manager, (string) session('lembaga_id'), $reservasi,
        );

        $hasil = $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);

        $this->assertSame(CustomerCreditReservation::STATUS_DIEXECUTE, $hasil['reservasi']->status);

        $saldo = $this->saldoService()->saldo((string) session('lembaga_id'), $pelangganId);

        $this->assertSame('2000000.00', $saldo['posted'], 'Saldo posted berkurang setelah alokasi.');
        $this->assertSame('0.00', $saldo['reserved'], 'Penahan dilepas setelah alokasi.');
        $this->assertSame('2000000.00', $saldo['available']);

        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('source_type', CustomerCreditMutation::SOURCE_RESERVASI)
            ->where('source_id', (string) $reservasi->id)
            ->first();

        $this->assertNotNull($mutasi, 'Alokasi harus menghasilkan mutasi yang menunjuk reservasi.');
        $this->assertSame(CustomerCreditMutation::TIPE_ALOKASI, $mutasi->tipe);
        $this->assertSame(CustomerCreditMutation::ARAH_KURANG, $mutasi->arah);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Lapis HTTP
    // ═══════════════════════════════════════════════════════════════════

    public function test_alur_http_pengajuan_persetujuan_dan_eksekusi(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $respons = $this->actingAs($staff, 'sanctum')->postJson('/api/customer-credit/reservations', [
            'lembaga_id' => session('lembaga_id'),
            'customer_credit_id' => $pelangganId,
            'tipe' => CustomerCreditReservation::TIPE_ALOKASI,
            'nominal' => '1000000.00',
            'invoice_id' => (string) $invoice->id,
            'idempotency_key' => 'cc:http:1',
        ]);

        $respons->assertCreated();
        $reservasiId = $respons->json('data.id');

        $this->assertSame(
            CustomerCreditReservation::STATUS_MENUNGGU,
            $respons->json('data.status'),
        );

        // Staff tidak boleh menyetujui.
        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customer-credit/reservations/'.$reservasiId.'/approve', [
                'lembaga_id' => session('lembaga_id'),
            ])
            ->assertStatus(403);

        // Manager menyetujui.
        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/customer-credit/reservations/'.$reservasiId.'/approve', [
                'lembaga_id' => session('lembaga_id'),
                'alasan' => 'Dana tersedia',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', CustomerCreditReservation::STATUS_DISETUJUI);

        // Manager tidak boleh mengeksekusi.
        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/customer-credit/reservations/'.$reservasiId.'/execute', [
                'lembaga_id' => session('lembaga_id'),
            ])
            ->assertStatus(403);

        // Staff mengeksekusi.
        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customer-credit/reservations/'.$reservasiId.'/execute', [
                'lembaga_id' => session('lembaga_id'),
            ])
            ->assertOk();
    }

    public function test_endpoint_reservasi_tenant_lain_menghasilkan_404(): void
    {
        $this->siapkanTenantC2A();

        $manager = $this->makeManager();

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/customer-credit/reservations/'.Str::uuid().'/approve', [
                'lembaga_id' => session('lembaga_id'),
            ])
            ->assertStatus(404);
    }

    public function test_endpoint_pengajuan_tanpa_tenant_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$pelangganId] = $this->pelangganDenganDana();

        session()->forget('lembaga_id');

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customer-credit/reservations', [
                'customer_credit_id' => $pelangganId,
                'tipe' => CustomerCreditReservation::TIPE_ALOKASI,
                'nominal' => '100000.00',
                'idempotency_key' => 'cc:http:tanpa-tenant',
            ])
            ->assertStatus(422);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Faskes pemilik kewajiban kredit pelanggan.
     */
    private function faskesPelanggan(string $pelangganId): string
    {
        $header = CustomerCredit::withoutGlobalScope('lembaga')
            ->whereKey($pelangganId)
            ->firstOrFail();

        return (string) $header->faskes_id;
    }

    /**
     * Beri satu izin tambahan ke peran akun — dipakai untuk menguji aturan
     * pemisahan tugas secara terpisah dari aturan izin.
     */
    private function beriIzinTambahan($aktor, string $aksi): void
    {
        $menuAction = MenuAction::where('modul', CustomerCreditHakAkses::MODUL)
            ->where('action', $aksi)
            ->firstOrFail();

        DB::table('role_privileges')->updateOrInsert(
            ['role_id' => $aktor->role_id, 'menu_action_id' => $menuAction->id],
            ['id' => (string) Str::uuid(), 'diizinkan' => true],
        );

        $aktor->unsetRelation('role');
        $aktor->load('role');
    }
}
