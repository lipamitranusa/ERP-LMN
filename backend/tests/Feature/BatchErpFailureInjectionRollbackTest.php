<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\SiklusAkreditasi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\WorkflowFixtures;
use Tests\TestCase;

/**
 * Batch ERP — ERP-05: pembuktian rollback pada jalur tulis keuangan.
 *
 * Verifikasi bukti pembayaran menulis beberapa hal sekaligus: status bukti,
 * audit trail, status invoice, status siklus, dan entri piutang. Kalau salah
 * satu gagal di tengah jalan, tidak boleh ada satupun perubahan yang tertinggal.
 *
 * Kegagalan disuntikkan pada batas tulis (event `creating` model
 * `LedgerEntry`), bukan dengan mocking logika keuangan — jadi logika
 * penuaisan tetap dijalankan apa adanya.
 *
 * @group batch-erp
 */
class BatchErpFailureInjectionRollbackTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;
    use WorkflowFixtures;

    private const EVENT_LEDGER_ENTRY = 'eloquent.creating: '.LedgerEntry::class;

    private Invoice $invoice;

    private BuktiPembayaran $bukti;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedWorkflowFixtures();

        $siklus = $this->makeSiklus($this->makeFaskes('RS Uji Rollback'), $this->workflowLembaga()->id);
        $siklus->update(['tahapan' => 4]);

        $this->invoice = $this->makeInvoice($siklus, total: 5_000_000);

        $this->bukti = BuktiPembayaran::create([
            'id' => (string) Str::uuid(),
            'invoice_id' => $this->invoice->id,
            'submitted_by' => null,
            'diverifikasi_oleh' => null,
            'nominal' => 5_000_000,
            'metode' => BuktiPembayaran::METODE_TRANSFER,
            'status_verifikasi' => BuktiPembayaran::STATUS_MENUNGGU,
            'sumber' => BuktiPembayaran::SUMBER_MANUAL,
            'path_bukti' => 'uji/rollback.pdf',
            'tanggal_submit' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Event::forget(self::EVENT_LEDGER_ENTRY);

        parent::tearDown();
    }

    public function test_verifikasi_bukti_lunas_menulis_entri_piutang(): void
    {
        // Kontrol: alur normal benar-benar mengubah state.
        $this->actingAsAdmin()
            ->postJson("/api/bukti/{$this->bukti->id}/verifikasi", ['status' => 'diterima'])
            ->assertOk();

        $this->assertDatabaseHas('bukti_pembayaran', [
            'id' => $this->bukti->id,
            'status_verifikasi' => BuktiPembayaran::STATUS_DITERIMA,
        ]);

        $this->assertDatabaseHas('ledger_entries', [
            'invoice_id' => $this->invoice->id,
            'tipe' => LedgerEntry::TIPE_PIUTANG_LUNAS,
        ]);

        $this->assertSame(Invoice::STATUS_LUNAS, $this->invoice->fresh()->status);
    }

    public function test_kegagalan_menulis_entri_piutang_membatalkan_seluruh_perubahan(): void
    {
        Event::listen(self::EVENT_LEDGER_ENTRY, function (): void {
            throw new RuntimeException('Kegagalan yang disuntikkan pada penulisan entri piutang.');
        });

        $this->withoutExceptionHandling();

        try {
            $this->actingAsAdmin()
                ->postJson("/api/bukti/{$this->bukti->id}/verifikasi", ['status' => 'diterima']);

            $this->fail('Verifikasi bukti seharusnya gagal karena kegagalan yang disuntikkan.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'Kegagalan yang disuntikkan pada penulisan entri piutang.',
                $e->getMessage()
            );
        }

        // Tidak boleh ada perubahan yang tertinggal sama sekali.
        $this->assertDatabaseHas('bukti_pembayaran', [
            'id' => $this->bukti->id,
            'status_verifikasi' => BuktiPembayaran::STATUS_MENUNGGU,
        ]);

        $invoice = $this->invoice->fresh();
        $this->assertSame(Invoice::STATUS_BELUM_BAYAR, $invoice->status);
        $this->assertNull($invoice->tanggal_lunas);

        $this->assertSame(0, LedgerEntry::withoutGlobalScopes()->count());

        $siklus = SiklusAkreditasi::withoutGlobalScopes()->findOrFail($this->invoice->siklus_id);
        $this->assertNotSame(5, $siklus->tahapan);
    }

    public function test_percobaan_ulang_setelah_kegagalan_berhasil_dan_tidak_menggandakan_entri(): void
    {
        Event::listen(self::EVENT_LEDGER_ENTRY, function (): void {
            throw new RuntimeException('Kegagalan yang disuntikkan pada penulisan entri piutang.');
        });

        try {
            $this->actingAsAdmin()
                ->postJson("/api/bukti/{$this->bukti->id}/verifikasi", ['status' => 'diterima']);
        } catch (RuntimeException) {
            // Kegagalan yang diharapkan.
        }

        Event::forget(self::EVENT_LEDGER_ENTRY);

        $this->actingAsAdmin()
            ->postJson("/api/bukti/{$this->bukti->id}/verifikasi", ['status' => 'diterima'])
            ->assertOk();

        $this->assertSame(1, LedgerEntry::withoutGlobalScopes()
            ->where('invoice_id', $this->invoice->id)
            ->where('tipe', LedgerEntry::TIPE_PIUTANG_LUNAS)
            ->count());

        $this->assertSame(Invoice::STATUS_LUNAS, $this->invoice->fresh()->status);
    }

    private function actingAsAdmin(): static
    {
        return $this->actingAs(
            AkunPengguna::where('email', 'admin@erp.local')->firstOrFail(),
            'sanctum'
        );
    }
}
