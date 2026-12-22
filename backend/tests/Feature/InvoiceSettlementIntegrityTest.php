<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditReservation;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Services\Keuangan\CustomerCreditReservationService;
use App\Services\Keuangan\Desimal;
use App\Services\Keuangan\InvoiceArService;
use App\Services\Keuangan\SettlementJournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2B — integritas penyelesaian invoice setelah alokasi kredit.
 *
 * Yang diuji:
 *
 *   - Status invoice mencerminkan **penyelesaian piutang yang sebenarnya**:
 *     kas yang diterima + alokasi kredit pelanggan yang sudah diterapkan.
 *   - Pelunasan dengan kredit pelanggan **tidak** diakui sebagai penerimaan
 *     kas: tidak ada bukti pembayaran, tidak ada entri `piutang_lunas`,
 *     dan saldo piutang di buku besar tetap nol — bukan negatif.
 *   - Pemisahan kas vs kredit dipertahankan: kalau invoice dilunasi dengan
 *     gabungan kas dan kredit, entri `piutang_lunas` hanya memuat bagian kas.
 *
 * @group batch-c2b
 */
class InvoiceSettlementIntegrityTest extends TestCase
{
    use AccountingFixtures;
    use CustomerCreditWorkflowFixtures;
    use RefreshDatabase;

    private function reservasiService(): CustomerCreditReservationService
    {
        return app(CustomerCreditReservationService::class);
    }

    /**
     * Alokasi kredit yang sudah disetujui lalu dieksekusi.
     */
    private function alokasiDijalankan(
        AkunPengguna $staff,
        AkunPengguna $manager,
        string $pelangganId,
        Invoice $invoice,
        string $nominal,
        string $kunci,
    ): void {
        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, $nominal,
            (string) $invoice->id, $kunci,
        );

        $disetujui = $this->reservasiService()->setujui(
            $manager, (string) session('lembaga_id'), $reservasi,
        );

        $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);
    }

    /**
     * Saldo piutang invoice di buku besar — akun piutang diturunkan dari
     * jurnal invoice itu sendiri.
     */
    private function saldoPiutangInvoice(Invoice $invoice): string
    {
        $lembagaId = (string) session('lembaga_id');
        $ar = app(InvoiceArService::class);
        $coaPiutangId = $ar->coaPiutangId($lembagaId, $invoice);

        $this->assertNotNull($coaPiutangId, 'Akun piutang invoice harus dapat ditentukan.');

        return $ar->saldoPiutang($lembagaId, $invoice, $coaPiutangId);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Pelunasan dengan kredit saja
    // ═══════════════════════════════════════════════════════════════════

    public function test_alokasi_kredit_penuh_melunasi_invoice_tanpa_kas_baru(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId, $faskesId] = $this->makePelanggan('5000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);

        $this->alokasiDijalankan($staff, $manager, $pelangganId, $invoice, '5000000.00', 'cc:alokasi:penuh');

        $invoice->refresh();

        $this->assertSame(
            Invoice::STATUS_LUNAS,
            (string) $invoice->status,
            'Invoice yang piutangnya tertutup kredit pelanggan harus berstatus lunas.'
        );

        $this->assertSame(
            '0.00',
            $this->saldoPiutangInvoice($invoice),
            'Saldo piutang invoice di buku besar harus nol — bukan negatif.'
        );

        $this->assertSame(
            0,
            DB::table('bukti_pembayaran')->where('invoice_id', $invoice->id)->count(),
            'Pelunasan dengan kredit tidak boleh membuat bukti pembayaran.'
        );

        $this->assertSame(
            0,
            LedgerEntry::withoutGlobalScope('lembaga')
                ->where('invoice_id', $invoice->id)
                ->where('tipe', LedgerEntry::TIPE_PIUTANG_LUNAS)
                ->count(),
            'Pelunasan dengan kredit tidak boleh membuat entri piutang_lunas — itu penanda penerimaan kas.'
        );
    }

    public function test_alokasi_kredit_penuh_menampilkan_kas_dan_kredit_terpisah(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId, $faskesId] = $this->makePelanggan('5000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);

        $this->alokasiDijalankan($staff, $manager, $pelangganId, $invoice, '5000000.00', 'cc:alokasi:ringkasan');

        $ringkasan = $invoice->fresh()->settlementRingkasan();

        $this->assertSame('0.00', $ringkasan['kas'], 'Tidak ada kas yang masuk.');
        $this->assertSame('5000000.00', $ringkasan['kredit'], 'Kredit pelanggan yang dipakai melunasi invoice.');
        $this->assertSame('5000000.00', $ringkasan['total'], 'Penyelesaian = kas + kredit.');
        $this->assertSame('0.00', $ringkasan['sisa'], 'Sisa piutang harus nol.');
        $this->assertSame(0.0, $invoice->fresh()->sisaTagihan());
    }

    // ═══════════════════════════════════════════════════════════════════
    // Alokasi sebagian
    // ═══════════════════════════════════════════════════════════════════

    public function test_alokasi_kredit_sebagian_menurunkan_sisa_piutang_tanpa_mengubah_status_lunas(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId, $faskesId] = $this->makePelanggan('2000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);

        $this->alokasiDijalankan($staff, $manager, $pelangganId, $invoice, '2000000.00', 'cc:alokasi:sebagian');

        $invoice->refresh();

        $this->assertSame(
            Invoice::STATUS_SEBAGIAN,
            (string) $invoice->status,
            'Invoice yang hanya tertutup sebagian tidak boleh berstatus lunas.'
        );

        $this->assertSame(
            '3000000.00',
            $this->saldoPiutangInvoice($invoice),
            'Sisa piutang di buku besar harus berkurang sebesar alokasi.'
        );

        $this->assertSame(3_000_000.0, $invoice->sisaTagihan());
    }

    // ═══════════════════════════════════════════════════════════════════
    // Gabungan kas dan kredit
    // ═══════════════════════════════════════════════════════════════════

    public function test_gabungan_kas_dan_kredit_melunasi_invoice_dan_entri_pemasukan_hanya_kas(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId, $faskesId] = $this->makePelanggan('2000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);

        // Kas 3.000.000 masuk lebih dulu.
        $this->makeBukti($invoice, 3_000_000);
        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        // Sisanya 2.000.000 ditutup dengan kredit pelanggan.
        $this->alokasiDijalankan($staff, $manager, $pelangganId, $invoice, '2000000.00', 'cc:alokasi:gabungan');

        $invoice->refresh();

        $this->assertSame(
            Invoice::STATUS_LUNAS,
            (string) $invoice->status,
            'Gabungan kas dan kredit yang menutup tagihan berarti invoice lunas.'
        );

        $this->assertSame(
            '0.00',
            $this->saldoPiutangInvoice($invoice),
            'Saldo piutang invoice harus nol setelah kas dan kredit menutup tagihan.'
        );

        $entri = LedgerEntry::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_PIUTANG_LUNAS)
            ->first();

        $this->assertNotNull($entri, 'Ada kas yang masuk, jadi entri piutang_lunas harus ada.');
        $this->assertSame(
            3_000_000.0,
            (float) $entri->nominal_neto,
            'Entri piutang_lunas hanya boleh memuat bagian kas, bukan bagian kredit.'
        );

        $ringkasan = $invoice->settlementRingkasan();

        $this->assertSame('3000000.00', $ringkasan['kas']);
        $this->assertSame('2000000.00', $ringkasan['kredit']);
        $this->assertSame('5000000.00', $ringkasan['total']);
    }

    public function test_alokasi_kredit_tidak_menambah_saldo_kewajiban_pelanggan(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId, $faskesId] = $this->makePelanggan('5000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);

        $saldoSebelum = CustomerCredit::withoutGlobalScope('lembaga')
            ->whereKey($pelangganId)
            ->firstOrFail()
            ->saldo;

        $this->alokasiDijalankan($staff, $manager, $pelangganId, $invoice, '5000000.00', 'cc:alokasi:saldo');

        $saldoSesudah = CustomerCredit::withoutGlobalScope('lembaga')
            ->whereKey($pelangganId)
            ->firstOrFail()
            ->saldo;

        $this->assertSame(
            Desimal::kurang(Desimal::dari((string) $saldoSebelum), '5000000.00'),
            (string) $saldoSesudah,
            'Alokasi mengurangi saldo kewajiban pelanggan — dana dialokasikan, bukan ditambah.'
        );
    }
}
