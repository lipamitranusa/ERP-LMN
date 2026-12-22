<?php

namespace Tests\Feature;

use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditCoaMappingException;
use App\Exceptions\CustomerCreditPostingException;
use App\Exceptions\JurnalAkrualException;
use App\Exceptions\PeriodeTutupException;
use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\Coa;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Models\Faskes;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\PeriodeTutup;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\CustomerCreditCoaResolver;
use App\Services\Keuangan\CustomerCreditPostingService;
use App\Services\Keuangan\CustomerCreditReconciliationService;
use App\Services\Keuangan\Desimal;
use App\Services\Keuangan\InvoiceRevisionClassification;
use App\Services\Keuangan\LedgerService;
use App\Services\Keuangan\SettlementJournalService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Remediation Batch C.1B — akuntansi kewajiban kredit pelanggan.
 *
 * 28 skenario wajib (QA/BATCH_C1B_IMPLEMENTATION_TEST_PLAN.md). Nomor
 * skenario pada nama test mengikuti nomor skenario pada dokumen itu.
 *
 * Skenario yang **belum** diputuskan akuntan (koreksi moneter / ADR-19)
 * diuji sebagai **blokir yang terlihat**, bukan sebagai ekspektasi
 * akuntansi yang dikarang.
 *
 * @group batch-c1b
 */
class RemediationBatchC1BRegressionTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    private const TANGGAL_ASAL = '2026-03-10';

    private string $faskesId = '';

    // ═══════════════════════════════════════════════════════════════════════
    // Helpers
    // ═══════════════════════════════════════════════════════════════════════

    private function accrual(): AccrualJournalService
    {
        return app(AccrualJournalService::class);
    }

    private function settlement(): SettlementJournalService
    {
        return app(SettlementJournalService::class);
    }

    private function posting(): CustomerCreditPostingService
    {
        return app(CustomerCreditPostingService::class);
    }

    private function rekonsiliasi(): CustomerCreditReconciliationService
    {
        return app(CustomerCreditReconciliationService::class);
    }

    private function coa(string $kode): Coa
    {
        return Coa::withoutGlobalScope('lembaga')
            ->where('kode', $kode)
            ->where('lembaga_id', session('lembaga_id'))
            ->firstOrFail();
    }

    /**
     * Tenant uji + akun kendali kewajiban kredit pelanggan + pemetaannya.
     */
    private function siapkanLembaga(): Lembaga
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();
        $this->makeKewajibanKreditPelanggan($lembaga);

        return $lembaga;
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
        $rec->catatan = 'Uji C.1B periode tertutup';
        $rec->ditutup_oleh = self::USER_ID;
        $rec->ditutup_pada = '2026-04-01 10:00:00';
        $rec->save();
    }

    /**
     * Invoice terakru, dan (opsional) sudah dibayar dengan jurnal
     * settlement yang benar-benar terposting.
     *
     * @return array{0: Invoice, 1: string} invoice dan id siklus
     */
    private function invoiceTerakru(
        float $tagihan = 5_000_000,
        ?float $bayar = null,
        string $tanggal = self::TANGGAL_ASAL,
    ): array {
        $faskes = $this->makeFaskes();
        $this->faskesId = $faskes->id;

        $siklus = $this->makeSiklus($faskes);
        $invoice = $this->makeInvoice($siklus, $tagihan, $tanggal);

        $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);

        if ($bayar !== null && $bayar > 0) {
            $this->makeBukti($invoice, $bayar, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');

            $hasilSettlement = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

            $this->assertSame(
                [],
                $hasilSettlement['errors'],
                'Jurnal settlement harus berhasil dibuat pada fixture ini.'
            );
        }

        return [$invoice, (string) $siklus->id];
    }

    /**
     * Posting mutasi kewajiban kredit secara langsung — dipakai untuk
     * menguji idempotensi dan presisi tanpa lewat alur pembatalan.
     *
     * @param  array<string, string>  $ubah
     * @return array{mutasi: CustomerCreditMutation, jurnal: JurnalUmum|null, dibuat: bool}
     */
    private function postingKredit(
        string $nominal,
        string $kunci,
        string $sourceId,
        array $ubah = [],
    ): array {
        $kewajiban = $this->coa('2108');

        return $this->posting()->posting(
            lembagaId: (string) session('lembaga_id'),
            tipe: $ubah['tipe'] ?? CustomerCreditMutation::TIPE_TERIMA,
            arah: $ubah['arah'] ?? CustomerCreditMutation::ARAH_TAMBAH,
            nominal: $nominal,
            idempotencyKey: $kunci,
            sourceType: $ubah['source_type'] ?? CustomerCreditMutation::SOURCE_SETTLEMENT,
            sourceId: $sourceId,
            barisJurnal: [
                [
                    'coa_id' => $this->coa('1105')->id,
                    'debit' => $nominal,
                    'kredit' => Desimal::nol(),
                    'keterangan' => 'Piutang usaha',
                ],
                [
                    'coa_id' => $kewajiban->id,
                    'debit' => Desimal::nol(),
                    'kredit' => $nominal,
                    'keterangan' => 'Kewajiban kredit pelanggan',
                ],
            ],
            faskesId: $this->faskesId !== '' ? $this->faskesId : null,
            invoiceId: $sourceId,
            userId: self::USER_ID,
        );
    }

    private function jumlahMutasi(): int
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')->count();
    }

    private function jumlahJurnalCustomerCredit(): int
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', CustomerCreditPostingService::REF_TYPE_JURNAL)
            ->count();
    }

    private function totalSaldoKewajiban(): float
    {
        return $this->glSaldoNormal($this->coa('2108')->id);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 01 — pembatalan invoice yang belum dibayar
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_01_pembatalan_invoice_belum_dibayar_tidak_membuat_kredit_pelanggan(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, null);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            0.01,
            'Piutang harus kembali nol setelah pembatalan.'
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('4101')->id),
            0.01,
            'Pendapatan yang dibatalkan tidak boleh tetap diakui.'
        );
        $this->assertSame(
            0,
            $this->jumlahMutasi(),
            'Invoice yang belum dibayar tidak boleh menghasilkan kredit pelanggan.'
        );
        $this->assertSame(
            0,
            CustomerCredit::withoutGlobalScope('lembaga')->count(),
            'Header kewajiban kredit pelanggan tidak boleh dibuat tanpa dana masuk.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 02 — pembatalan invoice yang sebagian dibayar
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_02_pembatalan_invoice_sebagian_dibayar_mereklassifikasikan_sisa_kas(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 2_000_000);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            0.01,
            'Piutang harus kembali nol setelah pembatalan.'
        );
        $this->assertEqualsWithDelta(
            2_000_000.0,
            $this->totalSaldoKewajiban(),
            0.01,
            'Kewajiban kredit pelanggan harus sebesar kas yang benar-benar diterima.'
        );
        $this->assertEqualsWithDelta(
            2_000_000.0,
            $this->glNetto($this->coa('1102')->id),
            0.01,
            'Kas yang diterima tidak boleh berubah karena pembatalan.'
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('4101')->id),
            0.01,
            'Pendapatan harus dibalik penuh.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 03 — pembatalan invoice yang lunas dibayar
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_03_pembatalan_invoice_lunas_dibayar_menghasilkan_kewajiban_penuh(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $this->assertEqualsWithDelta(0.0, $this->glNetto($this->coa('1105')->id), 0.01);
        $this->assertEqualsWithDelta(5_000_000.0, $this->totalSaldoKewajiban(), 0.01);
        $this->assertEqualsWithDelta(5_000_000.0, $this->glNetto($this->coa('1102')->id), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->glNetto($this->coa('4101')->id), 0.01);
        $this->assertSame(1, $this->jumlahMutasi());
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 04 — pembatalan berulang yang sama
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_04_pembatalan_berulang_tidak_menggandakan_mutasi_maupun_jurnal(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $ledger = app(LedgerService::class);
        $pertama = $ledger->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');
        $kedua = $ledger->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $this->assertSame(1, $this->jumlahMutasi(), 'Mutasi tidak boleh digandakan oleh pembatalan berulang.');
        $this->assertSame(
            1,
            $this->jumlahJurnalCustomerCredit(),
            'Jurnal kewajiban kredit pelanggan tidak boleh digandakan.'
        );
        $this->assertSame(
            $pertama['adjustment_entry']->id,
            $kedua['adjustment_entry']->id,
            'Pembatalan berulang harus mengembalikan entri penyesuaian yang sama.'
        );
        $this->assertEqualsWithDelta(5_000_000.0, $this->totalSaldoKewajiban(), 0.01);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 05 — peristiwa sama dengan payload keuangan berbeda
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_05_peristiwa_sama_dengan_payload_berbeda_ditolak(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $pertama = $this->postingKredit('1000.00', 'cc:uji:bentrok', (string) $invoice->id);

        $this->assertTrue($pertama['dibuat']);

        $penolakan = null;

        try {
            $this->postingKredit('2000.00', 'cc:uji:bentrok', (string) $invoice->id);
        } catch (CustomerCreditPostingException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull(
            $penolakan,
            'Peristiwa yang sama dengan nominal berbeda harus ditolak.'
        );
        $this->assertStringContainsString('payload keuangan yang berbeda', $penolakan);
        $this->assertSame(1, $this->jumlahMutasi(), 'Penolakan tidak boleh meninggalkan mutasi kedua.');
        $this->assertSame(1, $this->jumlahJurnalCustomerCredit());
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 06 — nominal pembayaran berbeda dari nominal invoice
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_06_kas_masuk_lebih_besar_dari_invoice_menjadikan_kredit_sesuai_kas_diterima(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 7_000_000);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            0.01,
            'Piutang harus kembali nol walaupun kas masuk melebihi tagihan.'
        );
        $this->assertEqualsWithDelta(
            7_000_000.0,
            $this->totalSaldoKewajiban(),
            0.01,
            'Kewajiban kredit pelanggan harus sebesar kas yang benar-benar diterima, bukan sebesar tagihan.'
        );
        $this->assertEqualsWithDelta(
            7_000_000.0,
            $this->glNetto($this->coa('1102')->id),
            0.01,
            'Kas yang diterima tidak boleh ikut berkurang.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 07 — settlement belum pernah diposting
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_07_settlement_belum_diposting_tidak_membuat_kredit_pelanggan(): void
    {
        $this->siapkanLembaga();

        $faskes = $this->makeFaskes();
        $this->faskesId = $faskes->id;
        $siklus = $this->makeSiklus($faskes);
        $invoice = $this->makeInvoice($siklus, 5_000_000, self::TANGGAL_ASAL);

        $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);

        // Bukti ada dan sudah diterima, tapi jurnal settlement belum dibuat.
        $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $this->assertSame(
            0,
            $this->jumlahMutasi(),
            'Status pembayaran saja tidak boleh menjadi sumber kredit pelanggan.'
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            0.01,
            'Piutang harus tetap nol karena pengakuan dan pembalikannya saling meniadakan.'
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->totalSaldoKewajiban(),
            0.01,
            'Tidak ada dana masuk, jadi tidak ada kewajiban kredit pelanggan.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 08 — dana pelanggan sudah pernah direklasifikasi
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_08_dana_yang_sudah_direklasifikasi_tidak_direklasifikasi_lagi(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $mutasiPertama = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->first();

        $this->assertNotNull($mutasiPertama);

        // Percobaan kedua dengan kunci idempotensi yang sama.
        $ulang = $this->postingKredit('5000000.00', 'cc:terima:settlement:'.$invoice->id, (string) $invoice->id);

        $this->assertFalse(
            $ulang['dibuat'],
            'Peristiwa yang sama tidak boleh membuat mutasi kedua.'
        );
        $this->assertSame(
            $mutasiPertama->id,
            $ulang['mutasi']->id,
            'Peristiwa yang sama harus mengembalikan mutasi yang sudah ada.'
        );
        $this->assertSame(1, $this->jumlahMutasi());
        $this->assertSame(1, $this->jumlahJurnalCustomerCredit());
        $this->assertEqualsWithDelta(5_000_000.0, $this->totalSaldoKewajiban(), 0.01);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 09 — refund sebelumnya tanpa jejak akuntansi
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_09_refund_tanpa_jejak_akuntansi_memblokir_reklasifikasi(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        // Refund tercatat pada subledger, tanpa jurnal buku besar (ACC-05).
        LedgerEntry::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $invoice->siklus_id,
            'invoice_id' => $invoice->id,
            'konfigurasi_pajak_id' => null,
            'tipe' => LedgerEntry::TIPE_REFUND,
            'nominal_bruto' => 1_000_000,
            'potongan_ppn' => 0,
            'potongan_pph' => 0,
            'nominal_neto' => -1_000_000,
            'created_at' => now(),
        ]);

        $penolakan = null;

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');
        } catch (CustomerCreditBlockedException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull(
            $penolakan,
            'Refund tanpa jejak jurnal harus memblokir reklasifikasi, bukan dikira-kira.'
        );
        $this->assertStringContainsString('tidak punya jejak jurnal buku besar', $penolakan);
        $this->assertSame(0, $this->jumlahMutasi(), 'Operasi yang diblokir tidak boleh meninggalkan mutasi.');
        $this->assertEqualsWithDelta(
            0.0,
            $this->totalSaldoKewajiban(),
            0.01,
            'Tidak boleh ada kewajiban kredit pelanggan dari skenario yang diblokir.'
        );
        $this->assertNotSame(
            Invoice::STATUS_SUPERSEDED,
            $invoice->fresh()->status,
            'Invoice tidak boleh ditandai superseded bila pembatalannya ditolak.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 10 — jurnal akrual asli hilang
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_10_jurnal_akrual_asli_hilang_menolak_pembatalan(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        // Jurnal akrual hilang setelah pengakuan pernah dibukukan (ADR-06).
        $akrual = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->first();

        $this->assertNotNull($akrual);

        DB::table('jurnal_umum_detail')->where('jurnal_umum_id', $akrual->id)->delete();
        DB::table('jurnal_umum')->where('id', $akrual->id)->delete();

        $penolakan = null;

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');
        } catch (JurnalAkrualException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull(
            $penolakan,
            'Pengakuan yang pernah dibukukan tetapi jurnalnya hilang harus menolak pembatalan.'
        );
        $this->assertSame(0, $this->jumlahMutasi());
        $this->assertNotSame(
            Invoice::STATUS_SUPERSEDED,
            $invoice->fresh()->status,
            'Invoice tidak boleh ditandai superseded bila pembalikannya ditolak.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 11 — jurnal akrual asli tidak valid (tanpa detail)
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_11_jurnal_akrual_asli_tanpa_detail_menolak_pembatalan(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $akrual = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->first();

        $this->assertNotNull($akrual);

        DB::table('jurnal_umum_detail')->where('jurnal_umum_id', $akrual->id)->delete();

        $penolakan = null;

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');
        } catch (JurnalAkrualException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull($penolakan, 'Jurnal akrual tanpa baris detail harus menolak pembatalan.');
        $this->assertStringContainsString('baris detail', $penolakan);
        $this->assertSame(0, $this->jumlahMutasi());
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 12 — pelanggan milik tenant lain
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_12_header_pelanggan_tenant_lain_tidak_dipakai(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        // Header milik tenant lain untuk pelanggan yang sama.
        $tenantLain = (string) Str::uuid();
        DB::table('lembaga')->insert(['id' => $tenantLain, 'nama' => 'Lembaga Lain']);

        $headerLain = (string) Str::uuid();
        DB::table('customer_credit')->insert([
            'id' => $headerLain,
            'lembaga_id' => $tenantLain,
            'faskes_id' => $this->faskesId,
            'no_referensi' => null,
            'kode_pajak' => null,
            'nama_pelanggan' => 'Pelanggan Tenant Lain',
            'saldo' => '999.00',
            'status' => 'aktif',
        ]);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $header = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', session('lembaga_id'))
            ->where('faskes_id', $this->faskesId)
            ->first();

        $this->assertNotNull($header, 'Header untuk tenant aktif harus dibuat.');
        $this->assertEqualsWithDelta(
            5_000_000.0,
            (float) $header->saldo,
            0.01,
            'Saldo tenant aktif harus terisi dari mutasinya sendiri.'
        );

        $saldoLain = DB::table('customer_credit')->where('id', $headerLain)->value('saldo');

        $this->assertEqualsWithDelta(
            999.0,
            (float) $saldoLain,
            0.01,
            'Header milik tenant lain tidak boleh tersentuh.'
        );

        DB::table('customer_credit')->where('id', $headerLain)->delete();
        DB::table('lembaga')->where('id', $tenantLain)->delete();
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 13 — jurnal milik tenant lain
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_13_jurnal_mutasi_lintas_tenant_tercatat_sebagai_temuan(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        // Jurnal tenant lain disisipkan pada mutasi yang sama.
        $tenantLain = (string) Str::uuid();
        DB::table('lembaga')->insert(['id' => $tenantLain, 'nama' => 'Lembaga Lain']);

        $jurnalLain = (string) Str::uuid();
        DB::table('jurnal_umum')->insert([
            'id' => $jurnalLain,
            'nomor' => 'JU/LINTAS/2026/03/0001',
            'tanggal' => '2026-03-10',
            'keterangan' => 'Jurnal tenant lain',
            'ref_type' => null,
            'ref_id' => null,
            'total_debit' => '1.00',
            'total_kredit' => '1.00',
            'lembaga_id' => $tenantLain,
        ]);

        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')->first();
        $jurnalAsli = $mutasi->jurnal_umum_id;
        DB::table('customer_credit_mutation')->where('id', $mutasi->id)
            ->update(['jurnal_umum_id' => $jurnalLain]);

        $hasil = $this->rekonsiliasi()->tenant((string) session('lembaga_id'));

        $kodeTemuan = array_column($hasil['temuan'], 'kode');

        $this->assertContains(
            'JURNAL_LINTAS_TENANT',
            $kodeTemuan,
            'Rekonsiliasi harus melaporkan jurnal lintas tenant.'
        );

        // Pulihkan referensi mutasi sebelum jurnal dihapus (FK RESTRICT).
        DB::table('customer_credit_mutation')->where('id', $mutasi->id)
            ->update(['jurnal_umum_id' => $jurnalAsli]);

        DB::table('jurnal_umum')->where('id', $jurnalLain)->delete();
        DB::table('lembaga')->where('id', $tenantLain)->delete();
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 14 — akun kewajiban kendali tidak valid
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_14_akun_kendali_tidak_aktif_menolak_reklasifikasi(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        DB::table('coa')->where('id', $this->coa('2108')->id)->update(['is_aktif' => false]);

        $penolakan = null;

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');
        } catch (CustomerCreditCoaMappingException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull($penolakan, 'Akun kendali yang tidak aktif harus menolak reklasifikasi.');
        $this->assertStringContainsString('tidak aktif', $penolakan);
        $this->assertSame(0, $this->jumlahMutasi());
        $this->assertNotSame(
            Invoice::STATUS_SUPERSEDED,
            $invoice->fresh()->status,
            'Pembatalan harus gagal utuh bila pemetaan akun tidak valid.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 15 — pemetaan akun kendali tidak ada
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_15_tanpa_pemetaan_akun_kendali_reklasifikasi_ditolak(): void
    {
        $lembaga = $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $lembaga->forceFill(['customer_credit_liability_coa_id' => null])->save();

        $penolakan = null;

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');
        } catch (CustomerCreditCoaMappingException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull($penolakan, 'Pemetaan yang hilang harus menolak reklasifikasi.');
        $this->assertStringContainsString('belum dipetakan', $penolakan);
        $this->assertSame(0, $this->jumlahMutasi());
        $this->assertNotSame(
            Invoice::STATUS_SUPERSEDED,
            $invoice->fresh()->status,
            'Pembatalan harus gagal utuh bila pemetaan akun hilang.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 16 — revisi administratif tanpa perubahan keuangan
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_16_revisi_administratif_tidak_membuat_jurnal_tidak_saja(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $jurnalSebelum = JurnalUmum::withoutGlobalScope('lembaga')->count();

        $penolakan = null;

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded(
                invoice: $invoice,
                alasan: 'Koreksi nomor dokumen',
                pksRevisiId: null,
                klasifikasi: InvoiceRevisionClassification::ADMINISTRATIF,
            );
        } catch (CustomerCreditBlockedException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull($penolakan, 'Revisi administratif tidak boleh lewat jalur pembatalan invoice.');
        $this->assertSame(
            $jurnalSebelum,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Revisi administratif tidak boleh membuat jurnal.'
        );
        $this->assertSame(0, $this->jumlahMutasi());
        $this->assertNotSame(
            Invoice::STATUS_SUPERSEDED,
            $invoice->fresh()->status,
            'Revisi administratif tidak boleh men-supersede invoice.'
        );
        $this->assertEqualsWithDelta(
            -5_000_000.0,
            $this->glNetto($this->coa('4101')->id),
            0.01,
            'Pendapatan yang sudah diakui tidak boleh berubah pada revisi administratif.'
        );
    }

    public function test_skenario_16_revisi_administratif_lewat_api_tidak_mengubah_kewajiban_ekonomi(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = AkunPengguna::where('email', 'admin@lembaga.local')->firstOrFail();
        session(['lembaga_id' => $user->lembaga_id]);

        $faskes = Faskes::withoutGlobalScope('lembaga')->firstOrFail();
        $siklus = $this->makeSiklus($faskes, $user->lembaga_id);
        $invoice = $this->makeInvoice($siklus, 5_000_000, self::TANGGAL_ASAL);

        $jurnalSebelum = JurnalUmum::withoutGlobalScope('lembaga')->count();

        $res = $this->actingAs($user, 'sanctum')
            ->postJson("/api/kontrak/{$invoice->pks_id}/revisi", [
                'alasan' => 'Koreksi nomor dokumen',
                'klasifikasi' => InvoiceRevisionClassification::ADMINISTRATIF,
                'bukti_klasifikasi' => 'Dokumen koreksi nomor PSG',
            ]);

        $res->assertOk();
        $res->assertJsonPath('adjustment_entry', null);

        $this->assertSame(
            $jurnalSebelum,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Revisi administratif tidak boleh membuat jurnal keuangan.'
        );
        $this->assertSame(
            0,
            CustomerCreditMutation::withoutGlobalScope('lembaga')->count(),
            'Revisi administratif tidak boleh membuat mutasi kewajiban kredit pelanggan.'
        );
        $this->assertNotSame(
            Invoice::STATUS_SUPERSEDED,
            $invoice->fresh()->status,
            'Invoice tetap aktif pada revisi administratif.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 17 — koreksi moneter (belum diputuskan akuntan → diblokir)
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_17_koreksi_moneter_diblokir_sampai_kebijakan_akuntan_disetujui(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $jurnalSebelum = JurnalUmum::withoutGlobalScope('lembaga')->count();

        $penolakan = null;

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded(
                invoice: $invoice,
                alasan: 'Perubahan tarif',
                pksRevisiId: null,
                klasifikasi: InvoiceRevisionClassification::MONETARI,
            );
        } catch (CustomerCreditBlockedException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull(
            $penolakan,
            'Koreksi moneter harus diblokir sampai akuntan menyetujui kebijakannya.'
        );
        $this->assertStringContainsString('ADR-19', $penolakan);
        $this->assertSame(
            $jurnalSebelum,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Koreksi moneter yang diblokir tidak boleh membuat jurnal.'
        );
        $this->assertSame(0, $this->jumlahMutasi());
        $this->assertNotSame(
            Invoice::STATUS_SUPERSEDED,
            $invoice->fresh()->status,
            'Invoice tidak boleh berubah status bila koreksi moneter ditolak.'
        );
    }

    public function test_skenario_17_koreksi_moneter_lewat_api_ditolak_tanpa_perubahan_keuangan(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = AkunPengguna::where('email', 'admin@lembaga.local')->firstOrFail();
        session(['lembaga_id' => $user->lembaga_id]);

        $faskes = Faskes::withoutGlobalScope('lembaga')->firstOrFail();
        $siklus = $this->makeSiklus($faskes, $user->lembaga_id);
        $invoice = $this->makeInvoice($siklus, 5_000_000, self::TANGGAL_ASAL);

        $jurnalSebelum = JurnalUmum::withoutGlobalScope('lembaga')->count();

        $res = $this->actingAs($user, 'sanctum')
            ->postJson("/api/kontrak/{$invoice->pks_id}/revisi", [
                'alasan' => 'Perubahan tarif',
                'klasifikasi' => InvoiceRevisionClassification::MONETARI,
                'bukti_klasifikasi' => 'Surat permintaan perubahan tarif',
            ]);

        $res->assertStatus(422);
        $res->assertJsonPath('klasifikasi', InvoiceRevisionClassification::MONETARI);

        $this->assertSame(
            $jurnalSebelum,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Koreksi moneter yang ditolak tidak boleh membuat jurnal keuangan.'
        );
        $this->assertSame(
            0,
            CustomerCreditMutation::withoutGlobalScope('lembaga')->count(),
            'Koreksi moneter yang ditolak tidak boleh membuat mutasi.'
        );
        $this->assertNotSame(
            Invoice::STATUS_SUPERSEDED,
            $invoice->fresh()->status,
            'Invoice tidak boleh berubah status bila koreksi moneter ditolak.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 18 — proteksi periode tertutup
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_18_posting_pada_periode_tertutup_ditolak(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $this->tutupPeriode((int) now()->year, (int) now()->month);

        $penolakan = null;

        try {
            $this->postingKredit('1000.00', 'cc:uji:periode-tertutup', (string) $invoice->id);
        } catch (PeriodeTutupException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull($penolakan, 'Posting pada periode tertutup harus ditolak.');
        $this->assertStringContainsString('sudah ditutup', $penolakan);
        $this->assertSame(0, $this->jumlahMutasi());
        $this->assertSame(0, $this->jumlahJurnalCustomerCredit());
        $this->assertSame(
            0,
            CustomerCredit::withoutGlobalScope('lembaga')->count(),
            'Header saldo pelanggan yang gagal dibuat tidak boleh tersisa.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 19 — kegagalan sebagian: semua catatan keuangan dan operasional
    //      harus kembali
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_19_kegagalan_di_tengah_membatalkan_seluruh_catatan(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $jurnalSebelum = JurnalUmum::withoutGlobalScope('lembaga')->count();

        CustomerCreditMutation::creating(function (): void {
            throw new RuntimeException('Kegagalan injeksi saat pembuatan mutasi.');
        });

        try {
            $penolakan = null;

            try {
                app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');
            } catch (RuntimeException $e) {
                $penolakan = $e->getMessage();
            }

            $this->assertNotNull($penolakan, 'Kegagalan injeksi harus sampai ke pemanggil.');
            $this->assertStringContainsString('Kegagalan injeksi', $penolakan);

            $this->assertSame(
                0,
                $this->jumlahMutasi(),
                'Mutasi yang gagal dibuat tidak boleh tersisa.'
            );
            $this->assertSame(
                0,
                $this->jumlahJurnalCustomerCredit(),
                'Jurnal yang sudah dibuat harus ikut kembali.'
            );
            $this->assertSame(
                $jurnalSebelum,
                JurnalUmum::withoutGlobalScope('lembaga')->count(),
                'Jurnal pembalik pun harus ikut kembali — tidak boleh ada efek separuh.'
            );
            $this->assertSame(
                0,
                CustomerCredit::withoutGlobalScope('lembaga')->count(),
                'Header saldo pelanggan tidak boleh tersisa.'
            );
            $this->assertNotSame(
                Invoice::STATUS_SUPERSEDED,
                $invoice->fresh()->status,
                'Status invoice tidak boleh berubah bila operasi gagal.'
            );
        } finally {
            CustomerCreditMutation::flushEventListeners();
            CustomerCreditMutation::clearBootedModels();
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 20 — pembatalan dan settlement yang saling berebut
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_20_settlement_dan_pembatalan_yang_saling_berebut_tidak_menggandakan_kredit(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, null);

        // Settlement dan pembatalan dijalankan dalam satu transaksi sehingga
        // keduanya melihat keadaan yang sama — meniru jendela balapan yang
        // dicegah oleh kunci baris dan unique index idempotensi.
        DB::transaction(function () use ($invoice): void {
            $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');
            $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');
        });

        $this->assertSame(
            1,
            $this->jumlahMutasi(),
            'Pembatalan yang sama tidak boleh membuat mutasi kedua.'
        );
        $this->assertSame(1, $this->jumlahJurnalCustomerCredit());
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            0.01,
            'Piutang harus tetap nol setelah settlement dan pembatalan bertabrakan.'
        );
        $this->assertEqualsWithDelta(
            5_000_000.0,
            $this->totalSaldoKewajiban(),
            0.01,
            'Kredit pelanggan harus tetap sebesar kas yang diterima.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 21 — pembuatan header saldo pelanggan secara bersamaan
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_21_header_saldo_pelanggan_tidak_bisa_terbuat_ganda(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $pertama = $this->postingKredit('1000.00', 'cc:uji:header-1', (string) $invoice->id);
        $kedua = $this->postingKredit('2000.00', 'cc:uji:header-2', (string) $invoice->id);

        $this->assertTrue($pertama['dibuat']);
        $this->assertTrue($kedua['dibuat']);

        $this->assertSame(
            1,
            CustomerCredit::withoutGlobalScope('lembaga')
                ->where('faskes_id', $this->faskesId)
                ->count(),
            'Satu pelanggan hanya boleh punya satu header saldo per tenant.'
        );

        // Insert langsung dengan pasangan tenant + pelanggan yang sama harus
        // ditolak oleh unique index.
        $penolakan = null;

        try {
            DB::table('customer_credit')->insert([
                'id' => (string) Str::uuid(),
                'lembaga_id' => session('lembaga_id'),
                'faskes_id' => $this->faskesId,
                'saldo' => '0.00',
                'status' => 'aktif',
            ]);
        } catch (QueryException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull($penolakan, 'Header ganda harus ditolak oleh constraint database.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 22 — presisi eksak dan overflow
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_22_presisi_lebih_dari_dua_desimal_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Desimal::dari('1.005');
    }

    public function test_skenario_22_float_ditolak_pada_perhitungan_uang(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Desimal::dari(1.005);
    }

    public function test_skenario_22_nilai_di_luar_rentang_kolom_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Desimal::dari('10000000000000.00');
    }

    public function test_skenario_22_nominal_negatif_ditolak(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $penolakan = null;

        try {
            $this->postingKredit('-100.00', 'cc:uji:negatif', (string) $invoice->id);
        } catch (CustomerCreditPostingException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull($penolakan, 'Nominal negatif harus ditolak.');
        $this->assertSame(0, $this->jumlahMutasi());
    }

    public function test_skenario_22_satu_sen_tersimpan_exak(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $hasil = $this->postingKredit('0.01', 'cc:uji:satu-sen', (string) $invoice->id);

        $this->assertSame('0.01', (string) $hasil['mutasi']->nominal);

        $detail = DB::table('jurnal_umum_detail')
            ->where('jurnal_umum_id', $hasil['jurnal']->id)
            ->where('debit', '>', 0)
            ->first();

        $this->assertNotNull($detail);
        $this->assertSame('0.01', (string) $detail->debit);

        $header = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('faskes_id', $this->faskesId)
            ->first();

        $this->assertSame('0.01', (string) $header->saldo);
    }

    public function test_skenario_22_penjumlahan_melewati_batas_kolom_ditolak_saat_disimpan(): void
    {
        $total = Desimal::tambah('9999999999999.99', '0.01');

        $this->assertSame(
            '10000000000000.00',
            $total,
            'Penjumlahan harus eksak — tidak boleh dibulatkan atau terpotong.'
        );

        $this->expectException(InvalidArgumentException::class);

        Desimal::dari($total);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 23 — rekonsiliasi level pelanggan
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_23_rekonsiliasi_pelanggan_cocok_dengan_jumlah_mutasi(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $hasil = $this->rekonsiliasi()->tenant((string) session('lembaga_id'));

        $this->assertNotEmpty($hasil['pelanggan'], 'Pelanggan harus muncul pada hasil rekonsiliasi.');
        $this->assertTrue($hasil['pelanggan'][0]['cocok'], 'Saldo pelanggan harus cocok dengan jumlah mutasi.');
        $this->assertSame(
            '5000000.00',
            $hasil['pelanggan'][0]['saldo_mutasi'],
            'Jumlah mutasi bertanda harus sama dengan saldo tercatat.'
        );
        $this->assertSame(0, $hasil['ringkasan']['jumlah_temuan']);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 24 — rekonsiliasi level tenant (GL vs subledger)
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_24_rekonsiliasi_tenant_cocok_antara_gl_dan_subledger(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $hasil = $this->rekonsiliasi()->tenant((string) session('lembaga_id'));

        $this->assertTrue(
            $hasil['tenant']['cocok'],
            'Saldo akun kendali harus sama dengan jumlah saldo pelanggan. Selisih: '
            .$hasil['tenant']['selisih']
        );
        $this->assertSame('5000000.00', $hasil['tenant']['saldo_gl_kendali']);
        $this->assertSame('5000000.00', $hasil['tenant']['sum_saldo_pelanggan']);
    }

    public function test_skenario_24_rekonsiliasi_melaporkan_selisih_tanpa_menimpanya(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        // Selisih sengaja dibuat di buku besar.
        DB::table('jurnal_umum_detail')
            ->where('coa_id', $this->coa('2108')->id)
            ->update(['kredit' => '4000000.00']);

        $saldoSebelum = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('faskes_id', $this->faskesId)
            ->value('saldo');

        $hasil = $this->rekonsiliasi()->tenant((string) session('lembaga_id'));

        $this->assertFalse($hasil['tenant']['cocok'], 'Selisih GL dan subledger harus dilaporkan.');
        $this->assertSame('1000000.00', $hasil['tenant']['selisih']);

        $saldoSesudah = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('faskes_id', $this->faskesId)
            ->value('saldo');

        $this->assertSame(
            (string) $saldoSebelum,
            (string) $saldoSesudah,
            'Rekonsiliasi tidak boleh menimpa saldo pelanggan.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 25 — rekonsiliasi historis per cut-off
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_25_rekonsiliasi_historis_memakai_tanggal_akuntansi(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        // Mutasi dengan tanggal akuntansi pada masa lalu.
        $hasil = $this->posting()->posting(
            lembagaId: (string) session('lembaga_id'),
            tipe: CustomerCreditMutation::TIPE_TERIMA,
            arah: CustomerCreditMutation::ARAH_TAMBAH,
            nominal: '1000.00',
            idempotencyKey: 'cc:uji:historis',
            sourceType: CustomerCreditMutation::SOURCE_SETTLEMENT,
            sourceId: (string) $invoice->id,
            barisJurnal: [
                ['coa_id' => $this->coa('1105')->id, 'debit' => '1000.00', 'kredit' => Desimal::nol()],
                ['coa_id' => $this->coa('2108')->id, 'debit' => Desimal::nol(), 'kredit' => '1000.00'],
            ],
            faskesId: $this->faskesId,
            invoiceId: (string) $invoice->id,
            userId: self::USER_ID,
            tanggal: Carbon::parse('2026-01-15'),
        );

        $this->assertSame(
            '2026-01-15',
            Carbon::parse((string) $hasil['jurnal']->tanggal)->toDateString()
        );

        // Cut-off setelah tanggal akuntansi mutasi → mutasi ikut terhitung.
        $sesudah = $this->rekonsiliasi()->tenant(
            (string) session('lembaga_id'),
            Carbon::parse('2026-02-28'),
        );

        $this->assertSame('1000.00', $sesudah['pelanggan'][0]['saldo_mutasi']);

        // Cut-off sebelum tanggal akuntansi mutasi → mutasi belum ada.
        $sebelum = $this->rekonsiliasi()->tenant(
            (string) session('lembaga_id'),
            Carbon::parse('2025-12-31'),
        );

        $this->assertSame('0.00', $sebelum['pelanggan'][0]['saldo_mutasi']);
        $this->assertSame(
            0,
            $sebelum['pelanggan'][0]['jumlah_mutasi'],
            'Mutasi dengan tanggal akuntansi setelah cut-off tidak boleh dihitung.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 26 — kas tidak boleh diakui dua kali
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_26_pembatalan_tidak_mengakui_kas_lagi(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        $jurnalSettlementSebelum = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
            ->count();

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $this->assertSame(
            $jurnalSettlementSebelum,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
                ->count(),
            'Pembatalan tidak boleh membuat jurnal settlement baru.'
        );
        $this->assertEqualsWithDelta(
            5_000_000.0,
            $this->glNetto($this->coa('1102')->id),
            0.01,
            'Kas hanya boleh diposting sekali.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 27 — tidak ada pengembalian dana otomatis
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_27_tidak_ada_pengembalian_dana_otomatis(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $this->assertSame(
            0,
            LedgerEntry::withoutGlobalScope('lembaga')
                ->where('tipe', LedgerEntry::TIPE_REFUND)
                ->count(),
            'Pembatalan tidak boleh membuat pengembalian dana otomatis.'
        );
        $this->assertEqualsWithDelta(
            5_000_000.0,
            $this->glNetto($this->coa('1102')->id),
            0.01,
            'Kas tidak boleh keluar karena pengembalian otomatis.'
        );
        $this->assertEqualsWithDelta(
            5_000_000.0,
            $this->totalSaldoKewajiban(),
            0.01,
            'Dana tetap tersimpan sebagai kewajiban kredit pelanggan sampai ada permintaan pengembalian.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 28 — tidak ada alokasi otomatis ke invoice lain
    // ═══════════════════════════════════════════════════════════════════════

    public function test_skenario_28_tidak_ada_alokasi_otomatis_ke_invoice_lain(): void
    {
        $this->siapkanLembaga();

        [$invoice] = $this->invoiceTerakru(5_000_000, 5_000_000);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $this->assertSame(
            0,
            CustomerCreditReservation::withoutGlobalScope('lembaga')->count(),
            'Pembatalan tidak boleh membuat reservasi alokasi otomatis.'
        );
        $this->assertEqualsWithDelta(
            5_000_000.0,
            $this->totalSaldoKewajiban(),
            0.01,
            'Saldo kredit pelanggan tidak boleh dialokasikan otomatis ke invoice lain.'
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            0.01,
            'Tidak ada piutang invoice lain yang boleh dikreditkan otomatis.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Resolver akun kendali — fail-closed
    // ═══════════════════════════════════════════════════════════════════════

    public function test_resolver_menolak_pemetaan_yang_tidak_valid(): void
    {
        $lembaga = $this->siapkanLembaga();
        $resolver = app(CustomerCreditCoaResolver::class);

        // Tidak ada mapping.
        $lembaga->forceFill(['customer_credit_liability_coa_id' => null])->save();

        $this->expectException(CustomerCreditCoaMappingException::class);

        $resolver->resolve((string) $lembaga->id);
    }

    public function test_resolver_menolak_akun_lintas_tenant(): void
    {
        $lembaga = $this->siapkanLembaga();
        $resolver = app(CustomerCreditCoaResolver::class);

        $tenantLain = (string) Str::uuid();
        DB::table('lembaga')->insert(['id' => $tenantLain, 'nama' => 'Lembaga Lain']);

        $coaLain = (string) Str::uuid();
        DB::table('coa')->insert([
            'id' => $coaLain,
            'kode' => '2109',
            'nama' => 'Kewajiban Kredit Pelanggan Tenant Lain',
            'jenis' => 'kewajiban_lancar',
            'kelompok' => 'kredit',
            'is_aktif' => true,
            'urutan' => 28,
            'lembaga_id' => $tenantLain,
        ]);

        $lembaga->forceFill(['customer_credit_liability_coa_id' => $coaLain])->save();

        $penolakan = null;

        try {
            $resolver->resolve((string) $lembaga->id);
        } catch (CustomerCreditCoaMappingException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull($penolakan, 'Akun milik tenant lain harus ditolak.');
        $this->assertStringContainsString('bukan milik lembaga ini', $penolakan);

        // Lepaskan referensi FK sebelum coa dihapus (FK RESTRICT).
        $lembaga->forceFill(['customer_credit_liability_coa_id' => null])->save();

        DB::table('coa')->where('id', $coaLain)->delete();
        DB::table('lembaga')->where('id', $tenantLain)->delete();
    }

    public function test_resolver_menolak_klasifikasi_dan_saldo_normal_yang_salah(): void
    {
        $lembaga = $this->siapkanLembaga();
        $resolver = app(CustomerCreditCoaResolver::class);

        DB::table('coa')->where('id', $this->coa('2108')->id)->update([
            'jenis' => 'aset_lancar',
            'kelompok' => 'debit',
        ]);

        $penolakan = null;

        try {
            $resolver->resolve((string) $lembaga->id);
        } catch (CustomerCreditCoaMappingException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull($penolakan, 'Akun dengan klasifikasi salah harus ditolak.');
        $this->assertStringContainsString('kewajiban_lancar', $penolakan);

        DB::table('coa')->where('id', $this->coa('2108')->id)->update([
            'jenis' => 'kewajiban_lancar',
            'kelompok' => 'debit',
        ]);

        $penolakan = null;

        try {
            $resolver->resolve((string) $lembaga->id);
        } catch (CustomerCreditCoaMappingException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNotNull($penolakan, 'Akun dengan saldo normal salah harus ditolak.');
        $this->assertStringContainsString('kelompok', $penolakan);
    }
}
