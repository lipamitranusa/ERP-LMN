<?php

namespace Tests\Feature;

use App\Exceptions\JurnalAkrualException;
use App\Exceptions\JurnalKonteksLembagaException;
use App\Exceptions\PeriodeTutupException;
use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\Coa;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\KategoriJurnal;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\PeriodeTutup;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\LedgerService;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Payment\InvoicePaidCalculator;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Mockery;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Remediation Batch C.1A — keamanan lifecycle invoice.
 *
 * Enam kelompok skenario wajib:
 *   A. Integritas akrual asli (ADR-06).
 *   B. Atomisitas operasi supersede.
 *   C. Keamanan tenant.
 *   D. Idempotensi pembalikan.
 *   E. Periode akuntansi.
 *   F. Invariant yang sudah ada (TC-ACC-020/027/028 dan turunan Batch C.6A).
 *
 * Rujukan: QA/PROMPT_BATCH_C1A.md §18, QA/INVOICE_REVERSAL_SAFETY_REPORT.md.
 */
class RemediationBatchC1ASafetyTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    private const TANGGAL_ASAL = '2026-03-10';

    // ═══════════════════════════════════════════════════════════════════════
    // Helpers
    // ═══════════════════════════════════════════════════════════════════════

    private function accrual(): AccrualJournalService
    {
        return app(AccrualJournalService::class);
    }

    private function coa(string $kode): Coa
    {
        return Coa::withoutGlobalScope('lembaga')
            ->where('kode', $kode)
            ->where('lembaga_id', session('lembaga_id'))
            ->firstOrFail();
    }

    /**
     * Invoice + jurnal akrual pendapatan di periode 2026-03.
     */
    private function invoiceTerakru(float $total = 5_000_000): Invoice
    {
        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, $total, self::TANGGAL_ASAL);

        $jurnal = $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);
        $this->assertNotNull($jurnal, 'Jurnal akrual pendapatan harus terbentuk pada skenario ini.');

        return $invoice;
    }

    private function reversalCount(string $invoiceId): int
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_REVERSAL)
            ->where('ref_id', $invoiceId)
            ->count();
    }

    /**
     * Total nomor urut yang sudah dialokasikan untuk lemma aktif.
     */
    private function counterDipakai(): int
    {
        return (int) DB::table('jurnal_nomor_urut')
            ->where('lembaga_id', session('lembaga_id'))
            ->sum('nomor_urut');
    }

    /**
     * Hapus jurnal akrual beserta detailnya — mensimulasikan jurnal yang
     * seharusnya ada tapi hilang (bukan sekadar belum pernah dibuat).
     */
    private function hapusJurnalAkrual(Invoice $invoice): void
    {
        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->first();

        $this->assertNotNull($jurnal, 'Jurnal akrual harus ada sebelum dihapus.');

        DB::table('jurnal_umum_detail')->where('jurnal_umum_id', $jurnal->id)->delete();
        DB::table('jurnal_umum')->where('id', $jurnal->id)->delete();
    }

    private function tutupPeriode(int $tahun, int $bulan): void
    {
        $rec = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', session('lembaga_id'))
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->first();

        if (! $rec) {
            $rec = new PeriodeTutup([
                'lembaga_id' => session('lembaga_id'),
                'tahun' => $tahun,
                'bulan' => $bulan,
            ]);
        }

        $rec->status = PeriodeTutup::STATUS_TERTUTUP;
        $rec->catatan = 'Uji C.1A periode tertutup';
        $rec->ditutup_oleh = self::USER_ID;
        $rec->ditutup_pada = '2026-04-01 10:00:00';
        $rec->save();
    }

    private function mutasiPeriode(int $tahun, int $bulan): array
    {
        $row = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.lembaga_id', session('lembaga_id'))
            ->whereYear('jurnal_umum.tanggal', $tahun)
            ->whereMonth('jurnal_umum.tanggal', $bulan)
            ->selectRaw('COALESCE(SUM(jurnal_umum_detail.debit), 0) as d, COALESCE(SUM(jurnal_umum_detail.kredit), 0) as k, COUNT(*) as n')
            ->first();

        return [
            'debit' => round((float) $row->d, 2),
            'kredit' => round((float) $row->k, 2),
            'baris' => (int) $row->n,
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Grup A — Integritas akrual asli (ADR-06)
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c1a_a01_akrual_asli_wajib_ada_tapi_hilang_pembalikan_ditolak(): void
    {
        $this->makeLembaga('Lembaga C.1A-A01');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $statusAwal = $invoice->fresh()->status;

        $this->hapusJurnalAkrual($invoice);

        try {
            $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
            $this->fail('Pembalikan tanpa jurnal akrual asli harus ditolak.');
        } catch (JurnalAkrualException $e) {
            $this->assertStringContainsString('pembalik', strtolower($e->getMessage()));
            $this->assertStringContainsString('pernah dibukukan', $e->getMessage());
        }

        $this->assertSame(0, $this->reversalCount($invoice->id), 'Tidak boleh ada jurnal pembalik.');
        $this->assertSame($statusAwal, $invoice->fresh()->status, 'Status invoice tidak boleh berubah.');
    }

    public function test_c1a_a02_akrual_asli_milik_tenant_lain_ditolak(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga C.1A-A02 A');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $lembagaB = Lembaga::create(['id' => (string) Str::uuid(), 'nama' => 'Lembaga C.1A-A02 B']);

        JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->update(['lembaga_id' => $lembagaB->id]);

        try {
            $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
            $this->fail('Pembalikan atas jurnal milik tenant lain harus ditolak.');
        } catch (JurnalAkrualException $e) {
            $this->assertStringContainsString('pembalik', strtolower($e->getMessage()));
            $this->assertStringContainsString('lembaga lain', $e->getMessage());
        }

        $this->assertSame(0, $this->reversalCount($invoice->id), 'Tidak boleh ada jurnal pembalik.');
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')->where('lembaga_id', $lembagaA->id)->where('ref_type', AccrualJournalService::REF_PENDAPATAN_REVERSAL)->count(),
            'Tidak boleh ada jurnal pembalik di lemma pemanggil.'
        );
    }

    public function test_c1a_a03_akrual_asli_merujuk_invoice_lain_ditolak(): void
    {
        $this->makeLembaga('Lembaga C.1A-A03');
        $this->makeStandardCoa();

        $invoice = $this->makeInvoice($this->makeSiklus($this->makeFaskes()), 5_000_000, self::TANGGAL_ASAL);
        $invoiceLain = $this->makeInvoice($this->makeSiklus($this->makeFaskes('RS C.1A-A03 B')), 7_000_000, self::TANGGAL_ASAL);

        $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);

        // Jurnal akrual invoice pertama dialihkan ke invoice kedua.
        JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->update(['ref_id' => $invoiceLain->id]);

        try {
            $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
            $this->fail('Pembalikan tidak boleh memakai jurnal milik invoice lain.');
        } catch (JurnalAkrualException $e) {
            $this->assertStringContainsString('pembalik', strtolower($e->getMessage()));
        }

        $this->assertSame(0, $this->reversalCount($invoice->id), 'Tidak boleh ada jurnal pembalik untuk invoice pertama.');
        $this->assertSame(0, $this->reversalCount($invoiceLain->id), 'Tidak boleh ada jurnal pembalik untuk invoice kedua.');
    }

    public function test_c1a_a04_akrual_asli_tanpa_detail_ditolak(): void
    {
        $this->makeLembaga('Lembaga C.1A-A04');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        DB::table('jurnal_umum_detail')
            ->whereIn('jurnal_umum_id', JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
                ->where('ref_id', $invoice->id)
                ->pluck('id'))
            ->delete();

        try {
            $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
            $this->fail('Pembalikan atas jurnal tanpa detail harus ditolak.');
        } catch (JurnalAkrualException $e) {
            $this->assertStringContainsString('baris detail', $e->getMessage());
        }

        $this->assertSame(0, $this->reversalCount($invoice->id));
    }

    public function test_c1a_a05_akrual_asli_tidak_konsisten_ditolak(): void
    {
        $this->makeLembaga('Lembaga C.1A-A05');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        // Header jurnal dirubah sehingga tidak sama dengan total detail.
        JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->update(['total_debit' => 9_999_999, 'total_kredit' => 9_999_999]);

        try {
            $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
            $this->fail('Pembalikan atas jurnal yang tidak konsisten harus ditolak.');
        } catch (JurnalAkrualException $e) {
            $this->assertStringContainsString('Total header', $e->getMessage());
        }

        $this->assertSame(0, $this->reversalCount($invoice->id));
    }

    public function test_c1a_a06_akrual_asli_valid_tetap_layak_dibalik(): void
    {
        $this->makeLembaga('Lembaga C.1A-A06');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pembalik, 'Akrual asli yang valid harus tetap bisa dibalik.');
        $this->assertSame(1, $this->reversalCount($invoice->id));
        $this->assertEqualsWithDelta(5_000_000, (float) $pembalik->total_debit, 0.01);
        $this->assertEqualsWithDelta(5_000_000, (float) $pembalik->total_kredit, 0.01);
    }

    public function test_c1a_a07_pembalikan_memakai_detail_jurnal_asli(): void
    {
        $this->makeLembaga('Lembaga C.1A-A07');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $asli = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->firstOrFail();

        $detailAsli = $asli->details()->orderBy('id')->get()
            ->map(fn ($d) => ['coa_id' => $d->coa_id, 'debit' => (float) $d->debit, 'kredit' => (float) $d->kredit])
            ->all();

        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
        $this->assertNotNull($pembalik);

        $detailPembalik = $pembalik->details()->orderBy('id')->get()
            ->map(fn ($d) => ['coa_id' => $d->coa_id, 'debit' => (float) $d->debit, 'kredit' => (float) $d->kredit])
            ->all();

        $this->assertCount(count($detailAsli), $detailPembalik, 'Baris pembalik harus mengikuti baris jurnal asli.');

        foreach ($detailAsli as $i => $baris) {
            $this->assertSame($baris['coa_id'], $detailPembalik[$i]['coa_id'], 'Akun pembalik harus sama dengan akun jurnal asli.');
            $this->assertEqualsWithDelta($baris['kredit'], $detailPembalik[$i]['debit'], 0.01, 'Sisi debit pembalik harus membalik kredit asli.');
            $this->assertEqualsWithDelta($baris['debit'], $detailPembalik[$i]['kredit'], 0.01, 'Sisi kredit pembalik harus membalik debit asli.');
        }
    }

    public function test_c1a_a08_perubahan_tagihan_tidak_mengarang_nominal_pembalikan(): void
    {
        $this->makeLembaga('Lembaga C.1A-A08');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru(5_000_000);

        // Tagihan invoice berubah setelah pengakuan — pembalikan tetap
        // harus membalik nominal yang benar-benar dibukukan.
        $invoice->update(['total_tagihan' => 9_000_000]);

        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pembalik);
        $this->assertEqualsWithDelta(
            5_000_000,
            (float) $pembalik->total_debit,
            0.01,
            'Nominal pembalikan harus mengikuti jurnal asli, bukan tagihan invoice yang berubah.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Grup B — Atomisitas
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c1a_b01_pembalikan_gagal_status_invoice_tetap(): void
    {
        $this->makeLembaga('Lembaga C.1A-B01');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $statusAwal = $invoice->fresh()->status;

        $this->hapusJurnalAkrual($invoice);

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji C.1A-B01');
            $this->fail('Supersede tanpa jurnal akrual asli harus ditolak.');
        } catch (JurnalAkrualException $e) {
            $this->assertStringContainsString('pembalik', strtolower($e->getMessage()));
        }

        $this->assertSame($statusAwal, $invoice->fresh()->status, 'Invoice tidak boleh menjadi superseded.');
        $this->assertSame(0, $this->reversalCount($invoice->id));
    }

    public function test_c1a_b02_pembalikan_gagal_data_pembayaran_tetap(): void
    {
        $this->makeLembaga('Lembaga C.1A-B02');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $bukti = $this->makeBukti($invoice, 2_000_000);

        $this->hapusJurnalAkrual($invoice);

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji C.1A-B02');
            $this->fail('Supersede tanpa jurnal akrual asli harus ditolak.');
        } catch (JurnalAkrualException) {
            // yang diuji: penolakan tidak boleh mengubah pembayaran
        }

        $buktiFresh = BuktiPembayaran::withoutGlobalScope('lembaga')->find($bukti->id);
        $this->assertNotNull($buktiFresh, 'Bukti pembayaran tidak boleh hilang.');
        $this->assertEqualsWithDelta(2_000_000, (float) $buktiFresh->nominal, 0.01);
        $this->assertSame(BuktiPembayaran::STATUS_DITERIMA, $buktiFresh->status_verifikasi);
    }

    public function test_c1a_b03_gagalnya_insert_detail_jurnal_membatalkan_operasi(): void
    {
        $this->makeLembaga('Lembaga C.1A-B03');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $statusAwal = $invoice->fresh()->status;

        // Kegagalan tak terduga pada pembuatan jurnal harus menerus ke
        // pemanggil — bukan ditelan jadi "tidak ada yang dibalik".
        $mock = Mockery::mock(SettlementJournalService::class)->makePartial();
        $mock->shouldReceive('createBalancedJurnal')->andThrow(
            new QueryException('mysql', 'select 1', [], new \Exception('koneksi basis data gagal'))
        );
        $this->app->instance(SettlementJournalService::class, $mock);
        $this->app->forgetInstance(AccrualJournalService::class);
        $this->app->forgetInstance(LedgerService::class);

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji C.1A-B03');
            $this->fail('Kegagalan basis data harus diteruskan, bukan ditelan.');
        } catch (QueryException) {
            // yang diuji: exception tidak ditelan
        }

        $this->assertSame($statusAwal, $invoice->fresh()->status, 'Status invoice tidak boleh berubah.');
        $this->assertSame(0, $this->reversalCount($invoice->id), 'Tidak boleh ada jurnal pembalik.');
        $this->assertSame(
            0,
            LedgerEntry::withoutGlobalScope('lembaga')->where('invoice_id', $invoice->id)->where('tipe', LedgerEntry::TIPE_PENYESUAIAN_PKS)->count(),
            'Tidak boleh ada entri penyesuaian.'
        );
    }

    public function test_c1a_b04_gagalnya_entri_penyesuaian_tidak_meninggalkan_koreksi_sebagian(): void
    {
        $this->makeLembaga('Lembaga C.1A-B04');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $statusAwal = $invoice->fresh()->status;

        Event::listen('eloquent.creating: '.LedgerEntry::class, function ($model) {
            if ($model->tipe === LedgerEntry::TIPE_PENYESUAIAN_PKS) {
                throw new \RuntimeException('Uji C.1A-B04 — entri penyesuaian gagal dibuat');
            }
        });

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji C.1A-B04');
            $this->fail('Kegagalan entri penyesuaian harus membatalkan seluruh operasi.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('penyesuaian gagal dibuat', $e->getMessage());
        }

        $this->assertSame($statusAwal, $invoice->fresh()->status, 'Status invoice harus dikembalikan.');
        $this->assertSame(0, $this->reversalCount($invoice->id), 'Jurnal pembalik harus ikut rollback.');
        $this->assertSame(
            0,
            LedgerEntry::withoutGlobalScope('lembaga')->where('invoice_id', $invoice->id)->where('tipe', LedgerEntry::TIPE_PENYESUAIAN_PKS)->count(),
            'Tidak boleh ada koreksi sebagian.'
        );
    }

    public function test_c1a_b05_tidak_ada_jurnal_yatim_setelah_supersede(): void
    {
        $this->makeLembaga('Lembaga C.1A-B05');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji C.1A-B05');

        $jurnalTanpaDetail = JurnalUmum::withoutGlobalScope('lembaga')
            ->whereDoesntHave('details')
            ->count();

        $this->assertSame(0, $jurnalTanpaDetail, 'Tidak boleh ada jurnal tanpa baris detail.');

        $detailYatim = DB::table('jurnal_umum_detail')
            ->whereNotIn('jurnal_umum_id', DB::table('jurnal_umum')->select('id'))
            ->count();

        $this->assertSame(0, $detailYatim, 'Tidak boleh ada baris detail tanpa jurnal induknya.');
    }

    public function test_c1a_b06_counter_jurnal_tidak_bergeser_pada_pembalikan_gagal(): void
    {
        $this->makeLembaga('Lembaga C.1A-B06');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $sebelum = $this->counterDipakai();

        $this->hapusJurnalAkrual($invoice);

        try {
            $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
            $this->fail('Pembalikan tanpa jurnal akrual asli harus ditolak.');
        } catch (JurnalAkrualException) {
            // yang diuji: tidak ada nomor jurnal yang terpakai
        }

        $this->assertSame($sebelum, $this->counterDipakai(), 'Counter nomor jurnal tidak boleh bergeser.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Grup C — Keamanan tenant
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c1a_c01_operasi_valid_pada_tenant_yang_sama(): void
    {
        $this->makeLembaga('Lembaga C.1A-C01');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pembalik);
        $this->assertSame(session('lembaga_id'), $pembalik->lembaga_id, 'Jurnal pembalik harus milik lemma pemanggil.');
    }

    public function test_c1a_c02_invoice_tenant_lain_tidak_terlihat(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga C.1A-C02 A');
        $this->makeStandardCoa();

        $siklusA = $this->makeSiklus($this->makeFaskes());
        $invoiceA = $this->makeInvoice($siklusA, 5_000_000, self::TANGGAL_ASAL);

        $lembagaB = Lembaga::create(['id' => (string) Str::uuid(), 'nama' => 'Lembaga C.1A-C02 B']);
        $siklusB = $this->makeSiklus($this->makeFaskes('RS C.1A-C02 B'), $lembagaB->id);
        $invoiceB = $this->makeInvoice($siklusB, 5_000_000, self::TANGGAL_ASAL);

        $this->assertNotNull(Invoice::find($invoiceA->id), 'Invoice tenant sendiri harus terlihat.');
        $this->assertNull(Invoice::find($invoiceB->id), 'Invoice tenant lain tidak boleh terlihat pada scope aktif.');

        $this->assertNotNull(Invoice::withoutGlobalScope('lembaga')->find($invoiceB->id), 'Invoice tenant lain tetap ada di basis data.');
        $this->assertNotSame($lembagaA->id, $lembagaB->id);
    }

    public function test_c1a_c03_jurnal_asli_tenant_lain_ditolak(): void
    {
        $this->makeLembaga('Lembaga C.1A-C03');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $lembagaLain = Lembaga::create(['id' => (string) Str::uuid(), 'nama' => 'Lembaga C.1A-C03 Lain']);

        JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->update(['lembaga_id' => $lembagaLain->id]);

        $this->expectException(JurnalAkrualException::class);

        $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
    }

    public function test_c1a_c04_bukti_pembayaran_tenant_lain_tidak_dapat_dipakai(): void
    {
        $this->makeLembaga('Lembaga C.1A-C04');
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, self::TANGGAL_ASAL);

        $lembagaLain = Lembaga::create(['id' => (string) Str::uuid(), 'nama' => 'Lembaga C.1A-C04 Lain']);
        $siklusLain = $this->makeSiklus($this->makeFaskes('RS C.1A-C04 Lain'), $lembagaLain->id);
        $invoiceLain = $this->makeInvoice($siklusLain, 5_000_000, self::TANGGAL_ASAL);

        $bukti = $this->makeBukti($invoiceLain, 5_000_000);

        // Bukti milik invoice tenant lain tidak boleh ikut terhitung pada
        // invoice tenant ini.
        $this->assertSame(0.0, (float) $invoice->totalDiterima(), 'Pembayaran tenant lain tidak boleh masuk ke invoice tenant ini.');

        $this->assertNotNull(BuktiPembayaran::withoutGlobalScope('lembaga')->find($bukti->id));
    }

    public function test_c1a_c05_konteks_tenant_tidak_ada_ditolak(): void
    {
        $this->makeLembaga('Lembaga C.1A-C05');
        $this->makeStandardCoa();

        $this->expectException(JurnalKonteksLembagaException::class);

        app(SettlementJournalService::class)->createBalancedJurnal(
            tanggal: now(),
            kategoriJenis: KategoriJurnal::JENIS_ADJUSTMENT,
            keterangan: 'Uji C.1A-C05',
            refType: 'uji_c1a_c05',
            refId: (string) Str::uuid(),
            lembagaId: null,
            userId: self::USER_ID,
            details: [],
        );
    }

    public function test_c1a_c06_tenant_palsu_tidak_diterima_untuk_invoice_tenant_lain(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = AkunPengguna::where('email', 'klinik-sejahtera@faskes.local')->firstOrFail();
        $lembagaAsli = $user->faskes?->lembaga_id ?? $user->lembaga_id;

        $lembagaLain = Lembaga::create(['id' => (string) Str::uuid(), 'nama' => 'Lembaga C.1A-C06 Lain']);

        $siklusLain = $this->makeSiklus($this->makeFaskes('RS C.1A-C06 Lain'), $lembagaLain->id);
        $invoiceLain = $this->makeInvoice($siklusLain, 5_000_000, self::TANGGAL_ASAL);

        // Header X-Lembaga-Id dipalsukan — middleware harus mengabaikan
        // dan memaksa session ke lemma kanonik user.
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/invoice/'.$invoiceLain->id.'?lembaga_id='.$lembagaLain->id)
            ->assertStatus(404);

        $this->assertNotNull($lembagaAsli);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Grup D — Idempotensi
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c1a_d01_pembalikan_berulang_tidak_menggandakan_jurnal(): void
    {
        $this->makeLembaga('Lembaga C.1A-D01');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $pertama = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
        $kedua = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pertama);
        $this->assertNotNull($kedua);
        $this->assertSame($pertama->id, $kedua->id, 'Pembalikan kedua harus memakai jurnal yang sama.');
        $this->assertSame(1, $this->reversalCount($invoice->id));
    }

    public function test_c1a_d02_pembalikan_yang_sudah_ada_tidak_ditimpa(): void
    {
        $this->makeLembaga('Lembaga C.1A-D02');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $pertama = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
        $sebelum = $pertama->details()->orderBy('id')->get()
            ->map(fn ($d) => ['coa_id' => $d->coa_id, 'debit' => (float) $d->debit, 'kredit' => (float) $d->kredit])
            ->all();

        // Jurnal asli berubah setelah pembalikan pertama terbit.
        DB::table('jurnal_umum_detail')
            ->where('jurnal_umum_id', JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
                ->where('ref_id', $invoice->id)
                ->pluck('id'))
            ->update(['debit' => 7_777_777]);

        $kedua = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertSame($pertama->id, $kedua->id, 'Pembalikan kedua tidak boleh membuat jurnal baru.');

        $sesudah = $kedua->details()->orderBy('id')->get()
            ->map(fn ($d) => ['coa_id' => $d->coa_id, 'debit' => (float) $d->debit, 'kredit' => (float) $d->kredit])
            ->all();

        $this->assertSame($sebelum, $sesudah, 'Isi jurnal pembalik yang sudah ada tidak boleh ditimpa.');
    }

    public function test_c1a_d03_supersede_berulang_tidak_menggandakan_entri_penyesuaian(): void
    {
        $this->makeLembaga('Lembaga C.1A-D03');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji C.1A-D03 pertama');
        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji C.1A-D03 kedua');

        $jumlah = LedgerEntry::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_PENYESUAIAN_PKS)
            ->count();

        $this->assertSame(1, $jumlah, 'Entri penyesuaian hanya boleh ada satu per invoice.');
        $this->assertSame(1, $this->reversalCount($invoice->id), 'Jurnal pembalik hanya boleh ada satu.');
    }

    public function test_c1a_d04_counter_tidak_terpakai_untuk_pembalikan_berulang(): void
    {
        $this->makeLembaga('Lembaga C.1A-D04');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $setelahPertama = $this->counterDipakai();

        $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertSame($setelahPertama, $this->counterDipakai(), 'Pembalikan berulang tidak boleh memakai nomor jurnal baru.');
    }

    public function test_c1a_d05_entri_piutang_lunas_tidak_berkembang(): void
    {
        $this->makeLembaga('Lembaga C.1A-D05');
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, self::TANGGAL_ASAL);

        $this->makeBukti($invoice, 5_000_000);

        $calculator = app(InvoicePaidCalculator::class);
        $calculator->recalculate($invoice);
        $this->assertSame(Invoice::STATUS_LUNAS, $invoice->fresh()->status);

        // Bukti ditolak lalu diterima ulang → status kembali lunas, tapi
        // entri subledger piutang_lunas tidak boleh berdua.
        $bukti = BuktiPembayaran::withoutGlobalScope('lembaga')->where('invoice_id', $invoice->id)->first();
        $bukti->update(['status_verifikasi' => BuktiPembayaran::STATUS_DITOLAK]);
        $calculator->recalculate($invoice);
        $this->assertSame(Invoice::STATUS_BELUM_BAYAR, $invoice->fresh()->status);

        $bukti->update(['status_verifikasi' => BuktiPembayaran::STATUS_DITERIMA]);
        $calculator->recalculate($invoice);

        $jumlah = LedgerEntry::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_PIUTANG_LUNAS)
            ->count();

        $this->assertSame(1, $jumlah, 'Entri piutang_lunas hanya boleh ada satu per invoice.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Grup E — Periode akuntansi
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c1a_e01_periode_asal_terbuka_pembalikan_di_periode_asal(): void
    {
        $this->makeLembaga('Lembaga C.1A-E01');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pembalik);
        $this->assertSame(3, (int) Carbon::parse($pembalik->tanggal)->month, 'Pembalikan harus di periode asal.');
    }

    public function test_c1a_e02_periode_asal_tertutup_pembalikan_di_periode_berjalan(): void
    {
        $this->makeLembaga('Lembaga C.1A-E02');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $this->tutupPeriode(2026, 3);

        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pembalik);
        $this->assertNotSame(3, (int) Carbon::parse($pembalik->tanggal)->month, 'Periode asal tertutup tidak boleh ditulis ulang.');
    }

    public function test_c1a_e03_kedua_periode_tertutup_pembalikan_ditolak(): void
    {
        $this->makeLembaga('Lembaga C.1A-E03');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $statusAwal = $invoice->fresh()->status;

        $this->tutupPeriode(2026, 3);
        $this->tutupPeriode((int) now()->year, (int) now()->month);

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji C.1A-E03');
            $this->fail('Pembalikan pada dua periode tertutup harus ditolak.');
        } catch (PeriodeTutupException $e) {
            $this->assertStringContainsString('sudah ditutup', $e->getMessage());
        }

        $this->assertSame($statusAwal, $invoice->fresh()->status);
        $this->assertSame(0, $this->reversalCount($invoice->id));
    }

    public function test_c1a_e04_data_periode_tertutup_tidak_berubah(): void
    {
        $this->makeLembaga('Lembaga C.1A-E04');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $sebelum = $this->mutasiPeriode(2026, 3);
        $this->tutupPeriode(2026, 3);

        $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $sesudah = $this->mutasiPeriode(2026, 3);

        $this->assertSame($sebelum['debit'], $sesudah['debit']);
        $this->assertSame($sebelum['kredit'], $sesudah['kredit']);
        $this->assertSame($sebelum['baris'], $sesudah['baris'], 'Periode tertutup tidak boleh mendapat baris baru.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Grup F — Invariant yang sudah ada
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c1a_f01_pembuatan_jurnal_tetap_atomik(): void
    {
        $this->makeLembaga('Lembaga C.1A-F01');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji C.1A-F01');

        $tanpaDetail = JurnalUmum::withoutGlobalScope('lembaga')->whereDoesntHave('details')->count();
        $this->assertSame(0, $tanpaDetail, 'Tidak boleh ada jurnal yatim (TC-ACC-020).');
    }

    public function test_c1a_f02_nomor_jurnal_memakai_format_dan_unik(): void
    {
        $this->makeLembaga('Lembaga C.1A-F02');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pembalik);
        $this->assertMatchesRegularExpression(
            '#^[A-Z\-]+/[A-Z0-9]+/\d{4}/\d{2}/\d{4}$#',
            (string) $pembalik->nomor,
            'Nomor jurnal harus memakai format PREFIX/KODE/YYYY/MM/NNNN (TC-ACC-027/028).'
        );

        $duplikat = JurnalUmum::withoutGlobalScope('lembaga')
            ->select('nomor')
            ->groupBy('nomor')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        $this->assertSame(0, $duplikat, 'Nomor jurnal harus unik (TC-ACC-027/028).');
    }

    public function test_c1a_f03_jurnal_pembalik_tetap_seimbang_dan_terhubung_ke_tenantnya(): void
    {
        $this->makeLembaga('Lembaga C.1A-F03');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pembalik);
        $this->assertTrue($pembalik->isBalanced(), 'Jurnal pembalik harus seimbang.');
        $this->assertSame(session('lembaga_id'), $pembalik->lembaga_id);
    }

    public function test_c1a_f04_invoice_superseded_tidak_dipulihkan_oleh_pembayaran(): void
    {
        $this->makeLembaga('Lembaga C.1A-F04');
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, self::TANGGAL_ASAL);

        $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);
        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji C.1A-F04');

        $this->assertSame(Invoice::STATUS_SUPERSEDED, $invoice->fresh()->status);

        // Pembayaran masuk belakangan — status invoice tidak boleh dipulihkan.
        $this->makeBukti($invoice, 5_000_000);

        $status = app(InvoicePaidCalculator::class)->recalculate($invoice);

        $this->assertSame(Invoice::STATUS_SUPERSEDED, $status, 'Invoice superseded tidak boleh kembali menjadi lunas.');
        $this->assertSame(Invoice::STATUS_SUPERSEDED, $invoice->fresh()->status);
    }
}
