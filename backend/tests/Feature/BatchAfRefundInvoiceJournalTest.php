<?php

namespace Tests\Feature;

use App\Exceptions\RefundException;
use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\MenuAction;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\PeriodeTutupService;
use App\Services\Keuangan\RefundInvoiceJournalService;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Payment\FakeGateway;
use App\Services\Payment\PaymentGatewayInterface;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Refund\RefundApprovalService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\AktorUji;
use Tests\TestCase;

/**
 * Batch AF — AF-05: pengembalian dana tingkat invoice harus berbukukan.
 *
 * Arah yang disetujui: pengembalian atas invoice yang masih valid dan
 * piutangnya masih bisa ditagih dicatat `Dr Piutang Usaha / Cr Kas-Bank`,
 * dengan akun diambil dari jurnal invoice itu sendiri.
 *
 * Yang diuji:
 *
 *   - refund atas invoice yang pembayarannya sudah posted di buku besar
 *     menghasilkan jurnal pengembalian yang seimbang dan deterministik
 *     (satu refund = satu jurnal);
 *   - jurnal pengembalian mengembalikan posisi piutang: sisa piutang
 *     invoice bertambah sebesar nominal yang dikembalikan, dan status
 *     invoice kembali menjadi piutang aktif;
 *   - refund yang tidak punya bukti buku besar yang cukup **tidak**
 *     menghasilkan jurnal (dana keluar tanpa jejak jurnal lebih jujur
 *     daripada jurnal yang tidak bisa dipertanggungjawabkan);
 *   - refund ke periode yang sudah tertutup **ditolak** sebelum uang
 *     dikirim ke penyedia pembayaran.
 */
class BatchAfRefundInvoiceJournalTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const AKTOR = AktorUji::ID;

    private AkunPengguna $pemohon;

    private AkunPengguna $eksektor;

    /** Jumlah panggilan ke penyedia pembayaran — dipakai stub gateway. */
    public int $jumlahPanggilanGateway = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeLembaga('Lembaga AF Refund');
        $this->makeStandardCoa();

        $role = $this->buatPeran([
            RefundApprovalService::AKSI_AJUKAN,
            RefundApprovalService::AKSI_KEPUTUSAN,
        ]);

        $this->pemohon = $this->buatAkun('AF Pemohon', $role);
        $this->eksektor = $this->buatAkun('AF Eksektor', $role);

        $this->bindGateway();
    }

    // ═══════════════════════════════════════════════════════════════════
    // Kasus yang didukung
    // ═══════════════════════════════════════════════════════════════════

    public function test_refund_invoice_yang_sudah_terbayar_membuat_jurnal_piutang_kas(): void
    {
        $invoice = $this->siapkanInvoiceTerbayar(5_000_000);
        $refund = $this->siapkanRefund($invoice, 2_000_000);

        app(RefundApprovalService::class)->execute($this->eksektor, $refund);

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', RefundInvoiceJournalService::REF_REFUND_INVOICE)
            ->where('ref_id', (string) $refund->id)
            ->first();

        $this->assertNotNull($jurnal, 'Pengembalian yang didukung harus menghasilkan jurnal umum.');
        $this->assertSame(2_000_000.0, (float) $jurnal->total_debit);
        $this->assertSame(2_000_000.0, (float) $jurnal->total_kredit);

        $details = $jurnal->details()->get();

        $piutang = $details->first(fn ($d) => (float) $d->debit > 0);
        $kas = $details->first(fn ($d) => (float) $d->kredit > 0);

        $this->assertSame(
            $this->coa('1105')->id,
            (string) $piutang->coa_id,
            'Akun yang didebit harus piutang usaha invoice yang sama.',
        );
        $this->assertSame(2_000_000.0, (float) $piutang->debit);

        $this->assertSame(
            $this->coa('1102')->id,
            (string) $kas->coa_id,
            'Akun yang dikredit harus rekening kas/bank penerimaan invoice yang sama.',
        );
        $this->assertSame(2_000_000.0, (float) $kas->kredit);
    }

    public function test_jurnal_refund_mengembalikan_piutang_yang_bisa_ditagih_lagi(): void
    {
        $invoice = $this->siapkanInvoiceTerbayar(5_000_000);
        $refund = $this->siapkanRefund($invoice, 2_000_000);

        $this->assertSame(0.0, (float) $invoice->sisaTagihan(), 'Invoice yang lunas tidak punya sisa piutang.');

        app(RefundApprovalService::class)->execute($this->eksektor, $refund);

        $invoice->refresh();

        $this->assertSame(
            2_000_000.0,
            (float) $invoice->sisaTagihan(),
            'Piutang yang dikembalikan harus bisa ditagih lagi.',
        );
        $this->assertSame(
            Invoice::STATUS_SEBAGIAN,
            $invoice->status,
            'Invoice yang dibayar sebagian kembali ke status piutang aktif.',
        );
        $this->assertSame(
            3_000_000.0,
            (float) $invoice->totalDiterima(),
            'Kas yang benar-benar diterima berkurang sebesar nominal yang dikembalikan.',
        );

        // Buku besar harus kalau: piutang kembali ber saldo debit.
        $piutang = $this->coa('1105')->id;
        $kas = $this->coa('1102')->id;

        $saldoPiutang = (float) DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum_detail.coa_id', $piutang)
            ->selectRaw('COALESCE(SUM(jurnal_umum_detail.debit), 0) - COALESCE(SUM(jurnal_umum_detail.kredit), 0) AS saldo')
            ->value('saldo');

        $saldoKas = (float) DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum_detail.coa_id', $kas)
            ->selectRaw('COALESCE(SUM(jurnal_umum_detail.debit), 0) - COALESCE(SUM(jurnal_umum_detail.kredit), 0) AS saldo')
            ->value('saldo');

        $this->assertSame(2_000_000.0, $saldoPiutang, 'Saldo piutang di buku besar harus sama dengan sisa piutang subledger.');
        $this->assertSame(3_000_000.0, $saldoKas, 'Saldo kas di buku besar harus sama dengan kas yang benar-benar ada.');
    }

    public function test_satu_refund_hanya_membuat_satu_jurnal(): void
    {
        $invoice = $this->siapkanInvoiceTerbayar(5_000_000);
        $refund = $this->siapkanRefund($invoice, 1_000_000);

        $layanan = app(RefundInvoiceJournalService::class);

        $pertama = $layanan->catat($invoice, $refund, '1000000.00', (string) session('lembaga_id'), self::AKTOR);
        $kedua = $layanan->catat($invoice, $refund, '1000000.00', (string) session('lembaga_id'), self::AKTOR);

        $this->assertNotNull($pertama);
        $this->assertSame($pertama->id, $kedua->id, 'Pemanggilan berulang tidak boleh membuat jurnal kedua.');

        $jumlah = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', RefundInvoiceJournalService::REF_REFUND_INVOICE)
            ->where('ref_id', (string) $refund->id)
            ->count();

        $this->assertSame(1, $jumlah);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Kasus yang TIDAK didukung — tidak boleh membuat jurnal
    // ═══════════════════════════════════════════════════════════════════

    public function test_refund_tanpa_jurnal_penerimaan_kas_tidak_membuat_jurnal(): void
    {
        $invoice = $this->siapkanInvoiceTerakru(5_000_000);
        $refund = $this->siapkanRefund($invoice, 1_000_000);

        app(RefundApprovalService::class)->execute($this->eksektor, $refund);

        $jumlah = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', RefundInvoiceJournalService::REF_REFUND_INVOICE)
            ->count();

        $this->assertSame(
            0,
            $jumlah,
            'Tanpa bukti penerimaan kas di buku besar, pengembalian tidak boleh membuat jurnal.',
        );
    }

    public function test_refund_yang_melebihi_kas_diterima_tidak_membuat_jurnal(): void
    {
        $invoice = $this->siapkanInvoiceTerbayar(5_000_000);
        $refund = $this->siapkanRefund($invoice, 9_000_000);

        app(RefundApprovalService::class)->execute($this->eksektor, $refund);

        $jumlah = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', RefundInvoiceJournalService::REF_REFUND_INVOICE)
            ->count();

        $this->assertSame(
            0,
            $jumlah,
            'Refund yang melebihi kas diterima tidak boleh membukukan pengembalian fiktif.',
        );
    }

    public function test_refund_ke_periode_yang_sudah_ditutup_ditolak_sebelum_uang_dikirim(): void
    {
        $invoice = $this->siapkanInvoiceTerbayar(5_000_000);
        $refund = $this->siapkanRefund($invoice, 1_000_000);

        // November 2026 sudah selesai, jadi periodenya boleh ditutup.
        $tutup = app(PeriodeTutupService::class)->tutup(2026, 11, self::AKTOR, 'Tutup periode uji.');

        $this->assertTrue($tutup['success'], (string) ($tutup['error'] ?? ''));

        // Eksekusi dipatok di November 2026 — periode yang baru saja ditutup.
        $this->travelTo(Carbon::parse('2026-11-20 10:00:00'));

        $exception = null;

        try {
            app(RefundApprovalService::class)->execute($this->eksektor, $refund);
        } catch (RefundException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception, 'Refund ke periode tertutup harus ditolak.');
        $this->assertStringContainsString('ditutup', $exception->getMessage());

        $this->assertSame(
            0,
            $this->jumlahPanggilanGateway,
            'Penyedia pembayaran tidak boleh dipanggil kalau jurnal tidak bisa dibuat.',
        );

        $refund->refresh();
        $this->assertSame(
            RefundRequest::STATUS_APPROVED,
            $refund->status,
            'Refund yang ditolak tidak boleh berubah status.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Invoice terakru: jurnal pengakuan pendapatan sudah ada, tapi
     * pembayaran belum pernah dibukukan di buku besar.
     */
    private function siapkanInvoiceTerakru(float $total): Invoice
    {
        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, $total);

        app(AccrualJournalService::class)->recordPendapatanInvoice($invoice, self::AKTOR);

        return $invoice->fresh();
    }

    /**
     * Invoice terakru **dan** lunas di buku besar: jurnal pengakuan
     * pendapatan dan jurnal penerimaan kas sama-sama sudah posted.
     */
    private function siapkanInvoiceTerbayar(float $total): Invoice
    {
        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, $total, '2026-03-10', Invoice::STATUS_LUNAS);

        app(AccrualJournalService::class)->recordPendapatanInvoice($invoice, self::AKTOR);

        $bukti = $this->makeBukti($invoice, $total);

        app(SettlementJournalService::class)->recordArBankMasuk(
            $invoice,
            $this->coa('1102')->id,
            self::AKTOR,
            (string) $bukti->id,
        );

        return $invoice->fresh();
    }

    private function siapkanRefund(Invoice $invoice, float $nominal): RefundRequest
    {
        $refund = RefundRequest::create([
            'invoice_id' => $invoice->id,
            'requested_by' => $this->pemohon->id,
            'alasan' => 'Uji AF: pengembalian dana.',
            'nominal' => $nominal,
            'status' => RefundRequest::STATUS_REQUESTED,
        ]);

        app(RefundApprovalService::class)->approve($this->eksektor, $refund, 'Disetujui untuk uji.');

        return $refund->fresh();
    }

    private function coa(string $kode): Coa
    {
        return Coa::withoutGlobalScope('lembaga')->where('kode', $kode)->firstOrFail();
    }

    private function buatPeran(array $aksi): Role
    {
        $role = Role::firstOrCreate(
            ['nama_role' => 'Peran AF Refund'],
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

    private function buatAkun(string $nama, Role $role): AkunPengguna
    {
        $id = (string) Str::uuid();

        DB::table('akun_pengguna')->insert([
            'id' => $id,
            'role_id' => $role->id,
            'nama' => $nama,
            'username' => Str::lower(Str::random(8)),
            'email' => Str::lower(Str::random(8)).'@af.test',
            'password_hash' => bcrypt('password'),
            'status_akun' => 'Aktif',
            'failed_login_attempts' => 0,
            'lembaga_id' => session('lembaga_id'),
            'created_at' => now(),
        ]);

        $akun = AkunPengguna::withoutGlobalScope('lembaga')->findOrFail($id);
        $akun->lembagas()->syncWithoutDetaching([session('lembaga_id')]);

        return $akun;
    }

    /**
     * Gateway palsu yang mencatat jumlah panggilan.
     */
    private function bindGateway(): void
    {
        $test = $this;

        $stub = new class($test) extends FakeGateway
        {
            public function __construct(private object $test) {}

            public function refund(Invoice $invoice, float $amount): array
            {
                $this->test->jumlahPanggilanGateway++;

                return ['status' => 'processed', 'refund_id' => 'rfnd-uji-af'];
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
