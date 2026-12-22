<?php

namespace Tests\Feature;

use App\Exceptions\CustomerCreditException;
use App\Exceptions\RefundException;
use App\Models\AkunPengguna;
use App\Models\AuditTrail;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\MenuAction;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Services\Keuangan\CustomerCreditReservationService;
use App\Services\Keuangan\CustomerCreditSaldoService;
use App\Services\Keuangan\Desimal;
use App\Services\Payment\FakeGateway;
use App\Services\Payment\PaymentGatewayInterface;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Refund\RefundApprovalService;
use App\Services\Refund\RefundOperationLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2B — C2B-06: idempotensi dan pemulihan pengembalian dana.
 *
 * Dua sisi pengembalian dana tidak bisa berada dalam satu transaksi:
 * uang keluar di penyedia pembayaran, dan jurnal di database. Kalau proses
 * mati di antara keduanya, database tidak tahu apa pun tentang uang yang
 * sudah keluar — dan percobaan ulang akan mengirim uang **dua kali**.
 *
 * Yang diuji:
 *
 *   - Jejak percobaan ditulis di **transaksi sendiri** yang sudah
 *     ter-commit, jadi tetap ada meski proses mati di tengah jalan.
 *   - Hasil yang **tidak diketahui** (penyedia time-out) menahan
 *     percobaan berikutnya: uang mungkin sudah keluar, jadi pengembalian
 *     tidak boleh diulang sebelum direkonsiliasi.
 *   - Penolakan **pasti** dari penyedia melepas kunci: uang dipastikan
 *     belum keluar, jadi percobaan ulang aman.
 *   - Kegagalan **sebelum** panggilan ke penyedia juga melepas kunci.
 *   - Keberhasilan menghasilkan tepat satu entri ledger dan tepat satu
 *     jejak konfirmasi — berapa kali pun percobaan diulang.
 *
 * @group batch-c2b
 */
class RefundIdempotencyRecoveryTest extends TestCase
{
    use AccountingFixtures;
    use CustomerCreditWorkflowFixtures;
    use RefreshDatabase;

    private string $lembagaId;

    /** Pemohon refund invoice. */
    private AkunPengguna $pemohon;

    /** Eksekutor refund invoice. */
    private AkunPengguna $eksektor;

    /** Pemohon reservasi kredit pelanggan. */
    private AkunPengguna $pemohonKredit;

    protected function setUp(): void
    {
        parent::setUp();

        $lembaga = $this->siapkanTenantC2A('Lembaga Uji C.2B Pemulihan');
        $this->lembagaId = (string) $lembaga->id;

        $role = $this->buatPeranRefund();
        $this->pemohon = $this->buatAkunRefund('Uji C.2B Pemohon', $role);
        $this->eksektor = $this->buatAkunRefund('Uji C.2B Eksektor', $role);

        $this->pemohonKredit = $this->makeStaff();
    }

    // ═══════════════════════════════════════════════════════════════════
    // Jalur refund invoice
    // ═══════════════════════════════════════════════════════════════════

    public function test_penyedia_yang_timed_out_menahan_percobaan_ulang(): void
    {
        $refund = $this->refundDisetujui();

        $this->bindGateway(exception: new \RuntimeException('koneksi ke penyedia Putus'));

        $ditolak = null;

        try {
            app(RefundApprovalService::class)->execute($this->eksektor, $refund);
        } catch (RefundException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Penyedia yang time-out harus menolak eksekusi.');
        $this->assertSame(
            RefundRequest::STATUS_APPROVED,
            (string) $refund->fresh()->status,
            'Status refund tidak boleh berubah bila hasilnya belum diketahui.',
        );
        $this->assertSame(0, $this->jumlahLedgerRefund(), 'Tidak boleh ada entri ledger.');

        // Jejak percobaan harus **bertahan** di luar transaksi yang
        // dibatalkan — inilah yang membuat pemulihan berikutnya tahu bahwa
        // uang mungkin sudah keluar.
        $this->assertSame(
            1,
            $this->jejakLedger(RefundOperationLedger::AKSI_DIMULAI, 'refund_request', (string) $refund->id),
            'Jejak percobaan harus ditulis dan bertahan.',
        );
        $this->assertSame(
            1,
            $this->jejakLedger(RefundOperationLedger::AKSI_TIDAK_PASTI, 'refund_request', (string) $refund->id),
            'Hasil yang tidak diketahui harus dicatat sebagai "tidak pasti".',
        );
    }

    public function test_percobaan_ulang_ditahan_setelah_hasil_tidak_diketahui(): void
    {
        $refund = $this->refundDisetujui();

        $this->bindGateway(exception: new \RuntimeException('koneksi ke penyedia Putus'));

        try {
            app(RefundApprovalService::class)->execute($this->eksektor, $refund);
        } catch (RefundException) {
            // Percobaan pertama gagal — yang diuji: percobaan kedua.
        }

        // Percobaan kedua: penyedia dipanggil lagi? Harusnya **tidak**.
        $panggil = 0;
        $this->bindGateway(callback: function () use (&$panggil): array {
            $panggil++;

            return ['refund_id' => 'RF-KEDUA', 'status' => 'processed'];
        });

        $ditolak = null;

        try {
            app(RefundApprovalService::class)->execute($this->eksektor, $refund);
        } catch (RefundException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Percobaan ulang setelah hasil tak diketahui harus ditolak.');
        $this->assertStringContainsString(
            'rekonsiliasi',
            (string) $ditolak,
            'Pesan penolakan harus menyebut perlunya rekonsiliasi dengan penyedia.',
        );
        $this->assertSame(0, $panggil, 'Penyedia tidak boleh dipanggil lagi setelah hasil tidak diketahui.');
        $this->assertSame(0, $this->jumlahLedgerRefund(), 'Tidak boleh ada entri ledger.');
    }

    public function test_penolakan_pasti_dari_penyedia_melepas_kunci_untuk_percobaan_ulang(): void
    {
        $refund = $this->refundDisetujui();

        $this->bindGateway(hasil: ['refund_id' => 'RF-DITOLAK', 'status' => 'failed']);

        $ditolak = null;

        try {
            app(RefundApprovalService::class)->execute($this->eksektor, $refund);
        } catch (RefundException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Penolakan pasti dari penyedia harus menolak eksekusi.');
        $this->assertSame(0, $this->jumlahLedgerRefund(), 'Tidak boleh ada entri ledger.');
        $this->assertSame(
            1,
            $this->jejakLedger(RefundOperationLedger::AKSI_GAGAL, 'refund_request', (string) $refund->id),
            'Penolakan pasti harus dicatat sebagai "gagal".',
        );

        // Uang dipastikan belum keluar — percobaan ulang harus boleh.
        $this->bindGateway(hasil: ['refund_id' => 'RF-HASIL', 'status' => 'processed']);

        $hasil = app(RefundApprovalService::class)->execute($this->eksektor, $refund);

        $this->assertSame(RefundRequest::STATUS_EXECUTED, (string) $hasil->status);
        $this->assertSame(1, $this->jumlahLedgerRefund(), 'Percobaan ulang yang berhasil membuat satu entri ledger.');
        $this->assertSame(
            1,
            $this->jejakLedger(RefundOperationLedger::AKSI_TERKONFIRMASI, 'refund_request', (string) $refund->id),
            'Percobaan yang berhasil harus dicatat sekali sebagai terkonfirmasi.',
        );
        $this->assertSame(
            2,
            $this->jejakLedger(RefundOperationLedger::AKSI_DIMULAI, 'refund_request', (string) $refund->id),
            'Percobaan kedua harus meninggalkan jejak percobaan sendiri.',
        );
    }

    public function test_kegagalan_sebelum_panggilan_ke_penyedia_melepas_kunci(): void
    {
        $refund = $this->refundDisetujui();

        // Penyedia tidak pernah dipanggil: execute ditolak di lapisan
        // verifikasi (aktor bukan anggota tenant).
        $this->bindGateway(hasil: ['refund_id' => 'RF-TIDAK-DIPAKAI', 'status' => 'processed']);

        $ditolak = null;

        try {
            app(RefundApprovalService::class)->execute($this->eksektorDariTenantLain(), $refund);
        } catch (\Throwable $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Aktor dari tenant lain harus ditolak.');

        // Tidak ada jejak percobaan: permintaan tidak pernah menyentuh
        // penyedia, jadi tidak ada yang perlu direkonsiliasi.
        $this->assertSame(
            0,
            $this->jejakLedger(RefundOperationLedger::AKSI_DIMULAI, 'refund_request', (string) $refund->id),
            'Permintaan yang ditolak sebelum dispatch tidak boleh meninggalkan jejak percobaan.',
        );
    }

    public function test_keberhasil_hanya_menghasilkan_satu_entri_ledger(): void
    {
        $refund = $this->refundDisetujui();

        $this->bindGateway(hasil: ['refund_id' => 'RF-SUKUN', 'status' => 'processed']);

        app(RefundApprovalService::class)->execute($this->eksektor, $refund);

        // Percobaan kedua: refund sudah berstatus `executed`, jadi harus
        // ditolak — dan crucially tidak boleh membuat entri ledger kedua.
        $ditolak = null;

        try {
            app(RefundApprovalService::class)->execute($this->eksektor, $refund);
        } catch (RefundException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Refund yang sudah dieksekusi tidak boleh dieksekusi lagi.');
        $this->assertSame(1, $this->jumlahLedgerRefund(), 'Refund ganda tidak boleh membuat entri ledger kedua.');
        $this->assertSame(
            1,
            $this->jejakLedger(RefundOperationLedger::AKSI_TERKONFIRMASI, 'refund_request', (string) $refund->id),
            'Jejak konfirmasi harus tetap satu.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Jalur kredit pelanggan
    // ═══════════════════════════════════════════════════════════════════

    public function test_kredit_pelanggan_yang_timed_out_menahan_percobaan_ulang(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();
        $reservasi = $this->reservasiRefundDisetujui($pelangganId, $invoice, '1000000.00');

        $this->bindGateway(exception: new \RuntimeException('koneksi ke penyedia Putus'));

        $ditolak = null;

        try {
            $this->reservasiService()->eksekusi($this->makeStaff(), $this->lembagaId, $reservasi);
        } catch (CustomerCreditException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Penyedia yang time-out harus memblokir pengembalian.');
        $this->assertSame(0, $this->jumlahMutasiRefund(), 'Tidak boleh ada mutasi pengembalian.');
        $this->assertSame(
            CustomerCreditReservation::STATUS_DISETUJUI,
            (string) $reservasi->fresh()->status,
            'Dana harus tetap terkunci sampai hasilnya diketahui.',
        );
        $this->assertSame(
            1,
            $this->jejakLedger(
                RefundOperationLedger::AKSI_TIDAK_PASTI,
                'CustomerCreditReservation',
                (string) $reservasi->id,
            ),
            'Hasil yang tidak diketahui harus dicatat sebagai "tidak pasti".',
        );

        // Percobaan kedua ditahan.
        $panggil = 0;
        $this->bindGateway(callback: function () use (&$panggil): array {
            $panggil++;

            return ['refund_id' => 'RF-KEDUA', 'status' => 'processed'];
        });

        $ditolak = null;

        try {
            $this->reservasiService()->eksekusi($this->makeStaff(), $this->lembagaId, $reservasi);
        } catch (CustomerCreditException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Percobaan ulang setelah hasil tak diketahui harus ditolak.');
        $this->assertSame(0, $panggil, 'Penyedia tidak boleh dipanggil lagi.');
        $this->assertSame(0, $this->jumlahMutasiRefund(), 'Tidak boleh ada mutasi pengembalian.');
        $this->assertTrue(
            Desimal::samaDengan(
                $this->saldoService()->saldo($this->lembagaId, $pelangganId)['posted'],
                '1000000.00',
            ),
            'Saldo kewajiban tidak boleh berubah sebelum ada konfirmasi.',
        );
    }

    public function test_kredit_pelanggan_yang_ditolak_pasti_boleh_dicoba_lagi(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();
        $reservasi = $this->reservasiRefundDisetujui($pelangganId, $invoice, '1000000.00');

        $this->bindGateway(hasil: ['refund_id' => 'RF-DITOLAK', 'status' => 'failed']);

        $ditolak = null;

        try {
            $this->reservasiService()->eksekusi($this->makeStaff(), $this->lembagaId, $reservasi);
        } catch (CustomerCreditException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Penolakan pasti harus memblokir pengembalian.');
        $this->assertSame(0, $this->jumlahMutasiRefund(), 'Tidak boleh ada mutasi pengembalian.');
        $this->assertSame(
            1,
            $this->jejakLedger(
                RefundOperationLedger::AKSI_GAGAL,
                'CustomerCreditReservation',
                (string) $reservasi->id,
            ),
            'Penolakan pasti harus dicatat sebagai "gagal".',
        );

        // Uang dipastikan belum keluar — percobaan ulang harus boleh.
        $this->bindGateway(hasil: ['refund_id' => 'RF-HASIL', 'status' => 'processed']);

        $hasil = $this->reservasiService()->eksekusi($this->makeStaff(), $this->lembagaId, $reservasi);

        $this->assertNotNull($hasil['jurnal'], 'Percobaan ulang yang berhasil harus membuat jurnal.');
        $this->assertSame(1, $this->jumlahMutasiRefund(), 'Percobaan ulang yang berhasil membuat satu mutasi.');
        $this->assertTrue(
            Desimal::samaDengan(
                $this->saldoService()->saldo($this->lembagaId, $pelangganId)['posted'],
                '0.00',
            ),
            'Saldo kewajiban harus nol setelah dana dikembalikan.',
        );
    }

    public function test_kredit_pelanggan_berhasil_hanya_menghasilkan_satu_mutasi(): void
    {
        [$pelangganId, , $invoice] = $this->siapkanKelebihanBayar();
        $reservasi = $this->reservasiRefundDisetujui($pelangganId, $invoice, '1000000.00');

        $this->bindGateway(hasil: ['refund_id' => 'RF-SUKUN', 'status' => 'processed']);

        $this->reservasiService()->eksekusi($this->makeStaff(), $this->lembagaId, $reservasi);

        $ditolak = null;

        try {
            $this->reservasiService()->eksekusi($this->makeStaff(), $this->lembagaId, $reservasi);
        } catch (CustomerCreditException $e) {
            $ditolak = $e->getMessage();
        }

        $this->assertNotNull($ditolak, 'Pengembalian yang sudah dieksekusi tidak boleh diulang.');
        $this->assertSame(1, $this->jumlahMutasiRefund(), 'Percobaan ganda tidak boleh menggandakan mutasi.');
        $this->assertSame(
            1,
            $this->jejakLedger(
                RefundOperationLedger::AKSI_TERKONFIRMASI,
                'CustomerCreditReservation',
                (string) $reservasi->id,
            ),
            'Jejak konfirmasi harus tetap satu.',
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
     * Skenario kelebihan bayar: invoice 5.000.000 dibayar 6.000.000.
     *
     * @return array{0: string, 1: string, 2: Invoice}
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
        string $kunci = 'cc:reservasi:refund:pemulihan',
    ): CustomerCreditReservation {
        $reservasi = $this->reservasiService()->ajukan(
            $this->pemohonKredit, $this->lembagaId, $pelangganId,
            CustomerCreditReservation::TIPE_REFUND, $nominal,
            (string) $invoice->id, $kunci,
        );

        return $this->reservasiService()->setujui($this->makeManager(), $this->lembagaId, $reservasi);
    }

    /**
     * Jumlah mutasi pengembalian dana kredit pelanggan.
     */
    private function jumlahMutasiRefund(): int
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->lembagaId)
            ->where('tipe', CustomerCreditMutation::TIPE_REFUND)
            ->count();
    }

    /**
     * Jumlah entri ledger refund tingkat invoice.
     */
    private function jumlahLedgerRefund(): int
    {
        return LedgerEntry::withoutGlobalScope('lembaga')
            ->where('tipe', LedgerEntry::TIPE_REFUND)
            ->count();
    }

    /**
     * Jumlah jejak ledger operasi dengan aksi tertentu.
     */
    private function jejakLedger(string $aksi, string $targetType, string $targetId): int
    {
        return AuditTrail::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->lembagaId)
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('aksi', $aksi)
            ->count();
    }

    /**
     * Refund invoice yang sudah disetujui dan siap dieksekusi.
     */
    private function refundDisetujui(): RefundRequest
    {
        $faskes = $this->makeFaskes();
        $siklus = $this->makeSiklus($faskes);
        $invoice = $this->makeInvoice($siklus, 5_000_000);

        $refund = RefundRequest::create([
            'invoice_id' => $invoice->id,
            'requested_by' => $this->pemohon->id,
            'alasan' => 'Faskes membayar dua kali untuk invoice yang sama.',
            'nominal' => 1_000_000,
            'status' => RefundRequest::STATUS_REQUESTED,
        ]);

        app(RefundApprovalService::class)->approve($this->eksektor, $refund, 'Catatan uji.');

        return $refund->fresh();
    }

    /**
     * Akun dari tenant lain — harus ditolak sebelum menyentuh penyedia.
     */
    private function eksektorDariTenantLain(): AkunPengguna
    {
        $lain = $this->makeLembaga('Lembaga Uji C.2B Pemulihan Lain');
        $role = $this->buatPeranRefund('Uji C.2B Refund Tenant Lain');

        $id = (string) Str::uuid();

        DB::table('akun_pengguna')->insert([
            'id' => $id,
            'role_id' => $role->id,
            'nama' => 'Uji C.2B Tenant Lain',
            'username' => Str::lower(Str::random(8)),
            'email' => Str::lower(Str::random(8)).'@c2b.test',
            'password_hash' => bcrypt('password'),
            'status_akun' => 'Aktif',
            'failed_login_attempts' => 0,
            'lembaga_id' => (string) $lain->id,
            'created_at' => now(),
        ]);

        return AkunPengguna::withoutGlobalScope('lembaga')->findOrFail($id);
    }

    private function buatPeranRefund(string $nama = 'Uji C.2B Refund Pemulihan'): Role
    {
        $role = Role::firstOrCreate(
            ['nama_role' => $nama],
            ['id' => (string) Str::uuid(), 'is_default' => false],
        );

        foreach ([RefundApprovalService::AKSI_AJUKAN, RefundApprovalService::AKSI_KEPUTUSAN] as $aksi) {
            $menuAction = MenuAction::firstOrCreate(
                ['modul' => RefundApprovalService::MODUL, 'action' => $aksi],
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

    private function buatAkunRefund(string $nama, Role $role): AkunPengguna
    {
        $id = (string) Str::uuid();

        DB::table('akun_pengguna')->insert([
            'id' => $id,
            'role_id' => $role->id,
            'nama' => $nama,
            'username' => Str::lower(Str::random(8)),
            'email' => Str::lower(Str::random(8)).'@c2b.test',
            'password_hash' => bcrypt('password'),
            'status_akun' => 'Aktif',
            'failed_login_attempts' => 0,
            'lembaga_id' => $this->lembagaId,
            'created_at' => now(),
        ]);

        return AkunPengguna::withoutGlobalScope('lembaga')->findOrFail($id);
    }

    /**
     * Ganti penyedia pembayaran dengan stub yang hasilnya terkontrol.
     *
     * Stub bisa mengembalikan hasil tertentu, melempar exception (meniru
     * time-out penyedia), atau mencatat berapa kali dipanggil.
     */
    private function bindGateway(
        array $hasil = ['refund_id' => 'RF-UJI', 'status' => 'processed'],
        ?\Throwable $exception = null,
        ?callable $callback = null,
    ): void {
        $stub = new class($hasil, $exception, $callback) extends FakeGateway
        {
            public function __construct(
                private array $hasilRefund,
                private ?\Throwable $exception,
                private $callback,
            ) {}

            public function refund(Invoice $invoice, float $amount): array
            {
                if ($this->callback !== null) {
                    return ($this->callback)($invoice, $amount);
                }

                if ($this->exception !== null) {
                    throw $this->exception;
                }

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
