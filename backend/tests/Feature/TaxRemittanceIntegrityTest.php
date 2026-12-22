<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\HutangPajak;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\HutangPajakService;
use App\Services\Keuangan\SettlementJournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\AktorUji;
use Tests\Fixtures\TaxRemittanceFixtures;
use Tests\TestCase;

/**
 * Batch C.3A — integritas setor pajak (C3A-06).
 *
 * Aturan yang diuji:
 *
 *   1. PPh 21 hanya boleh disetor setelah honor dibayar dan pajaknya
 *      dipotong (kewajiban punya siklus pembayaran).
 *   2. Setor yang melebihi sisa kewajiban yang diakui di GL harus
 *      ditolak — kalau tidak, akun Utang PPh 21 bisa jadi negatif dan
 *      pajak dibayar dua kali atas kewajiban yang sama.
 *   3. Setor membuat satu jurnal Bank Keluar (Dr 2102 / Cr Kas-Bank) dan
 *      mengurangi kewajiban di GL tepat sebesar nominalnya.
 *   4. Setor kedua untuk kewajiban yang sama tidak boleh membuat jurnal
 *      kedua.
 */
class TaxRemittanceIntegrityTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;
    use TaxRemittanceFixtures;

    private const TANGGAL = '2026-03-10';

    private const USER_ID = AktorUji::ID;

    public function test_setor_ditolak_bila_pajak_belum_dipotong(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $hutang = HutangPajak::withoutGlobalScope('lembaga')->firstOrFail();

        $ditolak = false;
        $pesan = '';

        try {
            app(SettlementJournalService::class)->recordApPajakSettlement(
                $hutang,
                $this->coa('1102')->id,
                self::USER_ID,
            );
        } catch (\Throwable $e) {
            $ditolak = true;
            $pesan = $e->getMessage();
        }

        $this->assertTrue($ditolak, 'Setor pajak yang belum dipotong harus ditolak.');
        $this->assertStringContainsString('belum dipotong', $pesan);

        $this->assertSame(
            0,
            JurnalUmum::where('ref_type', SettlementJournalService::REF_AP_PAJAK_SETTLEMENT)->count(),
            'Tidak boleh ada jurnal setor untuk pajak yang belum dipotong.'
        );
    }

    public function test_setor_ditolak_bila_melebihi_sisa_kewajiban_yang_diakui_di_gl(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());

        // Honor WITHOUT jurnal akrual: kewajiban ada di subledger, tapi
        // tidak pernah diakui di GL. Setor atas kewajiban seperti ini
        // akan membuat akun 2102 jadi negatif.
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        $this->buatPembayaranHonor($entry);

        $hutang = HutangPajak::withoutGlobalScope('lembaga')->firstOrFail();

        $this->verifikasiBuktiSetor($hutang, self::USER_ID);

        $hasil = app(HutangPajakService::class)->markAsPaid($hutang->id, self::USER_ID);
        $this->assertTrue($hasil['success'], $hasil['error'] ?? 'markAsPaid gagal');

        $hasilSetor = app(SettlementJournalService::class)->recordApPajakBankKeluar(
            $hutang->fresh(),
            $this->coa('1102')->id,
            self::USER_ID,
        );

        $this->assertCount(0, $hasilSetor['created'], 'Setor yang melebihi kewajiban GL harus ditolak.');
        $this->assertNotEmpty($hasilSetor['errors']);
        $this->assertStringContainsString('tidak menutup setor', $hasilSetor['errors'][0]['error']);

        $this->assertSame(
            0,
            JurnalUmum::where('ref_type', SettlementJournalService::REF_AP_PAJAK_SETTLEMENT)->count(),
            'Tidak boleh ada jurnal setor yang melebihi kewajiban GL.'
        );
    }

    public function test_setor_membuat_jurnal_bank_keluar_dan_mengurangi_kewajiban_gl(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);
        $this->buatPembayaranHonor($entry);

        $hutang = HutangPajak::withoutGlobalScope('lembaga')->firstOrFail();

        $this->verifikasiBuktiSetor($hutang, self::USER_ID);

        $hasil = app(HutangPajakService::class)->markAsPaid($hutang->id, self::USER_ID);
        $this->assertTrue($hasil['success'], $hasil['error'] ?? 'markAsPaid gagal');

        $sebelum = $this->glSaldoNormal($this->coa('2102')->id);

        $hasilSetor = app(SettlementJournalService::class)->recordApPajakBankKeluar(
            $hutang->fresh(),
            $this->coa('1102')->id,
            self::USER_ID,
        );

        $this->assertCount(1, $hasilSetor['created'], 'Setor harus menghasilkan tepat satu jurnal.');
        $this->assertEmpty($hasilSetor['errors']);

        $jurnal = $hasilSetor['created'][0];

        $this->assertSame(
            SettlementJournalService::REF_AP_PAJAK_SETTLEMENT,
            $jurnal->ref_type
        );

        $detail = $jurnal->details()->get()->keyBy('coa_id');

        $this->assertSame(
            '50000.00',
            (string) $detail[$this->coa('2102')->id]->debit,
            'Utang PPh 21 harus didebit sebesar nominal setor.'
        );
        $this->assertSame(
            '50000.00',
            (string) $detail[$this->coa('1102')->id]->kredit,
            'Kas/Bank harus dikredit sebesar nominal setor.'
        );

        $sesudah = $this->glSaldoNormal($this->coa('2102')->id);

        $this->assertEqualsWithDelta(
            0.0,
            $sesudah,
            0.01,
            'Kewajiban PPh 21 di GL harus habis setelah disetor.'
        );
        $this->assertEqualsWithDelta(50_000.0, $sebelum, 0.01);
    }

    public function test_setor_ganda_tidak_membuat_jurnal_kedua(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);
        $this->buatPembayaranHonor($entry);

        $hutang = HutangPajak::withoutGlobalScope('lembaga')->firstOrFail();
        $this->verifikasiBuktiSetor($hutang, self::USER_ID);

        app(HutangPajakService::class)->markAsPaid($hutang->id, self::USER_ID);

        $service = app(SettlementJournalService::class);

        $pertama = $service->recordApPajakBankKeluar($hutang->fresh(), $this->coa('1102')->id, self::USER_ID);
        $kedua = $service->recordApPajakBankKeluar($hutang->fresh(), $this->coa('1102')->id, self::USER_ID);

        $this->assertCount(1, $pertama['created']);
        $this->assertCount(0, $kedua['created'], 'Setor kedua tidak boleh membuat jurnal baru.');
        $this->assertSame(
            1,
            JurnalUmum::where('ref_type', SettlementJournalService::REF_AP_PAJAK_SETTLEMENT)->count(),
            'Harus ada tepat satu jurnal setor.'
        );
    }

    // ─── Pembantu ───────────────────────────────────────────────────────────

    /**
     * Pembayaran honor berisi satu line item, sudah disetujui.
     */
    private function buatPembayaranHonor(LedgerEntry $entry): PembayaranHonor
    {
        $pembayaran = PembayaranHonor::create([
            'id' => (string) Str::uuid(),
            'nomor_pembayaran' => 'BYR/UJI/'.strtoupper(Str::random(6)),
            'tanggal_pembayaran' => self::TANGGAL,
            'total_nominal' => 950_000,
            'metode' => PembayaranHonor::METODE_TRANSFER,
            'status' => PembayaranHonor::STATUS_DISETUJUI,
            'dibuat_oleh' => null,
        ]);

        PembayaranHonorDetail::create([
            'id' => (string) Str::uuid(),
            'pembayaran_honor_id' => $pembayaran->id,
            'ledger_entry_id' => $entry->id,
            'nominal_dibayar' => 950_000,
        ]);

        app(HutangPajakService::class)->createFromPembayaran($pembayaran, self::USER_ID);

        return $pembayaran;
    }

    private function coa(string $kode)
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }
}
