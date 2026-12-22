<?php

namespace Tests\Feature;

use App\Exceptions\CustomerCreditAuthorizationException;
use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditException;
use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Services\Keuangan\CustomerCreditReservationService;
use App\Services\Keuangan\CustomerCreditSaldoService;
use App\Services\Keuangan\Desimal;
use App\Services\Payment\FakeGateway;
use App\Services\Payment\PaymentGatewayInterface;
use App\Services\Payment\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2B — ACC-05: akuntansi pengembalian dana kredit pelanggan.
 *
 * Skenario yang diuji: pelanggan membayar lebih dari tagihan. Kelebihannya
 * dicatat sebagai kewajiban kredit pelanggan (Batch C.2B / ACC-12), lalu
 * pelanggan meminta kembalian. Pengembalian dicatat sebagai
 * **Dr Kewajiban Kredit Pelanggan / Cr Kas-Bank** — hanya setelah penyedia
 * pembayaran **mengonfirmasi** refundnya.
 *
 * Yang dikunci:
 *
 *   - Tidak ada konfirmasi penyedia → tidak ada jurnal, tidak ada mutasi,
 *     saldo tidak berubah, dana tetap terkunci di reservasi.
 *   - Pemisahan tugas: pemohon tidak boleh mengeksekusi pengembaliannya
 *     sendiri.
 *   - Fail-closed: tanpa pemetaan akun kewajiban atau tanpa akun kas/bank,
 *     pengembalian diblokir — tidak ada akun pengganti yang diam-diam dipakai.
 *   - Uang yang dikembalikan harus uang yang diterima pada invoice sumber.
 *   - Eksekusi ganda tidak menggandakan mutasi maupun jurnal.
 *   - Pendapatan tidak pernah tersentuh: yang kembali adalah kewajiban.
 *
 * @group batch-c2b
 */
class CustomerCreditRefundAccountingTest extends TestCase
{
    use AccountingFixtures;
    use CustomerCreditWorkflowFixtures;
    use RefreshDatabase;

    private string $lembagaId;

    /** Pemohon reservasi. */
    private AkunPengguna $pemohon;

    protected function setUp(): void
    {
        parent::setUp();

        $lembaga = $this->siapkanTenantC2A('Lembaga Uji C.2B Refund Kredit');
        $this->lembagaId = (string) $lembaga->id;

        $this->pemohon = $this->makeStaff();

        // Penyedia pembayaran dikunci ke stub lokal: pengujian tidak boleh
        // menyentuh penyedia sungguhan.
        $this->bindGateway(['refund_id' => 'RF-UJI-1', 'status' => 'processed']);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Alur yang sah
    // ═══════════════════════════════════════════════════════════════════

    public function test_pengembalian_dana_membuat_jurnal_kewajiban_kredit_ke_kas_bank(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();
        $reservasi = $this->reservasiRefundDisetujui($pelangganId, $invoice, '1000000.00');

        $hasil = $this->reservasiService()->eksekusi($this->eksektorLain(), $this->lembagaId, $reservasi);

        $jurnal = $hasil['jurnal'];
        $this->assertNotNull($jurnal);

        $baris = DB::table('jurnal_umum_detail')
            ->where('jurnal_umum_id', $jurnal->id)
            ->get();

        $this->assertCount(2, $baris, 'Jurnal pengembalian harus punya dua baris.');

        $debit = Desimal::dari((string) $baris->sum('debit'), 'total debit jurnal pengembalian');
        $kredit = Desimal::dari((string) $baris->sum('kredit'), 'total kredit jurnal pengembalian');

        $this->assertTrue(Desimal::samaDengan($debit, $kredit), 'Jurnal pengembalian harus seimbang.');
        $this->assertTrue(
            Desimal::samaDengan($debit, '1000000.00'),
            'Nilai jurnal pengembalian harus sama dengan nominal refund.'
        );

        // Debit di akun kewajiban kredit pelanggan, kredit di kas/bank.
        $coaKewajiban = $this->coaAktif('2108');
        $coaBank = $this->coaAktif('1102');

        $barisKewajiban = $baris->firstWhere('coa_id', $coaKewajiban->id);
        $this->assertNotNull($barisKewajiban, 'Jurnal harus menyentuh akun kewajiban kredit pelanggan.');
        $this->assertTrue(
            Desimal::samaDengan((string) $barisKewajiban->debit, '1000000.00'),
            'Kewajiban kredit pelanggan harus didebit.'
        );

        $barisBank = $baris->firstWhere('coa_id', $coaBank->id);
        $this->assertNotNull($barisBank, 'Jurnal harus menyentuh akun kas/bank.');
        $this->assertTrue(
            Desimal::samaDengan((string) $barisBank->kredit, '1000000.00'),
            'Kas/bank harus dikredit.'
        );

        // Mutasi pengembalian mengurangi kewajiban.
        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->lembagaId)
            ->where('customer_credit_id', $pelangganId)
            ->where('tipe', CustomerCreditMutation::TIPE_REFUND)
            ->firstOrFail();

        $this->assertSame(CustomerCreditMutation::TIPE_REFUND, (string) $mutasi->tipe);
        $this->assertSame(CustomerCreditMutation::ARAH_KURANG, (string) $mutasi->arah);
        $this->assertTrue(
            Desimal::samaDengan((string) $mutasi->nominal, '1000000.00'),
            'Nominal mutasi harus sama dengan nominal refund.'
        );
        $this->assertNotNull($mutasi->jurnal_umum_id, 'Mutasi wajib punya jurnal (M-7).');

        // Subledger mencatat pengembalian dana.
        $this->assertDatabaseHas('ledger_entries', [
            'invoice_id' => $invoice->id,
            'tipe' => LedgerEntry::TIPE_REFUND_KREDIT,
        ]);

        // Reservasi berpindah ke dieksekusi.
        $this->assertSame(
            CustomerCreditReservation::STATUS_DIEXECUTE,
            (string) $reservasi->fresh()->status,
        );
    }

    public function test_pengembalian_dana_menurunkan_saldo_kewajiban_kredit_pelanggan(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();

        $saldoSebelum = $this->saldoService()->saldo($this->lembagaId, $pelangganId);
        $this->assertTrue(
            Desimal::samaDengan($saldoSebelum['posted'], '1000000.00'),
            'Kelebihan bayar harus tercatat sebagai kewajiban 1.000.000.'
        );

        $piutangSebelum = $this->glNettoCoa($this->coaAktif('1105')->id);

        $reservasi = $this->reservasiRefundDisetujui($pelangganId, $invoice, '1000000.00');
        $this->reservasiService()->eksekusi($this->eksektorLain(), $this->lembagaId, $reservasi);

        $saldoSesudah = $this->saldoService()->saldo($this->lembagaId, $pelangganId);

        $this->assertTrue(
            Desimal::samaDengan($saldoSesudah['posted'], '0.00'),
            'Saldo kewajiban harus nol setelah seluruh dana dikembalikan.'
        );
        $this->assertTrue(
            Desimal::samaDengan($saldoSesudah['available'], '0.00'),
            'Saldo tersedia harus nol setelah pengembalian.'
        );

        $this->assertTrue(
            Desimal::samaDengan($this->glNettoCoa($this->coaAktif('1105')->id), $piutangSebelum),
            'Pengembalian dana tidak boleh mengubah saldo piutang.'
        );
    }

    public function test_pengembalian_dana_tidak_menghasilkan_pengakuan_pendapatan(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();

        $pendapatanSebelum = $this->glNettoCoa($this->coaAktif('4101')->id);

        $reservasi = $this->reservasiRefundDisetujui($pelangganId, $invoice, '1000000.00');
        $this->reservasiService()->eksekusi($this->eksektorLain(), $this->lembagaId, $reservasi);

        $this->assertTrue(
            Desimal::samaDengan($this->glNettoCoa($this->coaAktif('4101')->id), $pendapatanSebelum),
            'Pengembalian dana tidak boleh mengubah pengakuan pendapatan.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Bukti konfirmasi penyedia
    // ═══════════════════════════════════════════════════════════════════

    public function test_penyedia_yang_belum_mengonfirmasi_tidak_menghasilkan_arus_kas_keluar(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();
        $reservasi = $this->reservasiRefundDisetujui($pelangganId, $invoice, '1000000.00');

        $this->bindGateway(['refund_id' => 'RF-PENDING', 'status' => 'pending']);

        $ditolak = null;

        try {
            $this->reservasiService()->eksekusi($this->eksektorLain(), $this->lembagaId, $reservasi);
        } catch (CustomerCreditException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Penyedia yang belum mengonfirmasi harus memblokir pengembalian.');

        $this->assertSame(0, $this->jumlahMutasiRefund(), 'Tidak boleh ada mutasi pengembalian.');
        $this->assertSame(
            0,
            $this->jumlahJurnalPengembalian(),
            'Tidak boleh ada jurnal pengembalian.',
        );
        $this->assertSame(
            CustomerCreditReservation::STATUS_DISETUJUI,
            (string) $reservasi->fresh()->status,
            'Dana harus tetap terkunci di reservasi sampai hasilnya diketahui.',
        );
        $this->assertTrue(
            Desimal::samaDengan(
                $this->saldoService()->saldo($this->lembagaId, $pelangganId)['posted'],
                '1000000.00',
            ),
            'Saldo kewajiban tidak boleh berubah sebelum konfirmasi.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Pemisahan tugas
    // ═══════════════════════════════════════════════════════════════════

    public function test_pemohon_tidak_boleh_mengeksekusi_pengembalian_sendiri(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();

        $reservasi = $this->reservasiService()->ajukan(
            $this->pemohon, $this->lembagaId, $pelangganId,
            CustomerCreditReservation::TIPE_REFUND, '1000000.00',
            (string) $invoice->id, 'cc:reservasi:refund:self',
        );

        $disetujui = $this->reservasiService()->setujui(
            $this->makeManager(), $this->lembagaId, $reservasi,
        );

        $ditolak = null;

        try {
            $this->reservasiService()->eksekusi($this->pemohon, $this->lembagaId, $disetujui);
        } catch (CustomerCreditAuthorizationException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Pemohon sendiri tidak boleh mengeksekusi pengembaliannya.');
        $this->assertSame(0, $this->jumlahMutasiRefund());
        $this->assertSame(
            CustomerCreditReservation::STATUS_DISETUJUI,
            (string) $disetujui->fresh()->status,
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Fail-closed
    // ═══════════════════════════════════════════════════════════════════

    public function test_tanpa_pemetaan_akun_kewajiban_pengembalian_diblokir(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();
        $reservasi = $this->reservasiRefundDisetujui($pelangganId, $invoice, '1000000.00');

        // Pemetaan akun kendali dicabut (M-12).
        DB::table('lembaga')->where('id', $this->lembagaId)->update([
            'customer_credit_liability_coa_id' => null,
        ]);

        $ditolak = null;

        try {
            $this->reservasiService()->eksekusi($this->eksektorLain(), $this->lembagaId, $reservasi);
        } catch (\Throwable $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Tanpa pemetaan akun kewajiban, pengembalian harus diblokir.');
        $this->assertSame(0, $this->jumlahMutasiRefund());
        $this->assertSame(
            0,
            $this->jumlahJurnalPengembalian(),
            'Tidak boleh ada jurnal pengembalian tanpa pemetaan akun yang sah.',
        );
    }

    public function test_tanpa_akun_kas_bank_pengembalian_diblokir(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();
        $reservasi = $this->reservasiRefundDisetujui($pelangganId, $invoice, '1000000.00');

        // Tidak ada akun kas/bank yang bisa dipakai.
        Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->lembagaId)
            ->whereIn('kode', ['1101', '1102'])
            ->update(['is_aktif' => false]);

        $ditolak = null;

        try {
            $this->reservasiService()->eksekusi($this->eksektorLain(), $this->lembagaId, $reservasi);
        } catch (CustomerCreditBlockedException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Tanpa akun kas/bank, pengembalian harus diblokir.');
        $this->assertSame(0, $this->jumlahMutasiRefund());
    }

    public function test_nominal_melebihi_pembayaran_yang_diterima_pada_invoice_sumber_ditolak(): void
    {
        [$pelangganId, $faskesId] = $this->siapkanKelebihanBayar();

        // Invoice kedua milik pelanggan yang sama, tetapi pembayaran yang
        // diterimanya lebih kecil daripada kewajiban yang mau dikembalikan.
        [$invoiceKecil] = $this->makeInvoiceTerakruTerbayar(5_000_000, 500_000, '2026-03-12', $faskesId);

        $reservasi = $this->reservasiService()->ajukan(
            $this->pemohon, $this->lembagaId, $pelangganId,
            CustomerCreditReservation::TIPE_REFUND, '1000000.00',
            (string) $invoiceKecil->id, 'cc:reservasi:refund:lebih',
        );

        $disetujui = $this->reservasiService()->setujui($this->makeManager(), $this->lembagaId, $reservasi);

        $ditolak = null;

        try {
            $this->reservasiService()->eksekusi($this->eksektorLain(), $this->lembagaId, $disetujui);
        } catch (CustomerCreditException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Refund melebihi pembayaran yang diterima harus ditolak.');
        $this->assertSame(0, $this->jumlahMutasiRefund());
    }

    public function test_reservasi_refund_wajib_menunjuk_invoice_sumber_dana(): void
    {
        [$pelangganId] = $this->siapkanKelebihanBayar();

        $ditolak = null;

        try {
            $this->reservasiService()->ajukan(
                $this->pemohon, $this->lembagaId, $pelangganId,
                CustomerCreditReservation::TIPE_REFUND, '1000000.00',
                null, 'cc:reservasi:refund:tanpa-invoice',
            );
        } catch (CustomerCreditException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Reservasi refund tanpa invoice sumber dana harus ditolak.');
        $this->assertDatabaseCount('customer_credit_reservation', 0);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Idempotensi
    // ═══════════════════════════════════════════════════════════════════

    public function test_eksekusi_ganda_tidak_menggandakan_mutasi_maupun_jurnal(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();
        $reservasi = $this->reservasiRefundDisetujui($pelangganId, $invoice, '1000000.00');

        $eksektor = $this->eksektorLain();

        $this->reservasiService()->eksekusi($eksektor, $this->lembagaId, $reservasi);

        $ditolak = null;

        try {
            $this->reservasiService()->eksekusi($eksektor, $this->lembagaId, $reservasi);
        } catch (CustomerCreditException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Pengembalian yang sudah dieksekusi tidak boleh dieksekusi lagi.');
        $this->assertSame(1, $this->jumlahMutasiRefund());
        $this->assertSame(1, $this->jumlahJurnalPengembalian());
        $this->assertTrue(
            Desimal::samaDengan(
                $this->saldoService()->saldo($this->lembagaId, $pelangganId)['posted'],
                '0.00',
            ),
            'Saldo tidak boleh menjadi negatif karena eksekusi ganda.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    private function reservasiService(): CustomerCreditReservationService
    {
        return app(CustomerCreditReservationService::class);
    }

    private function saldoService(): CustomerCreditSaldoService
    {
        return app(CustomerCreditSaldoService::class);
    }

    /**
     * Akun eksekutor yang **bukan** pemohon.
     */
    private function eksektorLain(): AkunPengguna
    {
        return $this->makeStaff();
    }

    /**
     * Skenario kelebihan bayar: invoice 5.000.000 dibayar 6.000.000.
     *
     * @return array{0: string, 1: string, 2: Invoice} id pelanggan, id faskes, invoice sumber
     */
    private function siapkanKelebihanBayar(): array
    {
        $faskesId = $this->makeFaskes()->id;

        [$invoice] = $this->makeInvoiceTerakruTerbayar(5_000_000, 6_000_000, '2026-03-10', $faskesId);

        $pelangganId = (string) CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->lembagaId)
            ->where('faskes_id', $faskesId)
            ->value('id');

        $this->assertNotNull($pelangganId, 'Kelebihan bayar harus tercatat sebagai kewajiban kredit pelanggan.');

        return [$pelangganId, $faskesId, $invoice];
    }

    /**
     * Reservasi refund yang sudah disetujui.
     */
    private function reservasiRefundDisetujui(
        string $pelangganId,
        Invoice $invoice,
        string $nominal,
        string $kunci = 'cc:reservasi:refund:1',
    ): CustomerCreditReservation {
        $reservasi = $this->reservasiService()->ajukan(
            $this->pemohon, $this->lembagaId, $pelangganId,
            CustomerCreditReservation::TIPE_REFUND, $nominal,
            (string) $invoice->id, $kunci,
        );

        return $this->reservasiService()->setujui($this->makeManager(), $this->lembagaId, $reservasi);
    }

    /**
     * Jumlah mutasi pengembalian dana pada tenant uji.
     */
    private function jumlahMutasiRefund(): int
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->lembagaId)
            ->where('tipe', CustomerCreditMutation::TIPE_REFUND)
            ->count();
    }

    /**
     * Jumlah jurnal pengembalian dana pada tenant uji.
     *
     * Setiap mutasi wajib punya satu jurnal (M-7), jadi kedua angka ini
     * ought bergeser bersama.
     */
    private function jumlahJurnalPengembalian(): int
    {
        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->lembagaId)
            ->where('tipe', CustomerCreditMutation::TIPE_REFUND)
            ->get();

        return $mutasi->filter(
            fn ($m) => JurnalUmum::withoutGlobalScope('lembaga')
                ->whereKey((string) $m->jurnal_umum_id)
                ->exists()
        )->count();
    }

    /**
     * Ganti penyedia pembayaran dengan stub yang mengembalikan hasil
     * terkontrol.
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
