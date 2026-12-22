<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\HutangPajak;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Models\PeriodeTutup;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\HutangPajakService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\AktorUji;
use Tests\Fixtures\TaxRemittanceFixtures;
use Tests\TestCase;

/**
 * Batch C.3A — integritas pengakuan pajak (ACC-07).
 *
 * ACC-07: liabilities PPh 21 diakui di buku besar saat jurnal akrual beban
 * honor dibuat, sementara baris subledger `hutang_pajak` dulu hanya dibuat
 * saat pembayaran honor disetujui. Dua event berbeda untuk satu kewajiban
 * =&gt; GL dan subledger selamanya berbeda, dan pajak yang diakui GL tidak
 * bisa disetor lewat aplikasi.
 *
 * Yang diuji di sini:
 *
 *   1. Pengakuan di GL dan pencatatan di subledger terjadi pada event yang
 *      sama, dalam satu transaksi (satu-sided write tidak boleh tersisa).
 *   2. Satu event = satu kewajiban (idempoten, tidak ada baris ganda).
 *   3. Persetujuan pembayaran honor **menyambungkan** kewajiban yang sudah
 *      lahir saat akrual — bukan membuat kewajiban kedua.
 *   4. Kewajiban yang belum dipotong tidak boleh disetor.
 *   5. Isolasi tenant: kewajiban lembaga lain tidak terlihat dan tidak
 *      boleh ikut dibukukan.
 *   6. Aritmetika uang eksak: nilai subledger persis sama dengan nilai
 *      yang dikreditkan ke akun 2102 di jurnal.
 *   7. Periode tertutup: pengakuan setelah penutupan periode ditolak.
 */
class TaxRecognitionIntegrityTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;
    use TaxRemittanceFixtures;

    private const TANGGAL = '2026-03-10';

    private const USER_ID = AktorUji::ID;

    public function test_pengakuan_beban_honor_mencatat_kewajiban_pph21_di_subledger(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $kredit = (string) DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum_detail.coa_id', $this->coa('2102')->id)
            ->value('kredit');

        $this->assertSame('50000.00', $kredit, 'PPh 21 harus dikreditkan ke akun 2102.');

        $hutang = DB::table('hutang_pajak')->get();

        $this->assertCount(1, $hutang, 'Pengakuan akrual harus menghasilkan tepat satu kewajiban PPh 21.');
        $this->assertSame('50000.00', $hutang->first()->jumlah_pajak);
        $this->assertSame(HutangPajak::STATUS_BELUM_DIBAYAR, $hutang->first()->status);
        $this->assertNull(
            $hutang->first()->pembayaran_honor_id,
            'Kewajiban yang lahir saat akrual belum punya siklus pembayaran honor.'
        );
    }

    public function test_pemutulan_event_yang_sama_tidak_membuat_kewajiban_kedua(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        $accrual = app(AccrualJournalService::class);
        $accrual->recordBebanHonor($entry, self::USER_ID);
        $accrual->recordBebanHonor($entry, self::USER_ID);
        $accrual->recordBebanHonor($entry, self::USER_ID);

        $this->assertSame(
            1,
            JurnalUmum::where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
                ->where('ref_id', $entry->id)
                ->count(),
            'Pengakuan yang sama tidak boleh menghasilkan lebih dari satu jurnal.'
        );

        $this->assertSame(
            1,
            DB::table('hutang_pajak')->count(),
            'Pengakuan yang sama tidak boleh menghasilkan lebih dari satu kewajiban pajak.'
        );
    }

    public function test_kegagalan_pencataan_subledger_menggulung_jurnal_akrual(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        // Subledger sengaja dibuat gagal supaya efek atomik bisa dibuktikan:
        // jurnal GL dan baris kewajiban harus sama-sama tidak ada.
        app()->instance(HutangPajakService::class, new class extends HutangPajakService
        {
            public function sinkronkanDariAkrual(LedgerEntry $entry, JurnalUmum $jurnal, ?string $userId = null): ?HutangPajak
            {
                throw new \RuntimeException('Kegagalan pencatatan subledger yang disengaja.');
            }
        });

        try {
            app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);
            $this->fail('Pengakuan seharusnya gagal karena subledger gagal dicatat.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('disengaja', $e->getMessage());
        }

        $this->assertSame(
            0,
            JurnalUmum::where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)->count(),
            'Jurnal GL harus ikut digulung ketika pencatatan subledger gagal.'
        );

        $this->assertSame(
            0,
            DB::table('hutang_pajak')->count(),
            'Tidak boleh ada kewajiban yang tersisa setelah transaksi digulung.'
        );
    }

    public function test_kewajiban_pph21_yang_lahir_saat_akrual_disambungkan_ke_pembayaran(): void
    {
        // Cakupan equivalent dari fixture TC-ACC-060 yang lama: skenario
        // "hanya honor pertama yang masuk siklus pembayaran".
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $accrual = app(AccrualJournalService::class);

        $entry1 = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        $entry2 = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 2_000_000, 50_000);

        $accrual->recordBebanHonor($entry1, self::USER_ID);
        $accrual->recordBebanHonor($entry2, self::USER_ID);

        // Hanya honor pertama yang masuk siklus pembayaran.
        $pembayaran = $this->buatPembayaranHonor($siklus, [$entry1]);

        $hutang = DB::table('hutang_pajak')->orderBy('id')->get();

        $this->assertCount(
            2,
            $hutang,
            'Dua event honor menghasilkan dua kewajiban — penyambungan ke pembayaran tidak boleh menambah baris ketiga.'
        );

        $tersambung = $hutang->firstWhere('pembayaran_honor_id', $pembayaran->id);

        $this->assertNotNull(
            $tersambung,
            'Kewajiban dari honor yang masuk siklus pembayaran harus tersambung ke pembayaran itu.'
        );
        $this->assertSame('50000.00', $tersambung->jumlah_pajak);

        $tanpaPembayaran = $hutang->firstWhere('pembayaran_honor_id', null);

        $this->assertNotNull(
            $tanpaPembayaran,
            'Kewajiban dari honor yang belum dibayar harus tetap ada dan belum tersambung.'
        );

        // GL dan subledger harus tetap sama setelah penyambungan.
        $gl = $this->glSaldoNormal($this->coa('2102')->id);
        $subledger = (float) DB::table('hutang_pajak')
            ->where('status', HutangPajak::STATUS_BELUM_DIBAYAR)
            ->sum('jumlah_pajak');

        $this->assertEqualsWithDelta($subledger, $gl, 0.01);
    }

    public function test_kewajiban_akrual_yang_belum_dipotong_tidak_bisa_ditandai_lunas(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $hutang = DB::table('hutang_pajak')->first();

        $this->verifikasiBuktiSetor($hutang, self::USER_ID);

        $hasil = app(HutangPajakService::class)->markAsPaid($hutang->id, self::USER_ID);

        $this->assertFalse($hasil['success'], 'Pajak yang belum dipotong tidak boleh ditandai lunas.');
        $this->assertStringContainsString('belum dipotong', $hasil['error']);
        $this->assertSame(
            HutangPajak::STATUS_BELUM_DIBAYAR,
            DB::table('hutang_pajak')->where('id', $hutang->id)->value('status'),
            'Status kewajiban tidak boleh berubah saat penandaan lunas ditolak.'
        );
    }

    public function test_kewajiban_pajak_lintas_lembaga_tidak_terlihat_dan_tidak_dibukukan(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $siklusA = $this->makeSiklus($this->makeFaskes('RS A'), $lembagaA->id);
        $entryA = $this->makeHonorEntry($siklusA, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        app(AccrualJournalService::class)->recordBebanHonor($entryA, self::USER_ID);

        $lembagaB = $this->makeLembaga('Lembaga B');
        $this->makeStandardCoa();

        $siklusB = $this->makeSiklus($this->makeFaskes('RS B'), $lembagaB->id);
        $entryB = $this->makeHonorEntry($siklusB, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 3_000_000, 90_000);
        app(AccrualJournalService::class)->recordBebanHonor($entryB, self::USER_ID);

        // Tenant aktif sekarang adalah B.
        $this->assertSame($lembagaB->id, session('lembaga_id'));

        $glB = $this->glSaldoNormal($this->coa('2102')->id);

        $this->assertEqualsWithDelta(90_000.0, $glB, 0.01, 'GL harus hanya memuat kewajiban lembaga B.');

        // Kewajiban A tidak boleh bisa dibayar lewat endpoint milik B.
        $hutangA = DB::table('hutang_pajak')
            ->where('jumlah_pajak', 50000)
            ->first();

        $this->assertNotNull($hutangA);

        $this->verifikasiBuktiSetor($hutangA, self::USER_ID);

        $hasil = app(HutangPajakService::class)->markAsPaid($hutangA->id, self::USER_ID);

        $this->assertFalse(
            $hasil['success'],
            'Kewajiban milik lembaga lain tidak boleh bisa ditandai lunas dari tenant lain.'
        );
    }

    public function test_nominal_kewajiban_pph21_sama_persis_dengan_kredit_jurnal(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());

        // Nominal pecahan: nilai yang tidak bisa direpresentasikan tepat
        // oleh float 64-bit sebagai "sen".
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000.55);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $kredit = (string) DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum_detail.coa_id', $this->coa('2102')->id)
            ->value('kredit');

        $subledger = (string) DB::table('hutang_pajak')->value('jumlah_pajak');

        $this->assertSame('50000.55', $kredit, 'Nilai yang dikreditkan harus persis, tanpa pembulatan biner.');
        $this->assertSame($kredit, $subledger, 'Subledger harus sama persis dengan nilai yang diakui di GL.');
    }

    public function test_pengakuan_setelah_periode_ditutup_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        // Periode Maret 2026 ditutup untuk lemma ini.
        PeriodeTutup::create([
            'id' => (string) Str::uuid(),
            'lembaga_id' => session('lembaga_id'),
            'tahun' => 2026,
            'bulan' => 3,
            'status' => PeriodeTutup::STATUS_TERTUTUP,
            'ditutup_pada' => now(),
        ]);

        $ditolak = false;

        try {
            app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);
        } catch (\Throwable $e) {
            $ditolak = true;
        }

        $this->assertTrue($ditolak, 'Pengakuan pada periode tertutup harus ditolak.');

        $this->assertSame(
            0,
            JurnalUmum::where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)->count(),
            'Jurnal tidak boleh terbit pada periode tertutup.'
        );

        $this->assertSame(
            0,
            DB::table('hutang_pajak')->count(),
            'Kewajiban tidak boleh tercatat pada periode tertutup.'
        );
    }

    // ─── Pembantu ───────────────────────────────────────────────────────────

    /**
     * Pembayaran honor berisi satu line item, sudah disetujui.
     */
    private function buatPembayaranHonor($siklus, array $entries)
    {
        $pembayaran = PembayaranHonor::create([
            'id' => (string) Str::uuid(),
            'nomor_pembayaran' => 'BYR/UJI/'.strtoupper(Str::random(6)),
            'tanggal_pembayaran' => self::TANGGAL,
            'total_nominal' => 950_000,
            'metode' => PembayaranHonor::METODE_TRANSFER,
            'status' => PembayaranHonor::STATUS_DISETUJUI,
            // `dibuat_oleh` punya FK ke `akun_pengguna`; biarkan null agar
            // fixture tidak bergantung pada akun yang belum dibuat.
            'dibuat_oleh' => null,
        ]);

        foreach ($entries as $entry) {
            PembayaranHonorDetail::create([
                'id' => (string) Str::uuid(),
                'pembayaran_honor_id' => $pembayaran->id,
                'ledger_entry_id' => $entry->id,
                'nominal_dibayar' => 950_000,
            ]);
        }

        // Jalur persetujuan yang sama dengan aplikasi: membuat kewajiban
        // pajak dari siklus pembayaran.
        app(HutangPajakService::class)->createFromPembayaran($pembayaran, self::USER_ID);

        return $pembayaran;
    }

    private function coa(string $kode): Coa
    {
        // Global scope 'lembaga' dipakai: akun yang dicari harus milik
        // tenant yang sedang aktif, bukan milik tenant lain.
        return Coa::where('kode', $kode)->firstOrFail();
    }
}
