<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\Lembaga;
use App\Models\Pks;
use App\Models\SiklusAkreditasi;
use App\Services\Keuangan\SettlementJournalService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Batch C.2B — C2B-07: tanggal transaksi bank melalui endpoint "Buat Jurnal
 * Bank Masuk".
 *
 * Yang diuji:
 *
 *   - Finance bisa mencantumkan tanggal transaksi bank yang terverifikasi
 *     dari rekening koran; jurnal memakai tanggal itu, bukan tanggal
 *     verifikasi bukti.
 *   - Tanggal transaksi tanpa bukti yang ditunjuk **ditolak** — tanggal itu
 *     menempel pada satu bukti pembayaran.
 *   - Tanggal di masa depan **ditolak** dan tidak menghasilkan jurnal.
 *
 * @group batch-c2b
 */
class VerifiedBankDateApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function actingAsKeuangan(): static
    {
        return $this->actingAs(AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail(), 'sanctum');
    }

    /**
     * Invoice + bukti pembayaran diterima pada lemma user keuangan.
     *
     * @return array{0: Invoice, 1: BuktiPembayaran}
     */
    private function invoiceDenganBukti(): array
    {
        $user = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();
        $lembaga = Lembaga::findOrFail($user->lembaga_id);
        $faskes = AkunPengguna::whereNotNull('faskes_id')->first()?->faskes;

        $siklus = SiklusAkreditasi::create([
            'id' => (string) Str::uuid(),
            'faskes_id' => $faskes->id,
            'lembaga_id' => $lembaga->id,
            'tanggal_pengajuan' => now()->subMonth()->toDateString(),
            'status' => 'aktif',
            'status_kelengkapan' => 'lengkap',
            'created_at' => now()->subMonth(),
        ]);

        $pks = Pks::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'nomor_pks' => 'PKS/UJI/'.Str::upper(Str::random(6)),
            'status' => Pks::STATUS_DISETUJUI,
            'tanggal_disetujui' => now()->subMonth()->toDateString(),
        ]);

        $invoice = Invoice::create([
            'id' => (string) Str::uuid(),
            'pks_id' => $pks->id,
            'siklus_id' => $siklus->id,
            'nomor_invoice' => 'INV/UJI/'.Str::upper(Str::random(6)),
            'total_tagihan' => 5_000_000,
            'status' => Invoice::STATUS_BELUM_BAYAR,
            'diterbitkan_pada' => now()->subMonth()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
        ]);

        $bukti = BuktiPembayaran::create([
            'id' => (string) Str::uuid(),
            'invoice_id' => $invoice->id,
            'submitted_by' => $user->id,
            'diverifikasi_oleh' => $user->id,
            'nominal' => 5_000_000,
            'metode' => BuktiPembayaran::METODE_TRANSFER,
            'status_verifikasi' => BuktiPembayaran::STATUS_DITERIMA,
            'path_bukti' => 'uji/bank-masuk.pdf',
            'tanggal_submit' => now()->subDays(3)->toDateString(),
            'tanggal_verifikasi' => now()->subDay()->toDateString(),
            'nomor_referensi' => 'TRX-'.Str::upper(Str::random(6)),
        ]);

        return [$invoice, $bukti];
    }

    public function test_bank_masuk_memakai_tanggal_transaksi_bank_yang_diverifikasi(): void
    {
        [$invoice, $bukti] = $this->invoiceDenganBukti();
        $tanggalTransaksi = now()->subDays(5)->toDateString();

        $resp = $this->actingAsKeuangan()
            ->postJson('/api/keuangan/settlement/bank-masuk', [
                'invoice_id' => $invoice->id,
                'bukti_id' => $bukti->id,
                'tanggal_transaksi' => $tanggalTransaksi,
            ]);

        $resp->assertOk();
        $this->assertSame(1, $resp->json('data.created_count'));

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
            ->where('ref_id', $bukti->id)
            ->first();

        $this->assertNotNull($jurnal);
        $this->assertSame(
            $tanggalTransaksi,
            $jurnal->tanggal->toDateString(),
            'Jurnal harus memakai tanggal transaksi bank yang dicantumkan.'
        );
    }

    public function test_bank_masuk_menolak_tanggal_transaksi_tanpa_bukti_yang_ditunjuk(): void
    {
        [$invoice] = $this->invoiceDenganBukti();

        $resp = $this->actingAsKeuangan()
            ->postJson('/api/keuangan/settlement/bank-masuk', [
                'invoice_id' => $invoice->id,
                'tanggal_transaksi' => now()->subDays(5)->toDateString(),
            ]);

        $resp->assertStatus(422);
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Tanpa bukti yang ditunjuk, tidak boleh ada jurnal.'
        );
    }

    public function test_bank_masuk_menolak_tanggal_transaksi_di_masa_depan(): void
    {
        [$invoice, $bukti] = $this->invoiceDenganBukti();

        $resp = $this->actingAsKeuangan()
            ->postJson('/api/keuangan/settlement/bank-masuk', [
                'invoice_id' => $invoice->id,
                'bukti_id' => $bukti->id,
                'tanggal_transaksi' => now()->addDay()->toDateString(),
            ]);

        $resp->assertStatus(422);
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Tanggal di masa depan tidak boleh menghasilkan jurnal.'
        );
    }
}
