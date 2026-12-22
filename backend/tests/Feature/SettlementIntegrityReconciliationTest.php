<?php

namespace Tests\Feature;

use App\Models\BuktiPembayaran;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Services\Keuangan\CustomerCreditPostingService;
use App\Services\Keuangan\CustomerCreditReconciliationService;
use App\Services\Keuangan\CustomerCreditReservationService;
use App\Services\Keuangan\Desimal;
use App\Services\Keuangan\DesimalBukuBesar;
use App\Services\Keuangan\SettlementIntegrityReconciliationService;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Payment\FakeGateway;
use App\Services\Payment\PaymentGatewayInterface;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Refund\RefundOperationLedger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2B — C2B-09: rekonsiliasi keuangan dan invarian.
 *
 * Yang diuji:
 *
 *   - Rekonsiliasi read-only: tidak ada baris yang ditulis.
 *   - Efek bank tepat sekali per bukti terverifikasi; nominal jurnal
 *     settlement harus sama dengan nominal bukti.
 *   - Bukti terverifikasi yang belum punya jurnal settlement adalah
 *     **tindakan operasional yang belum dijalankan**, bukan cacat pembukuan.
 *   - Tidak ada pendapatan baru dari kelebihan bayar maupun alokasi.
 *   - Tidak ada refund tanpa konfirmasi arus kas keluar.
 *   - Piutang per invoice: kas dan non-kas terpisah, dan jurnal piutang
 *     tanpa invoice ditandai sebagai yatim.
 *   - Cut-off memakai tanggal akuntansi jurnal, bukan `created_at`.
 *   - Presisi: satu sen tetap satu sen; nilai di luar rentang ditolak;
 *     total GL yang besar tetap tepat.
 *
 * @group batch-c2b
 */
class SettlementIntegrityReconciliationTest extends TestCase
{
    use AccountingFixtures;
    use CustomerCreditWorkflowFixtures;
    use RefreshDatabase;

    private string $lembagaId;

    protected function setUp(): void
    {
        parent::setUp();

        $lembaga = $this->siapkanTenantC2A('Lembaga Uji C.2B Rekonsiliasi');
        $this->lembagaId = (string) $lembaga->id;
    }

    // ═══════════════════════════════════════════════════════════════════
    // Rekonsiliasi read-only
    // ═══════════════════════════════════════════════════════════════════

    public function test_rekonsiliasi_tidak_menulis_baris_apapun(): void
    {
        $this->siapkanKelebihanBayar();

        $sebelum = $this->hitungBaris();

        $this->rekonsiliasi();

        $this->assertSame(
            $sebelum,
            $this->hitungBaris(),
            'Rekonsiliasi hanya boleh membaca; tidak boleh menulis atau menambal baris.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Efek bank tepat sekali per bukti
    // ═══════════════════════════════════════════════════════════════════

    public function test_efek_bank_bukti_terverifikasi_tercatat_pada_satu_jurnal(): void
    {
        [, , $invoice] = $this->siapkanKelebihanBayar();

        $hasil = $this->rekonsiliasi();

        $this->assertSame([], $this->kodeTemuan($hasil), 'Skenario bersih tidak boleh menghasilkan temuan.');

        $baris = $this->barisBukti($hasil, (string) $invoice->id);

        $this->assertCount(1, $baris, 'Satu bukti pembayaran menghasilkan satu baris rekonsiliasi.');
        $this->assertTrue($baris[0]['cocok'], 'Baris bukti harus cocok.');
        $this->assertSame(
            '6000000.00',
            (string) $baris[0]['efek_bank'],
            'Efek bank jurnal settlement harus sama dengan nominal bukti.',
        );
        $this->assertNotNull($baris[0]['jurnal_id'], 'Bukti terverifikasi harus punya jurnal settlement.');
    }

    public function test_bukti_terverifikasi_tanpa_jurnal_ditandai_sebagai_operasional_bukan_temuan(): void
    {
        [$invoice] = $this->makeInvoiceTerakru(5_000_000);
        $bukti = $this->makeBukti($invoice, 5_000_000);

        $hasil = $this->rekonsiliasi();

        $this->assertSame([], $this->kodeTemuan($hasil), 'Jurnal yang belum dibuat bukan cacat pembukuan.');

        $kodeMenunggu = array_map(fn ($m) => (string) $m['kode'], $hasil['menunggu_operasional']);

        $this->assertContains(
            'BANK_EFFECT_BELUM_DICATAT',
            $kodeMenunggu,
            'Bukti terverifikasi tanpa jurnal harus masuk antrean operasional.',
        );
        $this->assertSame(
            (string) $bukti->id,
            (string) $hasil['menunggu_operasional'][0]['bukti_id'],
            'Antrean operasional harus menunjuk bukti yang dimaksud.',
        );
    }

    public function test_jurnal_settlement_untuk_bukti_belum_diverifikasi_ditandai(): void
    {
        [, , $invoice] = $this->siapkanKelebihanBayar();

        // Bukti ditolak setelah jurnalnya terbit.
        BuktiPembayaran::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->update(['status_verifikasi' => BuktiPembayaran::STATUS_DITOLAK]);

        $kode = $this->kodeTemuan($this->rekonsiliasi());

        $this->assertContains(
            'SETTLEMENT_BUKTI_BELUM_TERVERIFIKASI',
            $kode,
            'Jurnal settlement untuk bukti yang belum terverifikasi harus ditandai.',
        );
    }

    public function test_efek_bank_yang_tidak_sama_dengan_nominal_bukti_ditandai(): void
    {
        [, , $invoice] = $this->siapkanKelebihanBayar();

        // Efek bank diubah: jurnal jadi tidak seimbang sekaligus
        // nominalnya berbeda dari bukti.
        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
            ->firstOrFail();

        DB::table('jurnal_umum_detail')
            ->where('jurnal_umum_id', $jurnal->id)
            ->update(['debit' => '5000000.00']);

        $kode = $this->kodeTemuan($this->rekonsiliasi());

        $this->assertContains(
            'BANK_EFFECT_NOMINAL_TIDAK_SAMA',
            $kode,
            'Efek bank yang berbeda dari nominal bukti harus ditandai.',
        );
        $this->assertContains(
            'JURNAL_SETTLEMENT_TIDAK_SEIMBANG',
            $kode,
            'Jurnal settlement yang tidak seimbang harus ditandai.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Tidak ada pendapatan baru dari kelebihan bayar / alokasi
    // ═══════════════════════════════════════════════════════════════════

    public function test_kelebihan_bayar_tidak_menghasilkan_pendapatan_baru(): void
    {
        [, , $invoice] = $this->siapkanKelebihanBayar();

        $hasil = $this->rekonsiliasi();

        $this->assertSame([], $this->kodeTemuan($hasil), 'Kelebihan bayar tidak boleh menghasilkan temuan.');

        // Reklasifikasi hanya perpindahan piutang ke kewajiban.
        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('source_type', CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN)
            ->firstOrFail();

        $jurnal = $mutasi->jurnalUmum()->firstOrFail();
        $coaIds = $jurnal->details()->pluck('coa_id')->all();

        $this->assertNotContains(
            $this->coaAktif('4101')->id,
            $coaIds,
            'Reklasifikasi kelebihan bayar tidak boleh menyentuh akun pendapatan.',
        );
    }

    public function test_jurnal_yang_menyentuh_akun_pendapatan_ditandai(): void
    {
        [, , $invoice] = $this->siapkanKelebihanBayar();

        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('source_type', CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN)
            ->firstOrFail();

        $jurnal = $mutasi->jurnalUmum()->firstOrFail();

        // Jurnal direkayasa supaya menyentuh akun pendapatan.
        DB::table('jurnal_umum_detail')->insert([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnal->id,
            'coa_id' => $this->coaAktif('4101')->id,
            'debit' => '0.00',
            'kredit' => '0.00',
            'keterangan' => 'Pendapatan direkayasa',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $kode = $this->kodeTemuan($this->rekonsiliasi());

        $this->assertContains(
            'PENDAPATAN_BARU_DARI_KEWAJIBAN',
            $kode,
            'Jurnal mutasi customer credit yang menyentuh akun pendapatan harus ditandai.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Refund hanya setelah arus kas keluar terkonfirmasi
    // ═══════════════════════════════════════════════════════════════════

    public function test_refund_yang_terkonfirmasi_tidak_ditandai(): void
    {
        $this->siapkanRefundTerkonfirmasi();

        $kode = $this->kodeTemuan($this->rekonsiliasi());

        $this->assertNotContains('REFUND_BELUM_TERKONFIRMASI', $kode);
        $this->assertNotContains('REFUND_ARUS_KAS_TIDAK_PASTI', $kode);
    }

    public function test_refund_tanpa_jejak_konfirmasi_ditandai(): void
    {
        $reservasi = $this->siapkanRefundTerkonfirmasi();

        // Jejak konfirmasi hilang — jurnal ada tapi tidak ada bukti bahwa
        // uangnya benar-benar keluar.
        DB::table('audit_trail')
            ->where('target_type', 'CustomerCreditReservation')
            ->where('target_id', $reservasi->id)
            ->delete();

        $kode = $this->kodeTemuan($this->rekonsiliasi());

        $this->assertContains(
            'REFUND_BELUM_TERKONFIRMASI',
            $kode,
            'Refund tanpa jejak konfirmasi penyedia harus ditandai.',
        );
    }

    public function test_refund_dengan_status_gagal_ditandai_sebagai_belum_pasti(): void
    {
        $reservasi = $this->siapkanRefundTerkonfirmasi();

        DB::table('audit_trail')
            ->where('target_type', 'CustomerCreditReservation')
            ->where('target_id', $reservasi->id)
            ->delete();

        DB::table('audit_trail')->insert([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $this->lembagaId,
            'target_type' => 'CustomerCreditReservation',
            'target_id' => $reservasi->id,
            'aksi' => RefundOperationLedger::AKSI_GAGAL,
            'data_sebelum' => null,
            'data_sesudah' => json_encode(['percobaan' => 1]),
            'created_at' => now(),
        ]);

        $kode = $this->kodeTemuan($this->rekonsiliasi());

        $this->assertContains(
            'REFUND_ARUS_KAS_TIDAK_PASTI',
            $kode,
            'Percobaan refund yang gagal pasti berarti arus kas keluar belum pasti.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Piutang per invoice: kas, non-kas, dan jurnal yatim
    // ═══════════════════════════════════════════════════════════════════

    public function test_piutang_kas_dan_nonkas_terpisah_per_invoice(): void
    {
        $faskesId = $this->makeFaskes()->id;

        // Invoice yang dibayar tunai.
        [$invoiceKas] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $this->makeBukti($invoiceKas, 5_000_000);
        app(SettlementJournalService::class)->recordArBankMasuk($invoiceKas, null, null);

        // Invoice yang dibayar lebih — kelebihannya jadi kewajiban kredit
        // pelanggan, lalu dialokasikan ke invoice ketiga.
        [$invoiceKelebihan] = $this->makeInvoiceTerakru(5_000_000, '2026-03-11', $faskesId);
        $this->makeBukti($invoiceKelebihan, 7_000_000);
        app(SettlementJournalService::class)->recordArBankMasuk($invoiceKelebihan, null, null);

        [$invoiceNonKas] = $this->makeInvoiceTerakru(5_000_000, '2026-03-12', $faskesId);
        $this->catatAlokasi($invoiceNonKas, '2000000.00', $faskesId);

        $hasil = $this->rekonsiliasi();

        $barisKas = $this->barisInvoice($hasil, (string) $invoiceKas->id);
        $barisNonKas = $this->barisInvoice($hasil, (string) $invoiceNonKas->id);

        $this->assertSame('5000000.00', (string) $barisKas['kas'], 'Settlement harus dihitung sebagai kas.');
        $this->assertSame('0.00', (string) $barisKas['nonkas'], 'Invoice yang dibayar tunai tidak punya gerakan non-kas.');

        $this->assertSame('0.00', (string) $barisNonKas['kas'], 'Alokasi kredit pelanggan bukan kas.');
        $this->assertSame('2000000.00', (string) $barisNonKas['nonkas'], 'Alokasi harus dihitung sebagai non-kas.');
        $this->assertSame('3000000.00', (string) $barisNonKas['saldo_piutang'], 'Sisa piutang setelah alokasi.');
    }

    public function test_jurnal_piutang_tanpa_invoice_ditandai_sebagai_yatim(): void
    {
        [, , $invoice] = $this->siapkanKelebihanBayar();

        // Jurnal manual yang menyentuh akun piutang tanpa invoice.
        $jurnalId = (string) Str::uuid();

        DB::table('jurnal_umum')->insert([
            'id' => $jurnalId,
            'nomor' => 'JURNAL/YATIM/UJI',
            'tanggal' => '2026-03-12',
            'kategori_id' => null,
            'keterangan' => 'Jurnal piutang tanpa invoice',
            'ref_type' => null,
            'ref_id' => null,
            'total_debit' => '100000.00',
            'total_kredit' => '100000.00',
            'lembaga_id' => $this->lembagaId,
            'dibuat_oleh' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('jurnal_umum_detail')->insert([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnalId,
            'coa_id' => $this->coaAktif('1105')->id,
            'debit' => '100000.00',
            'kredit' => '0.00',
            'keterangan' => 'Piutang tanpa invoice',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $kode = $this->kodeTemuan($this->rekonsiliasi());

        $this->assertContains(
            'JURNAL_PIUTANG_TANPA_INVOICE',
            $kode,
            'Jurnal piutang tanpa invoice harus ditandai sebagai yatim.',
        );
        $this->assertContains(
            'PIUTANG_GL_TIDAK_SAMA_DENGAN_INVOICE',
            $kode,
            'Piutang di akun kendali harus sama dengan jumlah piutang invoice.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Cut-off historis
    // ═══════════════════════════════════════════════════════════════════

    public function test_cutoff_memakai_tanggal_akuntansi_jurnal_bukan_created_at(): void
    {
        // Invoice terbit 2026-03-10, jurnal akrual bertanggal 2026-03-10,
        // tapi barisnya dibuat hari ini.
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10');

        $sebelum = $this->rekonsiliasi(Carbon::parse('2026-03-09'));
        $sesudah = $this->rekonsiliasi(Carbon::parse('2026-03-10'));

        $barisSebelum = $this->barisInvoice($sebelum, (string) $invoice->id);

        $this->assertSame(
            '0.00',
            (string) ($barisSebelum['saldo_piutang'] ?? '0.00'),
            'Jurnal sebelum cut-off tidak boleh dihitung, walaupun barnya dibuat hari ini.',
        );

        $baris = $this->barisInvoice($sesudah, (string) $invoice->id);

        $this->assertSame(
            '5000000.00',
            (string) $baris['saldo_piutang'],
            'Jurnal tepat pada tanggal cut-off harus dihitung.',
        );
    }

    public function test_jumlah_kewajiban_pelanggan_sama_dengan_kewajiban_di_akun_kendali(): void
    {
        [, , $invoice] = $this->siapkanKelebihanBayar();

        $hasil = app(CustomerCreditReconciliationService::class)->tenant($this->lembagaId);

        $this->assertTrue(
            $hasil['tenant']['cocok'],
            'Jumlah kewajiban pelanggan harus sama dengan kewajiban di akun kendali: '.$hasil['tenant']['selisih'],
        );
        $this->assertSame('0.00', (string) $hasil['tenant']['selisih'], 'Selisih kewajiban harus nol.');

        // Cut-off historis: sebelum reklasifikasi kelebihan, kewajiban
        // pelanggan masih nol — dan akun kendali juga harus nol.
        $historis = app(CustomerCreditReconciliationService::class)
            ->tenant($this->lembagaId, Carbon::parse('2026-03-15'));

        $this->assertTrue(
            $historis['tenant']['cocok'],
            'Pada cut-off historis, kewajiban pelanggan dan akun kendali harus tetap sama.',
        );
        $this->assertSame(
            '0.00',
            (string) $historis['tenant']['sum_saldo_pelanggan'],
            'Sebelum tanggal reklasifikasi, kewajiban pelanggan masih nol.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Presisi dan rentang
    // ═══════════════════════════════════════════════════════════════════

    public function test_presisi_satu_sen_tetap_tepat(): void
    {
        [$invoice] = $this->makeInvoiceTerakru(0.01);
        $this->makeBukti($invoice, 0.01);
        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        $hasil = $this->rekonsiliasi();

        $this->assertSame([], $this->kodeTemuan($hasil), 'Skenario satu sen harus bersih.');

        $baris = $this->barisInvoice($hasil, (string) $invoice->id);

        $this->assertSame('0.01', (string) $baris['kas'], 'Kas satu sen harus tetap satu sen.');
        $this->assertSame('0.00', (string) $baris['saldo_piutang'], 'Piutang invoice satu sen harus nol.');
    }

    public function test_nilai_di_luar_rentang_ditolak(): void
    {
        $this->assertSame(
            '999999999999999999.99',
            DesimalBukuBesar::dari('999999999999999999.99', 'batas GL'),
            'Batas atas decimal(20,2) harus diterima.',
        );

        $this->expectException(\InvalidArgumentException::class);
        DesimalBukuBesar::dari('1000000000000000000.00', 'di luar GL');
    }

    public function test_nilai_domain_dibatasi_kepada_decimal_15_2(): void
    {
        $this->assertSame(
            '9999999999999.99',
            Desimal::dari('9999999999999.99', 'batas domain'),
            'Batas atas decimal(15,2) harus diterima.',
        );

        $this->expectException(\InvalidArgumentException::class);
        Desimal::dari('10000000000000.00', 'di luar domain');
    }

    public function test_total_gl_besar_tetap_tepat(): void
    {
        // Satu invoice supaya akun piutangnya diketahui, lalu satu jurnal
        // piutang bernilai sangat besar.
        [$invoice] = $this->makeInvoiceTerakru(5_000_000);

        $jurnalId = (string) Str::uuid();

        DB::table('jurnal_umum')->insert([
            'id' => $jurnalId,
            'nomor' => 'JURNAL/BESAR/UJI',
            'tanggal' => '2026-03-12',
            'kategori_id' => null,
            'keterangan' => 'Jurnal piutang bernilai besar',
            'ref_type' => null,
            'ref_id' => null,
            'total_debit' => '900000000000000000.00',
            'total_kredit' => '900000000000000000.00',
            'lembaga_id' => $this->lembagaId,
            'dibuat_oleh' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('jurnal_umum_detail')->insert([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnalId,
            'coa_id' => $this->coaAktif('1105')->id,
            'debit' => '900000000000000000.00',
            'kredit' => '0.00',
            'keterangan' => 'Piutang bernilai besar',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $hasil = $this->rekonsiliasi();

        // Total buku besar harus tetap persis — tidak boleh kehilangan
        // presisi karena dibulatkan ke float.

        $temuan = $this->nilaiTemuanDetail($hasil, 'PIUTANG_GL_TIDAK_SAMA_DENGAN_INVOICE');

        $this->assertNotNull($temuan, 'Jurnal piutang besar harus terdeteksi sebagai selisih.');
        $this->assertStringContainsString(
            '900000000000000000.00',
            (string) $temuan['detail'],
            'Total GL sebesar itu harus tetap tepat sampai sen terakhir.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * @return array<string, mixed>
     */
    private function rekonsiliasi(?Carbon $cutoff = null): array
    {
        return app(SettlementIntegrityReconciliationService::class)->tenant($this->lembagaId, $cutoff);
    }

    /**
     * @return array<int, string>
     */
    private function kodeTemuan(array $hasil): array
    {
        return array_values(array_unique(array_map(
            fn ($t) => (string) $t['kode'],
            $hasil['temuan'],
        )));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nilaiTemuanDetail(array $hasil, string $kode): ?array
    {
        foreach ($hasil['temuan'] as $temuan) {
            if ((string) $temuan['kode'] === $kode) {
                return $temuan;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function barisBukti(array $hasil, string $invoiceId): array
    {
        return array_values(array_filter(
            $hasil['bukti'],
            fn ($b) => (string) $b['invoice_id'] === $invoiceId,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function barisInvoice(array $hasil, string $invoiceId): array
    {
        foreach ($hasil['invoice'] as $baris) {
            if ((string) ($baris['invoice_id'] ?? '') === $invoiceId) {
                return $baris;
            }
        }

        return [];
    }

    /**
     * @return array<string, int>
     */
    private function hitungBaris(): array
    {
        $tabel = ['jurnal_umum', 'jurnal_umum_detail', 'customer_credit', 'customer_credit_mutation', 'ledger_entries'];

        $hasil = [];

        foreach ($tabel as $t) {
            $hasil[$t] = (int) DB::table($t)->count();
        }

        return $hasil;
    }

    /**
     * Invoice terakru dengan pembayaran yang melebihi tagihan — kelebihan
     *payarnya sudah direklasifikasi menjadi kewajiban kredit pelanggan.
     *
     * @return array{0: Invoice, 1: string}
     */
    private function siapkanKelebihanBayar(): array
    {
        $faskesId = $this->makeFaskes()->id;

        [$invoice] = $this->makeInvoiceTerakruTerbayar(5_000_000, 6_000_000, '2026-03-10', $faskesId);

        $pelangganId = (string) CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->lembagaId)
            ->where('faskes_id', $faskesId)
            ->value('id');

        return [$pelangganId, $faskesId, $invoice];
    }

    /**
     * Catat alokasi kredit pelanggan ke invoice — jurnal Dr kewajiban /
     * Cr piutang, sama seperti alokasi yang dihasilkan alur reservasi.
     */
    private function catatAlokasi(Invoice $invoice, string $nominal, string $faskesId): CustomerCreditMutation
    {
        $hasil = app(CustomerCreditPostingService::class)->posting(
            lembagaId: $this->lembagaId,
            tipe: CustomerCreditMutation::TIPE_ALOKASI,
            arah: CustomerCreditMutation::ARAH_KURANG,
            nominal: $nominal,
            idempotencyKey: 'cc:uji:alokasi:'.Str::random(8),
            sourceType: CustomerCreditMutation::SOURCE_RESERVASI,
            sourceId: (string) Str::uuid(),
            barisJurnal: [
                [
                    'coa_id' => $this->coaAktif('2108')->id,
                    'debit' => $nominal,
                    'kredit' => Desimal::nol(),
                    'keterangan' => 'Kewajiban kredit pelanggan',
                ],
                [
                    'coa_id' => $this->coaAktif('1105')->id,
                    'debit' => Desimal::nol(),
                    'kredit' => $nominal,
                    'keterangan' => 'Piutang usaha — alokasi kredit pelanggan',
                ],
            ],
            faskesId: $faskesId,
            invoiceId: (string) $invoice->id,
            userId: null,
        );

        return $hasil['mutasi'];
    }

    /**
     * Reservasi refund yang sudah dieksekusi dan dikonfirmasi penyedia.
     */
    private function siapkanRefundTerkonfirmasi(): CustomerCreditReservation
    {
        $this->bindGateway(['refund_id' => 'RF-REKONSILIASI-1', 'status' => 'processed']);

        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();

        $reservasi = app(CustomerCreditReservationService::class)->ajukan(
            $this->makeStaff(),
            $this->lembagaId,
            $pelangganId,
            CustomerCreditReservation::TIPE_REFUND,
            '1000000.00',
            (string) $invoice->id,
            'cc:reservasi:refund:rekonsiliasi',
        );

        $reservasi = app(CustomerCreditReservationService::class)->setujui(
            $this->makeManager(),
            $this->lembagaId,
            $reservasi,
        );

        app(CustomerCreditReservationService::class)->eksekusi(
            $this->makeStaff(),
            $this->lembagaId,
            $reservasi,
        );

        return $reservasi;
    }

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
