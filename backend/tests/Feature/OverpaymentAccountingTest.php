<?php

namespace Tests\Feature;

use App\Models\BuktiPembayaran;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\CustomerCreditCancellationService;
use App\Services\Keuangan\Desimal;
use App\Services\Keuangan\InvoiceArService;
use App\Services\Keuangan\SettlementJournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2B — ACC-12: kelebihan bayar direklasifikasi menjadi kewajiban
 * kredit pelanggan (ADR-14).
 *
 * Yang diuji:
 *
 *   - Kas yang masuk melebihi piutang tercatat **tidak** membuat piutang
 *     negatif: kelebihan direklasifikasi menjadi kewajiban kredit pelanggan
 *     (Dr Piutang Usaha / Cr Kewajiban Kredit Pelanggan).
 *   - Tidak ada pengakuan pendapatan dari kelebihan bayar, dan kas hanya
 *     masuk satu kali.
 *   - Pemetaan akun kewajiban yang hilang → settlement **diblokir**, bukan
 *    _piutang_ dibiarkan negatif.
 *   - Reklasifikasi hanya satu kali per bukti pembayaran, dan kelebihan
 *     berikutnya hanya menambah sebesar kelebihan yang bertambah.
 *   - Pembatalan invoice setelah kelebihan bayar tidak menggandakan
 *     kewajiban pelanggan.
 *
 * @group batch-c2b
 */
class OverpaymentAccountingTest extends TestCase
{
    use AccountingFixtures;
    use CustomerCreditWorkflowFixtures;
    use RefreshDatabase;

    /**
     * Tenant dengan pemetaan akun kewajiban kredit pelanggan.
     */
    private function siapkanTenant(): void
    {
        $this->siapkanTenantC2A('Lembaga Uji C.2B Overpayment');
    }

    /**
     * Invoice terakru dengan jurnal pengakuan pendapatan.
     *
     * @return array{0: Invoice, 1: string} invoice dan id siklus
     */
    private function invoiceTerakru(float $tagihan = 5_000_000): array
    {
        return $this->makeInvoiceTerakru($tagihan, '2026-03-10');
    }

    /**
     * Saldo piutang invoice di buku besar.
     */
    private function saldoPiutangInvoice(Invoice $invoice): string
    {
        $lembagaId = (string) session('lembaga_id');
        $ar = app(InvoiceArService::class);
        $coaPiutangId = $ar->coaPiutangId($lembagaId, $invoice);

        $this->assertNotNull($coaPiutangId, 'Akun piutang invoice harus dapat ditentukan.');

        return $ar->saldoPiutang($lembagaId, $invoice, $coaPiutangId);
    }

    /**
     * Mutasi kewajiban kredit pelanggan milik satu invoice.
     */
    private function mutasiKelebihan(Invoice $invoice): CustomerCreditMutation
    {
        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('tipe', CustomerCreditMutation::TIPE_TERIMA)
            ->where('source_type', CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN)
            ->first();

        $this->assertNotNull($mutasi, 'Harus ada mutasi reklasifikasi kelebihan bayar.');

        return $mutasi;
    }

    // ═══════════════════════════════════════════════════════════════════
    // Reklasifikasi kelebihan bayar
    // ═══════════════════════════════════════════════════════════════════

    public function test_kelebihan_bayar_direklasifikasi_menjadi_kewajiban_kredit_pelanggan(): void
    {
        $this->siapkanTenant();

        [$invoice] = $this->invoiceTerakru(5_000_000);

        // Pelanggan membayar 6.000.000 untuk tagihan 5.000.000.
        $this->makeBukti($invoice, 6_000_000);

        $hasil = app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        $this->assertEmpty($hasil['errors'], 'Settlement tidak boleh ditolak: '.json_encode($hasil['errors']));
        $this->assertCount(1, $hasil['created']);

        // Settlement mencerminkan pergerakan kas yang sebenarnya.
        $settlement = $hasil['created'][0];
        $detailSettlement = $settlement->details()->get()->keyBy('coa_id');

        $this->assertSame(
            '6000000.00',
            (string) $detailSettlement[$this->coaAktif('1102')->id]->debit,
            'Kas masuk harus dicatat utuh sebesar yang diterima.'
        );

        // Reklasifikasi: Dr Piutang Usaha / Cr Kewajiban Kredit Pelanggan.
        $mutasi = $this->mutasiKelebihan($invoice);
        $this->assertSame('1000000.00', (string) $mutasi->nominal);
        $this->assertSame(CustomerCreditMutation::ARAH_TAMBAH, (string) $mutasi->arah);

        $jurnalReklasifikasi = $mutasi->jurnalUmum()->first();
        $this->assertNotNull($jurnalReklasifikasi, 'Mutasi wajib punya jurnal.');

        $detail = $jurnalReklasifikasi->details()->get()->keyBy('coa_id');

        $this->assertSame(
            '1000000.00',
            (string) $detail[$this->coaAktif('1105')->id]->debit,
            'Piutang usaha harus didebit sebesar kelebihan bayar.'
        );
        $this->assertSame(
            '1000000.00',
            (string) $detail[$this->coaAktif('2108')->id]->kredit,
            'Kewajiban kredit pelanggan harus dikredit sebesar kelebihan bayar.'
        );
        $this->assertSame(
            (string) $jurnalReklasifikasi->total_debit,
            (string) $jurnalReklasifikasi->total_kredit,
            'Jurnal reklasifikasi harus seimbang.'
        );
    }

    public function test_piutang_tidak_berakhir_negatif_setelah_kelebihan_bayar(): void
    {
        $this->siapkanTenant();

        [$invoice] = $this->invoiceTerakru(5_000_000);

        $this->makeBukti($invoice, 6_000_000);
        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        $this->assertSame(
            '0.00',
            $this->saldoPiutangInvoice($invoice),
            'Saldo piutang invoice harus nol, bukan negatif.'
        );

        $this->assertSame(
            '0.00',
            $this->glNettoCoa($this->coaAktif('1105')->id),
            'Saldo akun piutang usaha tenant harus nol.'
        );
    }

    public function test_kelebihan_bayar_menambah_kewajiban_pelanggan_yang_bisa_dialokasikan(): void
    {
        $this->siapkanTenant();

        [$invoice] = $this->invoiceTerakru(5_000_000);
        $faskesId = (string) $invoice->siklus->faskes_id;

        $this->makeBukti($invoice, 6_000_000);
        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        $header = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('faskes_id', $faskesId)
            ->first();

        $this->assertNotNull($header, 'Kelebihan bayar harus menjadi kewajiban kredit pelanggan.');
        $this->assertSame(
            '1000000.00',
            (string) $header->saldo,
            'Saldo kewajiban pelanggan harus bertambah sebesar kelebihan bayar.'
        );
    }

    public function test_kelebihan_bayar_tidak_menghasilkan_pengakuan_pendapatan(): void
    {
        $this->siapkanTenant();

        [$invoice] = $this->invoiceTerakru(5_000_000);

        $this->makeBukti($invoice, 6_000_000);
        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        // Pendapatan hanya diakui dari jurnal pengakuan invoice. Akun
        // pendapatan ber saldo normal kredit, jadi netonya negatif.
        $this->assertSame(
            '-5000000.00',
            $this->glNettoCoa($this->coaAktif('4101')->id),
            'Kelebihan bayar tidak boleh menambah pendapatan.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Tidak ada kelebihan
    // ═══════════════════════════════════════════════════════════════════

    public function test_pembayaran_sesuai_tagihan_tidak_membuat_kewajiban_kredit_pelanggan(): void
    {
        $this->siapkanTenant();

        [$invoice] = $this->invoiceTerakru(5_000_000);

        $this->makeBukti($invoice, 5_000_000);
        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        $this->assertSame(
            0,
            CustomerCreditMutation::withoutGlobalScope('lembaga')
                ->where('invoice_id', $invoice->id)
                ->where('source_type', CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN)
                ->count(),
            'Pembayaran yang sesuai tagihan tidak boleh membuat kewajiban kredit pelanggan.'
        );

        $this->assertSame('0.00', $this->saldoPiutangInvoice($invoice));
    }

    // ═══════════════════════════════════════════════════════════════════
    // Fail-closed
    // ═══════════════════════════════════════════════════════════════════

    public function test_tanpa_pemetaan_akun_kewajiban_settlement_diblokir(): void
    {
        // Tenant tanpa pemetaan akun kewajiban kredit pelanggan.
        $this->makeLembaga('Lembaga Uji Tanpa Pemetaan');
        $this->makeStandardCoa();

        [$invoice] = $this->invoiceTerakru(5_000_000);

        $this->makeBukti($invoice, 6_000_000);

        $hasil = app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        $this->assertSame([], $hasil['created'], 'Tanpa akun kewajiban, kas tidak boleh dicatat.');
        $this->assertNotEmpty($hasil['errors'], 'Penolakan harus dilaporkan ke pemanggil.');

        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
                ->count(),
            'Tidak boleh ada jurnal settlement untuk kelebihan yang tidak bisa direklasifikasi.'
        );

        $this->assertSame(
            '5000000.00',
            $this->saldoPiutangInvoice($invoice),
            'Piutang tidak boleh jadi negatif karena kas tidak dicatat.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Idempotensi & kelebihan susulan
    // ═══════════════════════════════════════════════════════════════════

    public function test_reklasifikasi_kelebihan_hanya_satu_kali_per_bukti_pembayaran(): void
    {
        $this->siapkanTenant();

        [$invoice] = $this->invoiceTerakru(5_000_000);

        $this->makeBukti($invoice, 6_000_000);

        $svc = app(SettlementJournalService::class);
        $svc->recordArBankMasuk($invoice, null, null);
        $svc->recordArBankMasuk($invoice, null, null);

        $this->assertSame(
            1,
            CustomerCreditMutation::withoutGlobalScope('lembaga')
                ->where('invoice_id', $invoice->id)
                ->where('source_type', CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN)
                ->count(),
            'Kelebihan bayar tidak boleh direklasifikasi dua kali.'
        );

        $this->assertSame('0.00', $this->saldoPiutangInvoice($invoice));
    }

    public function test_kelebihan_berikutnya_hanya_menambah_kewajiban_sebesar_kelebihannya(): void
    {
        $this->siapkanTenant();

        [$invoice] = $this->invoiceTerakru(5_000_000);

        // Tanggal verifikasi dibedakan supaya urutan pemrosesan settlement
        // pasti: pembayaran lebih dulu dulu.
        $this->makeBukti($invoice, 6_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');
        $this->makeBukti($invoice, 1_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-25');

        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('source_type', CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN)
            ->get();

        $this->assertCount(2, $mutasi, 'Setiap bukti yang kelebihan harus punya reklasifikasi sendiri.');

        $total = Desimal::nol();
        foreach ($mutasi as $m) {
            $total = Desimal::tambah($total, Desimal::dari($m->nominal));
        }

        $this->assertSame(
            '2000000.00',
            $total,
            'Total kewajiban = total kelebihan (7.000.000 − 5.000.000).'
        );

        $this->assertSame(
            '0.00',
            $this->saldoPiutangInvoice($invoice),
            'Saldo piutang harus tetap nol setelah semua kas masuk.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Interaksi dengan pembatalan invoice
    // ═══════════════════════════════════════════════════════════════════

    public function test_pembatalan_setelah_kelebihan_bayar_tidak_menggandakan_kewajiban_pelanggan(): void
    {
        $this->siapkanTenant();

        [$invoice] = $this->invoiceTerakru(5_000_000);

        // Pelanggan membayar 6.000.000 → kelebihan 1.000.000.
        $this->makeBukti($invoice, 6_000_000);
        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        // Invoice dibatalkan: pengakuan pendapatan dibalik.
        app(AccrualJournalService::class)->reversePendapatanInvoice($invoice);

        app(CustomerCreditCancellationService::class)->reclassifyEligibleFunds($invoice);

        $total = Desimal::nol();
        foreach (
            CustomerCreditMutation::withoutGlobalScope('lembaga')
                ->where('invoice_id', $invoice->id)
                ->where('tipe', CustomerCreditMutation::TIPE_TERIMA)
                ->where('arah', CustomerCreditMutation::ARAH_TAMBAH)
                ->get() as $m
        ) {
            $total = Desimal::tambah($total, Desimal::dari($m->nominal));
        }

        $this->assertSame(
            '6000000.00',
            $total,
            'Kewajiban pelanggan tidak boleh melebihi kas yang benar-benar diterima (6.000.000).'
        );

        $this->assertSame(
            '0.00',
            $this->saldoPiutangInvoice($invoice),
            'Saldo piutang invoice yang dibatalkan harus nol.'
        );
    }

    public function test_jumlah_jurnal_settlement_tetap_satu_per_bukti_pembayaran(): void
    {
        $this->siapkanTenant();

        [$invoice] = $this->invoiceTerakru(5_000_000);

        $this->makeBukti($invoice, 6_000_000);
        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        $jurnalSettlement = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
            ->count();

        $this->assertSame(1, $jurnalSettlement, 'Satu penerimaan kas = satu jurnal settlement.');

        // Reklasifikasi punya jurnal sendiri (M-7: setiap mutasi kewajiban
        // kredit pelanggan wajib punya jurnal yang valid).
        $jurnalMutasi = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', 'customer_credit_mutation')
            ->count();

        $this->assertSame(1, $jurnalMutasi);

        $total = DB::table('jurnal_umum')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->selectRaw('COALESCE(SUM(total_debit), 0) AS d, COALESCE(SUM(total_kredit), 0) AS k')
            ->first();

        $this->assertSame(
            Desimal::dari((string) $total->d),
            Desimal::dari((string) $total->k),
            'Seluruh jurnal tenant harus seimbang.'
        );
    }
}
