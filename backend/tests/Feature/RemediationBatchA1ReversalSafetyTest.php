<?php

namespace Tests\Feature;

use App\Exceptions\JurnalAkrualException;
use App\Exceptions\PeriodeTutupException;
use App\Models\Coa;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\PeriodeTutup;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\LedgerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Remediation Batch A.1 — keamanan pembalikan jurnal & periode tertutup.
 *
 * Sembilan skenario wajib:
 *   1. Periode asal terbuka.
 *   2. Periode asal tertutup, periode berjalan terbuka.
 *   3. Kedua periode tertutup.
 *   4. Periode ditutup ketika transaksi posting sedang berjalan.
 *   5. Jurnal pembalik gagal → transaksi bisnis rollback.
 *   6. Tidak ada perubahan saldo periode tertutup.
 *   7. Reversal duplikat tidak menghasilkan jurnal ganda.
 *   8. Reversal tidak dapat memakai COA lembaga lain.
 *   9. Update dan delete jurnal pada periode tertutup ditolak.
 *
 * Rujukan: QA/JOURNAL_REVERSAL_SAFETY_REPORT.md.
 */
class RemediationBatchA1ReversalSafetyTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    private const TANGGAL_ASAL = '2026-03-10';

    // ═══════════════════════════════════════════════════════════════════════
    // Helpers
    // ═══════════════════════════════════════════════════════════════════════

    private function accrual(): AccrualJournalService
    {
        return app(AccrualJournalService::class);
    }

    /**
     * Baris periode tertutup — idempotent, karena baris yang sama bisa
     * sudah dibuat otomatis sebagai target kunci saat jurnal dicatat.
     */
    private function tutupPeriode(int $tahun, int $bulan): PeriodeTutup
    {
        $rec = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', session('lembaga_id'))
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->first();

        if (! $rec) {
            $rec = new PeriodeTutup([
                'lembaga_id' => session('lembaga_id'),
                'tahun' => $tahun,
                'bulan' => $bulan,
            ]);
        }

        $rec->status = PeriodeTutup::STATUS_TERTUTUP;
        $rec->catatan = 'Uji A.1 periode tertutup';
        $rec->ditutup_oleh = self::USER_ID;
        $rec->ditutup_pada = '2026-04-01 10:00:00';
        $rec->save();

        return $rec;
    }

    private function detailBaris(string $coaId, float $debit, float $kredit): array
    {
        return ['coa_id' => $coaId, 'debit' => $debit, 'kredit' => $kredit, 'keterangan' => 'Uji A.1'];
    }

    /**
     * Invoice + jurnal akrual pendapatan di periode 2026-03.
     */
    private function invoiceTerakru(float $total = 5_000_000): Invoice
    {
        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, $total, self::TANGGAL_ASAL);

        $jurnal = $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);
        $this->assertNotNull($jurnal, 'Jurnal akrual pendapatan harus terbentuk pada skenario ini.');

        return $invoice;
    }

    private function reversalCount(string $invoiceId): int
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_REVERSAL)
            ->where('ref_id', $invoiceId)
            ->count();
    }

    /**
     * Total debit + kredit jurnal pada satu periode (untuk skenario
     * "tidak ada perubahan saldo periode tertutup").
     */
    private function mutasiPeriode(int $tahun, int $bulan): array
    {
        $row = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.lembaga_id', session('lembaga_id'))
            ->whereYear('jurnal_umum.tanggal', $tahun)
            ->whereMonth('jurnal_umum.tanggal', $bulan)
            ->selectRaw(
                'COALESCE(SUM(jurnal_umum_detail.debit), 0) as d, COALESCE(SUM(jurnal_umum_detail.kredit), 0) as k, COUNT(*) as n'
            )
            ->first();

        return [
            'debit' => round((float) $row->d, 2),
            'kredit' => round((float) $row->k, 2),
            'baris' => (int) $row->n,
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 1 — periode asal terbuka
    // ═══════════════════════════════════════════════════════════════════════

    public function test_a1_01_periode_asal_terbuka_pembalik_diletakkan_di_periode_asal(): void
    {
        $this->makeLembaga('Lembaga A.1-01');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pembalik, 'Jurnal pembalik harus terbentuk saat periode asal terbuka.');
        $this->assertSame(
            1,
            $this->reversalCount($invoice->id),
            'Hanya boleh ada satu jurnal pembalik.'
        );

        $tanggal = Carbon::parse($pembalik->tanggal);
        $this->assertSame(2026, $tanggal->year);
        $this->assertSame(3, $tanggal->month, 'Pembalik pada periode asal harus bertanggal di bulan asal.');
        $this->assertSame(
            5_000_000.0,
            round((float) $pembalik->total_debit, 2),
            'Jurnal pembalik harus membalik nilai penuh pengakuan pendapatan.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 2 — periode asal tertutup, periode berjalan terbuka
    // ═══════════════════════════════════════════════════════════════════════

    public function test_a1_02_periode_asal_tertutup_pembalik_diletakkan_di_periode_berjalan(): void
    {
        $this->makeLembaga('Lembaga A.1-02');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $this->tutupPeriode(2026, 3);

        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pembalik, 'Jurnal pembalik harus tetap terbit pada periode berjalan.');
        $this->assertSame(
            1,
            $this->reversalCount($invoice->id),
            'Hanya boleh ada satu jurnal pembalik.'
        );

        $tanggal = Carbon::parse($pembalik->tanggal);
        $this->assertNotSame(
            3,
            $tanggal->month,
            'Jurnal pembalik tidak boleh masuk ke periode asal yang sudah tertutup.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 3 — kedua periode tertutup
    // ═══════════════════════════════════════════════════════════════════════

    public function test_a1_03_kedua_periode_tertutup_pembalik_ditolak_dan_transaksi_rollback(): void
    {
        $this->makeLembaga('Lembaga A.1-03');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $statusAwal = $invoice->fresh()->status;

        $this->tutupPeriode(2026, 3);
        $this->tutupPeriode((int) now()->year, (int) now()->month);

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji A.1-03');
            $this->fail('Pembalikan pada dua periode tertutup harus ditolak.');
        } catch (PeriodeTutupException $e) {
            $this->assertStringContainsString('sudah ditutup', $e->getMessage());
        }

        $this->assertSame(
            $statusAwal,
            $invoice->fresh()->status,
            'Status invoice tidak boleh berubah menjadi superseded bila pembalikan ditolak.'
        );
        $this->assertSame(0, $this->reversalCount($invoice->id), 'Tidak boleh ada jurnal pembalik.');
        $this->assertSame(
            0,
            LedgerEntry::where('invoice_id', $invoice->id)
                ->where('tipe', LedgerEntry::TIPE_PENYESUAIAN_PKS)
                ->count(),
            'Entri penyesuaian tidak boleh dibuat bila pembalikan ditolak.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 4 — periode ditutup ketika transaksi posting sedang berjalan
    // ═══════════════════════════════════════════════════════════════════════

    public function test_a1_04_periode_ditutup_saat_posting_berjalan_ditolak(): void
    {
        $this->makeLembaga('Lembaga A.1-04');
        $this->makeStandardCoa();

        $lembagaId = session('lembaga_id');
        $sudahTutup = false;

        // Simulasikan penutupan periode yang terjadi di tengah transaksi
        // posting: begitu baris periode disentuh, statusnya berubah
        // menjadi 'tertutup'.
        DB::listen(function ($query) use ($lembagaId, &$sudahTutup) {
            if ($sudahTutup || ! str_contains($query->sql, 'periode_tutup')) {
                return;
            }

            $sudahTutup = true;
            DB::table('periode_tutup')
                ->where('lembaga_id', $lembagaId)
                ->where('tahun', 2026)
                ->where('bulan', 3)
                ->update(['status' => PeriodeTutup::STATUS_TERTUTUP]);
        });

        $hasil = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coaTerdaftar('1101')->id, 100_000, 0),
                $this->detailBaris($this->coaTerdaftar('4101')->id, 0, 100_000),
            ],
            'tanggal' => self::TANGGAL_ASAL,
            'keterangan' => 'Uji A.1-04 — posting saat periode ditutup',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse($hasil['success'], 'Posting pada periode yang ditutup harus ditolak.');
        $this->assertStringContainsString('sudah ditutup', (string) ($hasil['error'] ?? ''));
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Tidak boleh ada jurnal yang tercatat pada periode yang ditutup.'
        );
    }

    private function coaTerdaftar(string $kode): Coa
    {
        return Coa::withoutGlobalScope('lembaga')
            ->where('kode', $kode)
            ->where('lembaga_id', session('lembaga_id'))
            ->firstOrFail();
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 5 — jurnal pembalik gagal → transaksi bisnis rollback
    // ═══════════════════════════════════════════════════════════════════════

    public function test_a1_05_pembalik_gagal_transaksi_bisnis_rollback(): void
    {
        $this->makeLembaga('Lembaga A.1-05');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();
        $statusAwal = $invoice->fresh()->status;

        // Akun pendapatan & piutang dinonaktifkan — jurnal pembalik tidak
        // lagi bisa dibuat.
        Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', session('lembaga_id'))
            ->whereIn('kode', ['1105', '4101'])
            ->update(['is_aktif' => false]);

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji A.1-05');
            $this->fail('Kegagalan jurnal pembalik harus menggagalkan transaksi bisnis.');
        } catch (JurnalAkrualException $e) {
            $this->assertStringContainsString('pembalik', strtolower($e->getMessage()));
        }

        $this->assertSame(
            $statusAwal,
            $invoice->fresh()->status,
            'Invoice tidak boleh berstatus superseded bila jurnal pembalik gagal.'
        );
        $this->assertSame(0, $this->reversalCount($invoice->id));
        $this->assertSame(
            0,
            LedgerEntry::where('invoice_id', $invoice->id)
                ->where('tipe', LedgerEntry::TIPE_PENYESUAIAN_PKS)
                ->count(),
            'Entri penyesuaian tidak boleh dibuat bila jurnal pembalik gagal.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 6 — tidak ada perubahan saldo periode tertutup
    // ═══════════════════════════════════════════════════════════════════════

    public function test_a1_06_tidak_ada_perubahan_saldo_periode_tertutup(): void
    {
        $this->makeLembaga('Lembaga A.1-06');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $sebelum = $this->mutasiPeriode(2026, 3);

        $this->tutupPeriode(2026, 3);

        $pembalik = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
        $this->assertNotNull($pembalik);

        $sesudah = $this->mutasiPeriode(2026, 3);

        $this->assertSame(
            $sebelum['debit'],
            $sesudah['debit'],
            'Saldo debit periode tertutup tidak boleh berubah karena pembalikan.'
        );
        $this->assertSame(
            $sebelum['kredit'],
            $sesudah['kredit'],
            'Saldo kredit periode tertutup tidak boleh berubah karena pembalikan.'
        );
        $this->assertSame(
            $sebelum['baris'],
            $sesudah['baris'],
            'Tidak boleh ada baris jurnal baru pada periode tertutup.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 7 — reversal duplikat tidak menghasilkan jurnal ganda
    // ═══════════════════════════════════════════════════════════════════════

    public function test_a1_07_reversal_duplikat_tidak_menghasilkan_jurnal_ganda(): void
    {
        $this->makeLembaga('Lembaga A.1-07');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        $pertama = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
        $kedua = $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($pertama);
        $this->assertNotNull($kedua);
        $this->assertSame($pertama->id, $kedua->id, 'Reversal kedua harus memakai jurnal yang sama.');
        $this->assertSame(1, $this->reversalCount($invoice->id), 'Harus ada tepat satu jurnal pembalik.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 8 — reversal tidak dapat memakai COA lembaga lain
    // ═══════════════════════════════════════════════════════════════════════

    public function test_a1_08_reversal_tidak_menggunakan_coa_lembaga_lain(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A.1-08 A');
        $this->makeStandardCoa();

        $invoice = $this->invoiceTerakru();

        // Akun pendapatan & piutang milik lembaga A dinonaktifkan, lalu
        // dibuat versi milik lembaga lain yang aktif.
        Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaA->id)
            ->whereIn('kode', ['1105', '4101'])
            ->update(['is_aktif' => false]);

        $lembagaB = Lembaga::create(['id' => (string) Str::uuid(), 'nama' => 'Lembaga A.1-08 B']);
        foreach (['1105' => 'Piutang Usaha B', '4101' => 'Pendapatan B'] as $kode => $nama) {
            Coa::create([
                'id' => (string) Str::uuid(),
                'kode' => $kode,
                'nama' => $nama,
                'jenis' => $kode === '1105' ? Coa::JENIS_AKTIVA_LANCAR : Coa::JENIS_PENDAPATAN,
                'kelompok' => $kode === '1105' ? Coa::KELOMPOK_DEBIT : Coa::KELOMPOK_KREDIT,
                'is_aktif' => true,
                'urutan' => 0,
                'lembaga_id' => $lembagaB->id,
            ]);
        }

        try {
            $this->accrual()->reversePendapatanInvoice($invoice, self::USER_ID);
            $this->fail('Pembalikan tidak boleh memakai COA lembaga lain.');
        } catch (JurnalAkrualException $e) {
            $this->assertStringContainsString('pembalik', strtolower($e->getMessage()));
        }

        $this->assertSame(0, $this->reversalCount($invoice->id), 'Tidak boleh ada jurnal pembalik.');

        $coaLain = Coa::withoutGlobalScope('lembaga')->where('lembaga_id', $lembagaB->id)->pluck('id');
        $dipakai = DB::table('jurnal_umum_detail')
            ->whereIn('coa_id', $coaLain)
            ->count();

        $this->assertSame(0, (int) $dipakai, 'Tidak boleh ada jurnal yang memakai COA lembaga lain.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 9 — update dan delete jurnal pada periode tertutup ditolak
    // ═══════════════════════════════════════════════════════════════════════

    public function test_a1_09_delete_jurnal_pada_periode_tertutup_ditolak(): void
    {
        $this->makeLembaga('Lembaga A.1-09');
        $this->makeStandardCoa();

        $hasil = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coaTerdaftar('1101')->id, 100_000, 0),
                $this->detailBaris($this->coaTerdaftar('4101')->id, 0, 100_000),
            ],
            'tanggal' => self::TANGGAL_ASAL,
            'keterangan' => 'Uji A.1-09 — jurnal yang akan dihapus',
            'userId' => self::USER_ID,
        ]);

        $this->assertTrue($hasil['success']);
        $jurnalId = $hasil['jurnal']->id;

        $this->tutupPeriode(2026, 3);

        try {
            $this->accounting()->deleteJurnal($jurnalId, self::USER_ID);
            $this->fail('Penghapusan jurnal pada periode tertutup harus ditolak.');
        } catch (PeriodeTutupException $e) {
            $this->assertStringContainsString('sudah ditutup', $e->getMessage());
        }

        $this->assertNotNull(
            JurnalUmum::withoutGlobalScope('lembaga')->find($jurnalId),
            'Jurnal tidak boleh terhapus pada periode tertutup.'
        );
        $this->assertSame(
            2,
            JurnalUmum::withoutGlobalScope('lembaga')->find($jurnalId)->details()->count(),
            'Detail jurnal tidak boleh terhapus pada periode tertutup.'
        );
    }

    public function test_a1_09_tidak_ada_jalur_update_jurnal_yang_meloloskan_periode_tertutup(): void
    {
        $verbs = collect(Route::getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), 'accounting/jurnal'))
            ->flatMap(fn ($route) => $route->methods())
            ->unique()
            ->values()
            ->all();

        $this->assertNotContains(
            'PUT',
            $verbs,
            'Jurnal tidak boleh punya jalur update yang bisa melewati penjaga periode tertutup.'
        );
        $this->assertNotContains(
            'PATCH',
            $verbs,
            'Jurnal tidak boleh punya jalur update yang bisa melewati penjaga periode tertutup.'
        );
        $this->assertContains(
            'DELETE',
            $verbs,
            'Jalur hapus jurnal harus ada — dan dijaga oleh penjaga periode tertutup.'
        );
    }
}
