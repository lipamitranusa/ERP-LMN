<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\Laporan;
use App\Models\LaporanVerifikasi;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\NotifikasiTagihan;
use App\Models\PembayaranHonor;
use App\Models\Penugasan;
use App\Models\SiklusAkreditasi;
use App\Models\TenagaAhli;
use App\Services\Keuangan\ApHonorService;
use App\Services\Keuangan\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\WorkflowFixtures;
use Tests\TestCase;

/**
 * Batch ERP — ERP-10/ERP-11: regresi untuk tiga cacat yang ditemukan lewat
 * balapan HTTP pada pengujian E2E di browser.
 *
 *  1. Verifikasi bukti pembayaran tidak atomik. Dua request paralel bisa
 *     sama-sama memproses bukti yang sama: audit trail dan notifikasi
 *     tercatat dua kali.
 *  2. Nomor pembayaran honor bisa bentrok. Pembayaran yang dibatalkan
 *     kehilangan detailnya, sehingga penghitung nomor berbasis lemma tidak
 *     melihatnya dan nomor yang sama dipakai lagi → error 500 dari index unik.
 *  3. Persetujuan rekomendasi tidak atomik. Dua request paralel bisa
 *     sama-sama menyetujui satu rekomendasi sehingga entitlement honor
 *     terbentuk dua kali.
 *
 * Balapan HTTP-nya dibuktikan di browser (journey E2E-10A/E2E-10B). Test di
 * sini mengunci sifat yang sama pada jalur tunggal supaya regresi tidak
 * kembali diam-diam.
 *
 * @group batch-erp
 */
class BatchErpConcurrencyRegressionTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedWorkflowFixtures();
    }

    public function test_verifikasi_bukti_pembayaran_kedua_kali_ditolak_dan_audit_tunggal(): void
    {
        $siklus = $this->makeSiklus($this->makeFaskes('RS Uji Bukti Ganda'), $this->workflowLembaga()->id);
        $invoice = $this->makeInvoice($siklus, total: 5_000_000);

        $bukti = BuktiPembayaran::create([
            'id' => (string) Str::uuid(),
            'invoice_id' => $invoice->id,
            'submitted_by' => null,
            'diverifikasi_oleh' => null,
            'nominal' => 5_000_000,
            'metode' => BuktiPembayaran::METODE_TRANSFER,
            'status_verifikasi' => BuktiPembayaran::STATUS_MENUNGGU,
            'sumber' => BuktiPembayaran::SUMBER_MANUAL,
            'path_bukti' => 'uji/bukti-ganda.pdf',
            'tanggal_submit' => now(),
        ]);

        $admin = AkunPengguna::where('email', 'admin@erp.local')->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/bukti/{$bukti->id}/verifikasi", ['status' => 'diterima'])
            ->assertOk();

        // Verifikasi kedua atas bukti yang sama harus ditolak, bukan diproses lagi.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/bukti/{$bukti->id}/verifikasi", ['status' => 'diterima'])
            ->assertStatus(422);

        $this->assertSame(
            1,
            DB::table('audit_trail')
                ->where('aksi', 'bukti.diterima')
                ->where('target_id', $bukti->id)
                ->count(),
            'Audit verifikasi bukti harus tercatat tepat satu kali.',
        );

        $this->assertSame(
            1,
            LedgerEntry::withoutGlobalScopes()
                ->where('invoice_id', $invoice->id)
                ->where('tipe', LedgerEntry::TIPE_PIUTANG_LUNAS)
                ->count(),
            'Entri piutang lunas harus tetap satu.',
        );

        $this->assertSame('lunas', $invoice->fresh()->status);
    }

    public function test_nomor_pembayaran_honor_tidak_dipakai_ulang_setelah_pembatalan(): void
    {
        $entry = $this->makeHonorOutstanding();

        $service = app(ApHonorService::class);
        $userId = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail()->id;

        $pertama = $service->createPayment(
            ledgerEntryIds: [$entry->id],
            paymentMeta: [
                'tanggal_pembayaran' => now()->toDateString(),
                'metode' => PembayaranHonor::METODE_TRANSFER,
            ],
            userId: $userId,
        );
        $this->assertTrue($pertama['success'], $pertama['error'] ?? 'createPayment gagal');

        $batal = $service->cancelPayment($pertama['pembayaran']->id, $userId, 'Uji pembatalan');
        $this->assertTrue($batal['success'] ?? false, 'Pembayaran draft harus bisa dibatalkan.');

        // Nomor pembayaran yang dipakai setelah pembatalan tidak boleh sama
        // dengan nomor yang sudah dipakai pembayaran yang dibatalkan.
        $kedua = $service->createPayment(
            ledgerEntryIds: [$entry->id],
            paymentMeta: [
                'tanggal_pembayaran' => now()->toDateString(),
                'metode' => PembayaranHonor::METODE_TRANSFER,
            ],
            userId: $userId,
        );

        $this->assertTrue($kedua['success'], $kedua['error'] ?? 'createPayment setelah pembatalan gagal');
        $this->assertNotSame(
            $pertama['pembayaran']->nomor_pembayaran,
            $kedua['pembayaran']->nomor_pembayaran,
            'Nomor pembayaran tidak boleh dipakai ulang setelah pembayaran dibatalkan.',
        );

        $this->assertSame(
            1,
            DB::table('pembayaran_honor')
                ->where('nomor_pembayaran', $kedua['pembayaran']->nomor_pembayaran)
                ->count(),
            'Nomor pembayaran harus tetap unik.',
        );
    }

    public function test_persetujuan_rekomendasi_kedua_kali_ditolak_dan_entitlement_tunggal(): void
    {
        $lv = $this->makeLaporanVerifikasiSiapDisetujui();

        $reksa = $this->makeDefaultReksa();

        $this->actingAs($reksa, 'sanctum')
            ->postJson("/api/rekomendasi/{$lv->id}/setujui", [])
            ->assertOk();

        $entitlementAwal = LedgerEntry::withoutGlobalScopes()
            ->where('siklus_id', $lv->laporan->penugasan->siklus_id)
            ->whereIn('tipe', [
                LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
                LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
                LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
            ])
            ->count();

        $notifikasiAwal = NotifikasiTagihan::withoutGlobalScopes()->count();

        // Persetujuan kedua atas rekomendasi yang sama harus ditolak.
        $this->actingAs($reksa, 'sanctum')
            ->postJson("/api/rekomendasi/{$lv->id}/setujui", [])
            ->assertStatus(422);

        $this->assertSame(
            $entitlementAwal,
            LedgerEntry::withoutGlobalScopes()
                ->where('siklus_id', $lv->laporan->penugasan->siklus_id)
                ->whereIn('tipe', [
                    LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
                    LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
                    LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
                ])
                ->count(),
            'Persetujuan ganda tidak boleh menambah entitlement honor.',
        );

        $this->assertSame(
            $notifikasiAwal,
            NotifikasiTagihan::withoutGlobalScopes()->count(),
            'Persetujuan ganda tidak boleh menambah notifikasi tagihan.',
        );
    }

    /**
     * Honor entry milik lembaga aktif yang sudah lolos gate outstanding
     * (rekomendasi sudah disetujui), sama seperti yang dipakai alur produksi.
     */
    private function makeHonorOutstanding(): LedgerEntry
    {
        $user = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();
        $lembaga = Lembaga::findOrFail($user->lembaga_id);
        $faskes = AkunPengguna::whereNotNull('faskes_id')->firstOrFail()->faskes;

        $siklus = SiklusAkreditasi::create([
            'id' => (string) Str::uuid(),
            'faskes_id' => $faskes->id,
            'lembaga_id' => $lembaga->id,
            'tanggal_pengajuan' => now()->toDateString(),
            'status' => 'aktif',
            'status_kelengkapan' => 'lengkap',
        ]);

        $surveior = TenagaAhli::create([
            'id' => (string) Str::uuid(),
            'nomor_induk_surveior' => 'NIS-BERP-'.strtoupper(Str::random(5)),
            'nama' => 'Surveior Konkurensi',
            'peran' => 'surveior',
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
        ]);

        $penugasan = Penugasan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tenaga_ahli_id' => $surveior->id,
            'jenis' => Penugasan::JENIS_SURVEI,
            'status' => Penugasan::STATUS_SEDANG_BERTUGAS,
        ]);

        $laporan = Laporan::create([
            'id' => (string) Str::uuid(),
            'penugasan_id' => $penugasan->id,
            'tipe' => 'verifikasi',
            'submitted_at' => now(),
        ]);

        LaporanVerifikasi::create([
            'id' => (string) Str::uuid(),
            'laporan_id' => $laporan->id,
            'verifikasi_penugasan_id' => $penugasan->id,
            'status_final' => LaporanVerifikasi::STATUS_FINAL,
            'status_rekomendasi' => LaporanVerifikasi::STATUS_REKOMENDASI_DISETUJUI,
        ]);

        return app(LedgerService::class)->catatHonorSurveior($penugasan, 2_500_000.0);
    }

    /**
     * Laporan verifikasi yang statusnya sudah final dan rekonstruksinya masih
     * menunggu persetujuan reksa.
     */
    private function makeLaporanVerifikasiSiapDisetujui(): LaporanVerifikasi
    {
        $lembaga = $this->workflowLembaga();
        $faskes = AkunPengguna::whereNotNull('faskes_id')->firstOrFail()->faskes;

        $siklus = SiklusAkreditasi::create([
            'id' => (string) Str::uuid(),
            'faskes_id' => $faskes->id,
            'lembaga_id' => $lembaga->id,
            'tanggal_pengajuan' => now()->toDateString(),
            'status' => 'aktif',
            'status_kelengkapan' => 'lengkap',
        ]);

        $verifikator = TenagaAhli::create([
            'id' => (string) Str::uuid(),
            'nomor_induk_surveior' => 'NIS-BERP-V-'.strtoupper(Str::random(5)),
            'nama' => 'Verifikator Konkurensi',
            'peran' => 'verifikator',
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
        ]);

        $penugasan = Penugasan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tenaga_ahli_id' => $verifikator->id,
            'jenis' => Penugasan::JENIS_VERIFIKASI,
            'status' => Penugasan::STATUS_SEDANG_BERTUGAS,
        ]);

        $laporan = Laporan::create([
            'id' => (string) Str::uuid(),
            'penugasan_id' => $penugasan->id,
            'tipe' => 'verifikasi',
            'submitted_at' => now(),
        ]);

        return LaporanVerifikasi::create([
            'id' => (string) Str::uuid(),
            'laporan_id' => $laporan->id,
            'verifikasi_penugasan_id' => $penugasan->id,
            'status_final' => LaporanVerifikasi::STATUS_FINAL,
            'status_rekomendasi' => LaporanVerifikasi::STATUS_REKOMENDASI_MENUNGGU,
        ]);
    }
}
