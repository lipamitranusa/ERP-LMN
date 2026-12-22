<?php

namespace Tests\Feature;

use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditException;
use App\Models\CustomerCreditMutation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\CustomerCreditMonetaryCorrectionService;
use App\Services\Keuangan\Desimal;
use App\Services\Keuangan\InvoiceArService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2A — koreksi moneter invoice (ADR-19).
 *
 * Yang diuji:
 *
 *   - Koreksi membukukan **selisih ekonomi**, bukan pembalikan buta:
 *     nominal naik → Dr Piutang Usaha / Cr Pendapatan; nominal turun →
 *     Dr Pendapatan / Cr Piutang Usaha.
 *   - Selisih nol tidak menghasilkan jurnal.
 *   - Periode asal dipakai; periode tertutup memblokir koreksi karena
 *     prosedur koreksi periode tertutup belum disetujui akuntan.
 *   - Idempotensi per peristiwa, dan penolakan payload berbeda untuk
 *     peristiwa yang sama.
 *   - Koreksi **tidak** menyentuh kewajiban kredit pelanggan: yang
 *     dikoreksi adalah piutang dan pendapatan.
 *
 * @group batch-c2a
 */
class CustomerCreditMonetaryCorrectionTest extends TestCase
{
    use AccountingFixtures;
    use CustomerCreditWorkflowFixtures;
    use RefreshDatabase;

    private function koreksiService(): CustomerCreditMonetaryCorrectionService
    {
        return app(CustomerCreditMonetaryCorrectionService::class);
    }

    private function invoiceAr(): InvoiceArService
    {
        return app(InvoiceArService::class);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Arah koreksi
    // ═══════════════════════════════════════════════════════════════════

    public function test_koreksi_nominal_naik_mendebit_piutang_dan_mengkredit_pendapatan(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $hasil = $this->koreksiService()->koreksi(
            $staff,
            (string) session('lembaga_id'),
            $invoice,
            '6000000.00',
            'koreksi:naik:1',
            'ADJ-001',
        );

        $this->assertTrue($hasil['dibuat']);
        $this->assertSame('1000000.00', $hasil['delta']);

        $jurnal = $hasil['jurnal'];
        $this->assertNotNull($jurnal);

        $detail = $jurnal->details()->get()->keyBy('coa_id');
        $coaPiutang = $this->coaAktif('1105');
        $coaPendapatan = $this->coaAktif('4101');

        $this->assertSame('1000000.00', (string) $detail[$coaPiutang->id]->debit);
        $this->assertSame('1000000.00', (string) $detail[$coaPendapatan->id]->kredit);
    }

    public function test_koreksi_nominal_turun_mendebit_pendapatan_dan_mengkredit_piutang(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $hasil = $this->koreksiService()->koreksi(
            $staff,
            (string) session('lembaga_id'),
            $invoice,
            '4000000.00',
            'koreksi:turun:1',
            'ADJ-002',
        );

        $this->assertSame('-1000000.00', $hasil['delta']);

        $detail = $hasil['jurnal']->details()->get()->keyBy('coa_id');
        $coaPiutang = $this->coaAktif('1105');
        $coaPendapatan = $this->coaAktif('4101');

        $this->assertSame('1000000.00', (string) $detail[$coaPendapatan->id]->debit);
        $this->assertSame('1000000.00', (string) $detail[$coaPiutang->id]->kredit);
    }

    public function test_koreksi_tidak_membalik_pengakuan_penuh(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $coaPiutang = $this->coaAktif('1105');
        $coaPendapatan = $this->coaAktif('4101');

        $piutangSebelum = $this->glNettoCoa((string) $coaPiutang->id);
        $pendapatanSebelum = $this->glNettoCoa((string) $coaPendapatan->id);

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:partial:1', 'ADJ-003',
        );

        // Pengakuan awal 5.000.000 + koreksi 1.000.000 = 6.000.000.
        // Kalau ini pembalikan penuh, hasilnya 0. Yang diperiksa adalah
        // **selisihnya**, bukan saldo absolut — supayaujinya tidak
        // bergantung pada saldo awal yang bisa berubah.
        $this->assertSame(
            Desimal::kurang($pendapatanSebelum, '1000000.00'),
            $this->glNettoCoa((string) $coaPendapatan->id),
            'Koreksi harus menambah pendapatan sebesar selisihnya, bukan membalikkan pengakuan.'
        );
        $this->assertSame(
            Desimal::tambah($piutangSebelum, '1000000.00'),
            $this->glNettoCoa((string) $coaPiutang->id),
            'Piutang harus naik sebesar selisih ekonomi yang dikoreksi.'
        );
    }

    public function test_selisih_nol_tidak_membuat_jurnal(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $hasil = $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '5000000.00', 'koreksi:nol:1', 'ADJ-004',
        );

        $this->assertFalse($hasil['dibuat']);
        $this->assertNull($hasil['jurnal']);
        $this->assertSame('0.00', $hasil['delta']);

        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', CustomerCreditMonetaryCorrectionService::REF_TYPE_JURNAL)
                ->count(),
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Batasan
    // ═══════════════════════════════════════════════════════════════════

    public function test_koreksi_pada_periode_tertutup_diblokir(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $this->tutupPeriode(2026, 3);

        $this->expectException(CustomerCreditBlockedException::class);
        $this->expectExceptionMessage('sudah tertutup');

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:periode-tutup:1', 'ADJ-005',
        );
    }

    public function test_koreksi_invoice_tanpa_pengakuan_pendapatan_diblokir(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $faskes = $this->makeFaskes();
        $siklus = $this->makeSiklus($faskes);
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        $this->expectException(CustomerCreditBlockedException::class);
        $this->expectExceptionMessage('belum punya jurnal pengakuan pendapatan');

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:tanpa-akrual:1', 'ADJ-006',
        );
    }

    public function test_koreksi_invoice_yang_sudah_dibatalkan_diblokir(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $invoice->forceFill(['status' => Invoice::STATUS_SUPERSEDED])->save();

        $this->expectException(CustomerCreditBlockedException::class);
        $this->expectExceptionMessage('tidak dapat dikoreksi moneter');

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:superseded:1', 'ADJ-007',
        );
    }

    public function test_koreksi_penurunan_melebihi_sisa_piutang_diblokir(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();

        // Invoice 5.000.000, dibayar 2.000.000 → sisa piutang 3.000.000.
        [$invoice] = $this->makeInvoiceTerakruTerbayar(5_000_000, 2_000_000, '2026-03-10');

        // Nominal baru 1.000.000 → selisih turun 4.000.000, melebihi sisa
        // piutang 3.000.000. Kelebihannya menuntut kewajiban kredit baru.
        $this->expectException(CustomerCreditBlockedException::class);
        $this->expectExceptionMessage('melebihi sisa piutang');

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '1000000.00', 'koreksi:penurunan-berlebih:1', 'ADJ-008',
        );
    }

    public function test_koreksi_invoice_dengan_komponen_pajak_diblokir(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $this->tambahKomponenPajakPadaAkrual($invoice);

        $this->expectException(CustomerCreditBlockedException::class);

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:pajak:1', 'ADJ-009',
        );
    }

    public function test_koreksi_nominal_nol_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $this->expectException(CustomerCreditException::class);
        $this->expectExceptionMessage('lebih besar dari nol');

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '0.00', 'koreksi:nol:1', 'ADJ-010',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Idempotensi
    // ═══════════════════════════════════════════════════════════════════

    public function test_peristiwa_yang_sama_dengan_payload_sama_tidak_menggandakan_jurnal(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $pertama = $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:idem:1', 'ADJ-011',
        );

        $kedua = $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:idem:1', 'ADJ-011',
        );

        $this->assertTrue($pertama['dibuat']);
        $this->assertFalse($kedua['dibuat']);
        $this->assertSame((string) $pertama['jurnal']->id, (string) $kedua['jurnal']->id);

        $this->assertSame(
            1,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', CustomerCreditMonetaryCorrectionService::REF_TYPE_JURNAL)
                ->count(),
        );
    }

    public function test_peristiwa_yang_sama_dengan_payload_berbeda_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:konflik:1', 'ADJ-012',
        );

        $this->expectException(CustomerCreditException::class);
        $this->expectExceptionMessage('sudah pernah dibukukan');

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '7000000.00', 'koreksi:konflik:1', 'ADJ-013',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Dampak samping
    // ═══════════════════════════════════════════════════════════════════

    public function test_koreksi_tidak_menyentuh_kewajiban_kredit_pelanggan(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $jumlahMutasiSebelum = CustomerCreditMutation::withoutGlobalScope('lembaga')->count();

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:tanpa-cc:1', 'ADJ-014',
        );

        $this->assertSame(
            $jumlahMutasiSebelum,
            CustomerCreditMutation::withoutGlobalScope('lembaga')->count(),
            'Koreksi moneter tidak boleh membuat mutasi kewajiban kredit pelanggan.'
        );
    }

    public function test_koreksi_tidak_mengubah_status_pembayaran_invoice(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $statusSebelum = (string) $invoice->status;

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:status:1', 'ADJ-015',
        );

        $invoice->refresh();

        $this->assertSame($statusSebelum, (string) $invoice->status);
    }

    public function test_koreksi_mencatat_entri_subledger_operasional(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $this->koreksiService()->koreksi(
            $staff, (string) session('lembaga_id'), $invoice,
            '6000000.00', 'koreksi:subledger:1', 'ADJ-016',
        );

        $entri = LedgerEntry::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_KOREKSI_MONETER)
            ->first();

        $this->assertNotNull($entri);
        $this->assertSame('1000000.00', (string) $entri->nominal_neto);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Lapis HTTP
    // ═══════════════════════════════════════════════════════════════════

    public function test_endpoint_koreksi_berhasil(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $respons = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customer-credit/invoice/'.$invoice->id.'/monetary-correction', [
                'lembaga_id' => session('lembaga_id'),
                'nominal_baru' => '6000000.00',
                'idempotency_key' => 'koreksi:http:1',
                'bukti_persetujuan' => 'ADJ-017',
            ]);

        $respons->assertOk();
        $respons->assertJsonPath('data.delta', '1000000.00');
        $respons->assertJsonPath('data.jurnal_dibuat', true);
    }

    public function test_endpoint_koreksi_ditolak_tanpa_izin_eksekusi(): void
    {
        $this->siapkanTenantC2A();

        $manager = $this->makeManager();
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/customer-credit/invoice/'.$invoice->id.'/monetary-correction', [
                'lembaga_id' => session('lembaga_id'),
                'nominal_baru' => '6000000.00',
                'idempotency_key' => 'koreksi:http:2',
            ])
            ->assertStatus(403);
    }

    public function test_endpoint_koreksi_invoice_tenant_lain_menghasilkan_404(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customer-credit/invoice/'.Str::uuid().'/monetary-correction', [
                'lembaga_id' => session('lembaga_id'),
                'nominal_baru' => '6000000.00',
                'idempotency_key' => 'koreksi:http:3',
            ])
            ->assertStatus(404);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    private function tutupPeriode(int $tahun, int $bulan): void
    {
        DB::table('periode_tutup')->updateOrInsert(
            ['lembaga_id' => session('lembaga_id'), 'tahun' => $tahun, 'bulan' => $bulan],
            [
                'id' => (string) Str::uuid(),
                'status' => 'tertutup',
                'catatan' => 'Uji C.2A periode tertutup',
                'ditutup_oleh' => null,
                'ditutup_pada' => '2026-04-01 10:00:00',
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }

    /**
     * Ubah jurnal pengakuan invoice menjadi jurnal dengan komponen pajak.
     */
    private function tambahKomponenPajakPadaAkrual(Invoice $invoice): void
    {
        $akrual = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->firstOrFail();

        $coaPpn = $this->coaAktif('2104');
        $coaPiutang = $this->coaAktif('1105');

        DB::table('jurnal_umum_detail')
            ->where('jurnal_umum_id', $akrual->id)
            ->where('coa_id', $coaPiutang->id)
            ->update(['debit' => '6000000.00']);

        DB::table('jurnal_umum_detail')->insert([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $akrual->id,
            'coa_id' => $coaPpn->id,
            'debit' => '0.00',
            'kredit' => '1000000.00',
        ]);

        DB::table('jurnal_umum')->where('id', $akrual->id)->update([
            'total_debit' => '6000000.00',
            'total_kredit' => '6000000.00',
        ]);
    }
}
