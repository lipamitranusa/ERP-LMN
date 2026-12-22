<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\AuditTrail;
use App\Models\BuktiPembayaran;
use App\Models\Invoice;
use App\Models\Lembaga;
use App\Models\PaymentSetting;
use App\Models\Pks;
use App\Models\SiklusAkreditasi;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Keuangan\TanggalTransaksiBankService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Batch C.2B — C2B-07: tanggal transaksi bank dari notifikasi penyedia.
 *
 * Notifikasi pembayaran menyebut waktu transaksi bank. Waktu itu adalah
 * tanggal akuntansi yang terverifikasi (ADR-15) — bukan tanggal hari ini
 * dan bukan stempel waktu saat notifikasi diproses.
 *
 * @group batch-c2b
 */
class VerifiedBankDateGatewayWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        PaymentSetting::updateOrCreate(
            ['kategori' => 'midtrans', 'kunci' => 'server_key'],
            ['nilai' => 'test-server-key-for-unit-tests', 'label' => 'Server Key', 'tipe' => 'password', 'options' => null]
        );
        PaymentSetting::updateOrCreate(
            ['kategori' => 'gateway', 'kunci' => 'enabled'],
            ['nilai' => '1', 'label' => 'Payment Gateway Aktif', 'tipe' => 'boolean', 'options' => null]
        );
        PaymentSetting::updateOrCreate(
            ['kategori' => 'gateway', 'kunci' => 'driver'],
            ['nilai' => 'midtrans', 'label' => 'Gateway Pembayaran', 'tipe' => 'select', 'options' => null]
        );

        Http::fake([
            'api.sandbox.midtrans.com/v2/*/status' => function (ClientRequest $request) {
                preg_match('#/v2/(.+)/status#', $request->url(), $m);

                return Http::response([
                    'order_id' => $m[1] ?? 'unknown',
                    'status_code' => '200',
                    'transaction_status' => 'settlement',
                    'gross_amount' => '5000000.00',
                    'va_numbers' => [['va_number' => 'FAKE-VA-1234567890']],
                ]);
            },
        ]);
    }

    private function createInvoiceWithVa(): Invoice
    {
        $user = AkunPengguna::where('email', 'optima@gmail.com')->firstOrFail();
        $faskes = $user->faskes;
        $lembaga = Lembaga::where('id', $user->lembaga_id)->first() ?? Lembaga::first();

        $siklus = SiklusAkreditasi::create([
            'id' => (string) Str::uuid(),
            'faskes_id' => $faskes->id,
            'lembaga_id' => $lembaga->id,
            'tanggal_pengajuan' => now()->subMonth()->toDateString(),
            'status' => 'menunggu_dokumen',
            'status_kelengkapan' => 'lengkap',
            'created_at' => now()->subMonth(),
        ]);

        $pks = Pks::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'nomor_pks' => 'PKS/TEST/VA',
            'status' => Pks::STATUS_DISETUJUI,
            'tanggal_disetujui' => now()->subMonth()->toDateString(),
        ]);

        return Invoice::create([
            'id' => (string) Str::uuid(),
            'pks_id' => $pks->id,
            'siklus_id' => $siklus->id,
            'nomor_invoice' => 'INV/WEBHOOK/'.Str::upper(Str::random(4)),
            'dibuat_oleh' => $user->id,
            'total_tagihan' => 5_000_000,
            'status' => Invoice::STATUS_BELUM_BAYAR,
            'metode_pembayaran' => BuktiPembayaran::METODE_VA,
            'payment_reference' => 'FAKE-VA-1234567890',
            'payment_expired_at' => now()->addHours(24),
            'diterbitkan_pada' => now()->subMonth(),
            'due_date' => now()->addDays(30)->toDateString(),
        ]);
    }

    public function test_notifikasi_penyedia_menyimpan_tanggal_transaksi_bank(): void
    {
        $invoice = $this->createInvoiceWithVa();
        $serverKey = 'test-server-key-for-unit-tests';
        $orderId = $invoice->nomor_invoice;
        $statusCode = '200';
        $grossAmount = '5000000.00';
        $signature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

        $tanggalTransaksi = now()->subDays(2)->toDateString();

        $resp = $this->postJson('/api/invoice/webhook/midtrans', [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'transaction_status' => 'settlement',
            'gross_amount' => $grossAmount,
            'settlement_time' => $tanggalTransaksi.'T10:15:00+07:00',
        ], [
            'X-Midtrans-Signature' => $signature,
        ]);

        $resp->assertOk();

        $bukti = BuktiPembayaran::where('invoice_id', $invoice->id)->first();
        $this->assertNotNull($bukti, 'Notifikasi settlement harus membuat bukti pembayaran.');

        $jejak = AuditTrail::where('aksi', TanggalTransaksiBankService::AKSI_TERVERIFIKASI)
            ->where('target_id', $bukti->id)
            ->first();

        $this->assertNotNull($jejak, 'Waktu transaksi dari penyedia harus dicatat sebagai tanggal transaksi bank.');
        $this->assertSame(
            $tanggalTransaksi,
            $jejak->data_sesudah['tanggal'] ?? null,
            'Tanggal transaksi harus mengikuti waktu yang dilaporkan penyedia.'
        );
        $this->assertSame(
            TanggalTransaksiBankService::SUMBER_GATEWAY,
            $jejak->data_sesudah['sumber'] ?? null,
        );
    }

    public function test_jurnal_settlement_memakai_tanggal_transaksi_dari_notifikasi_penyedia(): void
    {
        $invoice = $this->createInvoiceWithVa();
        $serverKey = 'test-server-key-for-unit-tests';
        $orderId = $invoice->nomor_invoice;
        $statusCode = '200';
        $grossAmount = '5000000.00';
        $signature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

        $tanggalTransaksi = now()->subDays(2)->toDateString();

        $this->postJson('/api/invoice/webhook/midtrans', [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'transaction_status' => 'settlement',
            'gross_amount' => $grossAmount,
            'settlement_time' => $tanggalTransaksi.'T10:15:00+07:00',
        ], [
            'X-Midtrans-Signature' => $signature,
        ])->assertOk();

        $bukti = BuktiPembayaran::where('invoice_id', $invoice->id)->firstOrFail();

        $hasil = app(SettlementJournalService::class)->recordArBankMasuk(
            $invoice,
            null,
            AkunPengguna::where('email', 'optima@gmail.com')->firstOrFail()->id,
        );

        $this->assertCount(1, $hasil['created'], (string) json_encode($hasil['errors']));
        $this->assertSame(
            $tanggalTransaksi,
            $hasil['created'][0]->tanggal->toDateString(),
            'Jurnal settlement harus memakai tanggal transaksi dari notifikasi penyedia.'
        );
    }
}
