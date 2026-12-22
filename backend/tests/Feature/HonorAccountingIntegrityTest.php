<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\HutangPajak;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Models\PeriodeTutup;
use App\Models\TenagaAhli;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\ApHonorService;
use App\Services\Keuangan\HonorEntitlementService;
use App\Services\Keuangan\HonorReconciliationService;
use App\Services\Keuangan\SettlementJournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch C.4 — integritas akuntansi honor (ACC-06 & ACC-38).
 *
 * Yang diuji:
 *   1. ACC-06 — pembatalan ENTITLEMENT membalik jurnal akrual asli
 *      (beban, utang honor) tanpa pergerakan kas;
 *   2. pembatalan REQUEST pembayaran tidak menyentuh akrual: beban, utang,
 *      dan pajak tetap tercatat;
 *   3. fail-closed: entitlement yang sudah dibayar, yang akrualnya hilang,
 *      yang pajaknya belum berpolicy, dan yang periodenya tertutup;
 *   4. ACC-38 — status "sudah dibayar" diturunkan dari jurnal settlement
 *      yang ter-commit, bukan dari status header.
 */
class HonorAccountingIntegrityTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }

    /**
     * Entry honor + jurnal akrualnya.
     *
     * @return array{0: LedgerEntry, 1: JurnalUmum}
     */
    private function siapkanHonor(float $bruto = 1_000_000, float $pph = 0): array
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, $bruto, $pph);

        // Penerima harus milik lembaga aktif — tanpa itu approval pembayaran
        // akan ditolak karena penerima tidak tersedia.
        $entry->forceFill(['penerima_tenaga_ahli_id' => $this->buatPenerima()->id])->save();

        $jurnal = app(AccrualJournalService::class)->recordBebanHonor($entry, self::AKTOR_UJI);

        return [$entry, $jurnal];
    }

    private function buatPenerima(): TenagaAhli
    {
        return TenagaAhli::create([
            'id' => (string) Str::uuid(),
            'nomor_induk_surveior' => 'NIS-AP-'.Str::upper(Str::random(5)),
            'nama' => 'Penerima Uji C4',
            'peran' => 'surveior',
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
            'lembaga_id' => session('lembaga_id'),
        ]);
    }

    private function entitlement(): HonorEntitlementService
    {
        return app(HonorEntitlementService::class);
    }

    // ─── ACC-06: pembatalan entitlement membalik akrual ───────────────────

    public function test_pembatalan_entitlement_membalik_jurnal_akrual_tanpa_gerak_kas(): void
    {
        [$entry, $jurnalAsli] = $this->siapkanHonor();

        $this->assertNotNull($jurnalAsli, 'Jurnal akrual honor harus terbentuk.');

        // Sebelum pembatalan: beban 1.000.000, utang honor 1.000.000.
        $this->assertEqualsWithDelta(1_000_000.0, $this->glNetto($this->coa('5101')->id), 0.01);
        $this->assertEqualsWithDelta(-1_000_000.0, $this->glNetto($this->coa('2107')->id), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->glNetto($this->coa('1102')->id), 0.01);

        $hasil = $this->entitlement()->cancelEntitlement($entry, self::AKTOR_UJI, 'Penerima tidak memenuhi syarat');

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        // Delta akun setelah pembatalan: beban 0, utang honor 0, bank tidak
        // bergerak sama sekali.
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('5101')->id),
            0.01,
            'Beban honor harus kembali nol setelah pembatalan entitlement.'
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('2107')->id),
            0.01,
            'Utang honor harus kembali nol setelah pembatalan entitlement.'
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1102')->id),
            0.01,
            'Pembatalan entitlement tidak boleh menyentuh kas/bank.'
        );

        // Jurnal pembalik: akun sama, sisi debit-kredit ditukar.
        $pembalik = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
            ->where('ref_id', $entry->id)
            ->first();
        $this->assertNotNull($pembalik, 'Jurnal pembalik akrual harus terbentuk.');
        $this->assertNotSame($jurnalAsli->id, $pembalik->id, 'Pembalik harus jurnal baru, bukan jurnal asli.');
        $this->assertNotSame($jurnalAsli->nomor, $pembalik->nomor, 'Nomor jurnal asli tidak boleh dipakai ulang.');

        $baris = $pembalik->details()->get();
        $bebanPembalik = $baris->firstWhere('coa_id', $this->coa('5101')->id);
        $utangPembalik = $baris->firstWhere('coa_id', $this->coa('2107')->id);
        $this->assertEqualsWithDelta(0.0, (float) $bebanPembalik->debit, 0.01);
        $this->assertEqualsWithDelta(1_000_000.0, (float) $bebanPembalik->kredit, 0.01);
        $this->assertEqualsWithDelta(1_000_000.0, (float) $utangPembalik->debit, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $utangPembalik->kredit, 0.01);

        // Jurnal asli tidak boleh berubah atau hilang.
        $jurnalAsli->refresh();
        $this->assertEqualsWithDelta(1_000_000.0, (float) $jurnalAsli->total_debit, 0.01);
        $this->assertEqualsWithDelta(1_000_000.0, (float) $jurnalAsli->total_kredit, 0.01);

        // Status entitlement berubah jadi dibatalkan.
        $entry->refresh();
        $this->assertSame(LedgerEntry::STATUS_DIBATALKAN, $entry->status_pembayaran);

        // Jejak audit: aktor, alasan, jurnal asal, jurnal pembalik, state.
        $audit = DB::table('audit_trail')
            ->where('aksi', 'ap_honor.entitlement_cancelled')
            ->where('target_id', $entry->id)
            ->first();
        $this->assertNotNull($audit, 'Jejak audit pembatalan entitlement harus ada.');
        $this->assertSame(self::AKTOR_UJI, $audit->aktor_id);
        $this->assertSame(
            (string) session('lembaga_id'),
            (string) $audit->lembaga_id,
            'Jejak audit pembatalan entitlement harus teratribusi ke lembaganya.'
        );
        $data = json_decode($audit->data_sesudah, true);
        $this->assertSame($jurnalAsli->id, $data['jurnal_akrual_id']);
        $this->assertSame($pembalik->id, $data['jurnal_pembalik_id']);
        $this->assertSame('Penerima tidak memenuhi syarat', $data['alasan']);
        $this->assertSame(LedgerEntry::STATUS_DIBATALKAN, $data['status_pembayaran']);

        // Jejak audit di level jurnal akrual juga harus teratribusi ke
        // lembaganya — kalau tidak, pembalikan lintas tenant tidak terlihat.
        $auditAkrual = DB::table('audit_trail')
            ->where('aksi', 'akrual.beban_honor.reversed')
            ->where('target_id', $entry->id)
            ->first();
        $this->assertNotNull($auditAkrual, 'Jejak audit pembalikan akrual harus ada.');
        $this->assertSame(
            (string) session('lembaga_id'),
            (string) $auditAkrual->lembaga_id,
            'Jejak audit pembalikan akrual harus teratribusi ke lembaganya.'
        );
    }

    public function test_pembatalan_entitlement_idempoten_tidak_membuat_jurnal_ganda(): void
    {
        [$entry] = $this->siapkanHonor();

        $pertama = $this->entitlement()->cancelEntitlement($entry, self::AKTOR_UJI, 'Alasan pertama');
        $kedua = $this->entitlement()->cancelEntitlement($entry, self::AKTOR_UJI, 'Alasan kedua');

        $this->assertTrue($pertama['success']);
        $this->assertTrue($kedua['success'], 'Pemanggilan kedua harus idempoten, bukan gagal.');
        $this->assertNotEmpty($kedua['info'] ?? null);

        $this->assertSame(
            1,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->where('ref_id', $entry->id)
                ->count(),
            'Hanya boleh ada satu jurnal pembalik untuk satu entitlement.'
        );

        $this->assertEqualsWithDelta(0.0, $this->glNetto($this->coa('5101')->id), 0.01);
    }

    public function test_pembatalan_entitlement_berpajak_ditolak_dan_gl_tidak_berubah(): void
    {
        [$entry] = $this->siapkanHonor(1_000_000, 50_000);

        $this->assertSame(
            1,
            HutangPajak::withoutGlobalScope('lembaga')->where('ledger_entry_id', $entry->id)->count(),
            'Fixture honor berpajak harus punya kewajiban PPh 21 di subledger.'
        );

        $hasil = $this->entitlement()->cancelEntitlement($entry, self::AKTOR_UJI, 'Batal');

        $this->assertFalse($hasil['success'], 'Pembatalan entitlement berpajak harus ditolak.');
        $this->assertStringContainsString('pajak', strtolower((string) $hasil['error']));

        // Semua state tetap seperti semula.
        $this->assertEqualsWithDelta(1_000_000.0, $this->glNetto($this->coa('5101')->id), 0.01);
        $this->assertEqualsWithDelta(-950_000.0, $this->glNetto($this->coa('2107')->id), 0.01);
        $this->assertEqualsWithDelta(-50_000.0, $this->glNetto($this->coa('2102')->id), 0.01);

        $entry->refresh();
        $this->assertSame(LedgerEntry::STATUS_BELUM_DIBAYAR, $entry->status_pembayaran);
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->where('ref_id', $entry->id)
                ->count()
        );
    }

    public function test_pembatalan_entitlement_yang_sudah_dibayar_ditolak(): void
    {
        [$entry] = $this->siapkanHonor();
        $entry->forceFill(['status_pembayaran' => LedgerEntry::STATUS_LUNAS])->save();

        $hasil = $this->entitlement()->cancelEntitlement($entry, self::AKTOR_UJI, 'Batal');

        $this->assertFalse($hasil['success']);
        $this->assertEqualsWithDelta(1_000_000.0, $this->glNetto($this->coa('5101')->id), 0.01);
        $entry->refresh();
        $this->assertSame(LedgerEntry::STATUS_LUNAS, $entry->status_pembayaran);
    }

    public function test_pembatalan_entitlement_tanpa_jurnal_akrual_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 0);

        $hasil = $this->entitlement()->cancelEntitlement($entry, self::AKTOR_UJI, 'Batal');

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString('akrual', strtolower((string) $hasil['error']));
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->count()
        );
    }

    public function test_pembatalan_entitlement_pada_periode_tertutup_ditolak(): void
    {
        [$entry] = $this->siapkanHonor();

        $periode = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', session('lembaga_id'))
            ->where('tahun', 2026)
            ->where('bulan', 3)
            ->first();

        if (! $periode) {
            $periode = new PeriodeTutup([
                'lembaga_id' => session('lembaga_id'),
                'tahun' => 2026,
                'bulan' => 3,
            ]);
        }
        $periode->status = PeriodeTutup::STATUS_TERTUTUP;
        $periode->catatan = 'Uji C4';
        $periode->save();

        $hasil = $this->entitlement()->cancelEntitlement($entry, self::AKTOR_UJI, 'Batal');

        $this->assertFalse($hasil['success'], 'Koreksi periode tertutup harus ditolak.');
        $this->assertEqualsWithDelta(1_000_000.0, $this->glNetto($this->coa('5101')->id), 0.01);
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->count()
        );
    }

    public function test_pembatalan_entitlement_lembaga_lain_ditolak(): void
    {
        [$entry] = $this->siapkanHonor();

        // Session berpindah ke lembaga lain: entitas yang membatalkan bukan
        // pemilik entitlement.
        session(['lembaga_id' => (string) Str::uuid()]);

        $hasil = $this->entitlement()->cancelEntitlement($entry, self::AKTOR_UJI, 'Batal');

        $this->assertFalse($hasil['success']);

        // Tidak boleh ada pembalik yang tercatat untuk entitlement ini.
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->where('ref_id', $entry->id)
                ->count(),
            'Entitlement milik lembaga lain tidak boleh dibatalkan.'
        );

        $entry->refresh();
        $this->assertSame(LedgerEntry::STATUS_BELUM_DIBAYAR, $entry->status_pembayaran);
    }

    // ─── Pembatalan request pembayaran: akrual tetap utuh ─────────────────

    public function test_pembatalan_request_pembayaran_tidak_membalik_akrual_tidak_touch_kas(): void
    {
        [$entry] = $this->siapkanHonor(1_000_000, 50_000);

        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);
        app(ApHonorService::class)->approvePayment($pembayaran->id, self::AKTOR_UJI);

        $hasil = app(ApHonorService::class)->cancelPayment($pembayaran->id, self::AKTOR_UJI, 'Salah input');

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $entry->refresh();
        $this->assertSame(LedgerEntry::STATUS_BELUM_DIBAYAR, $entry->status_pembayaran);

        // Entitlement masih sah → beban, utang honor, dan pajak tetap berdiri.
        $this->assertEqualsWithDelta(1_000_000.0, $this->glNetto($this->coa('5101')->id), 0.01);
        $this->assertEqualsWithDelta(-950_000.0, $this->glNetto($this->coa('2107')->id), 0.01);
        $this->assertEqualsWithDelta(-50_000.0, $this->glNetto($this->coa('2102')->id), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->glNetto($this->coa('1102')->id), 0.01);

        // Tidak ada jurnal pembalik akrual.
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->where('ref_id', $entry->id)
                ->count()
        );
    }

    public function test_pembatalan_request_pembayaran_setelah_jurnal_settlement_ditolak_tanpa_pergerakan_kas(): void
    {
        [$entry] = $this->siapkanHonor(1_000_000, 50_000);

        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);
        app(ApHonorService::class)->approvePayment($pembayaran->id, self::AKTOR_UJI);
        app(SettlementJournalService::class)->recordApHonorSettlement($pembayaran, null, self::AKTOR_UJI);

        $saldoBankSebelum = $this->glNetto($this->coa('1102')->id);

        $hasil = app(ApHonorService::class)->cancelPayment($pembayaran->id, self::AKTOR_UJI, 'Salah bayar');

        $this->assertFalse($hasil['success'], 'Pembatalan setelah jurnal settlement harus ditolak.');

        // Tidak ada jurnal pembalik settlement (Dr Bank) yang dibuat.
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', SettlementJournalService::REF_AP_HONOR_REVERSAL)
                ->where('ref_id', $pembayaran->id)
                ->count(),
            'Tidak boleh ada jurnal pembalik settlement yang membuat kas masuk.'
        );

        $this->assertEqualsWithDelta(
            $saldoBankSebelum,
            $this->glNetto($this->coa('1102')->id),
            0.01,
            'Kas/bank tidak boleh bergerak saat pembatalan ditolak.'
        );

        $entry->refresh();
        $this->assertSame(LedgerEntry::STATUS_LUNAS, $entry->status_pembayaran);
    }

    // ─── ACC-38: status pembayaran dari bukti ────────────────────────────

    public function test_status_pembayaran_diturunkan_dari_jurnal_settlement(): void
    {
        [$entry] = $this->siapkanHonor(1_000_000, 50_000);

        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);
        app(ApHonorService::class)->approvePayment($pembayaran->id, self::AKTOR_UJI);

        $state = app(ApHonorService::class)->paymentState($pembayaran->fresh());
        $this->assertSame(ApHonorService::STATUS_PEMBAYARAN_DIAJUKAN, $state['status_pembayaran']);
        $this->assertFalse($state['sudah_dijurnal']);
        $this->assertFalse($state['akuntansi_lengkap'], 'Request disetujui tanpa jurnal settlement berarti akuntansi belum lengkap.');

        app(SettlementJournalService::class)->recordApHonorSettlement($pembayaran, null, self::AKTOR_UJI);

        $state = app(ApHonorService::class)->paymentState($pembayaran->fresh());
        $this->assertSame(ApHonorService::STATUS_PEMBAYARAN_DIBAYAR, $state['status_pembayaran']);
        $this->assertTrue($state['sudah_dijurnal']);
        $this->assertTrue($state['akuntansi_lengkap']);
        $this->assertNotNull($state['jurnal_nomor']);
    }

    public function test_kpi_dasbor_tidak_menghitung_pembayaran_yg_belum_dijurnal_sebagai_dibayar(): void
    {
        [$entry] = $this->siapkanHonor(1_000_000, 50_000);

        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);
        app(ApHonorService::class)->approvePayment($pembayaran->id, self::AKTOR_UJI);

        $kpi = app(ApHonorService::class)->dashboardSnapshot()['kpi'];
        $this->assertEqualsWithDelta(0.0, (float) $kpi['total_dibayar_bulan_ini'], 0.01);
        $this->assertEqualsWithDelta(950_000.0, (float) $kpi['total_disetujui_bulan_ini'], 0.01);
        $this->assertEqualsWithDelta(
            950_000.0,
            (float) $kpi['total_disetujui_belum_dijurnal_bulan_ini'],
            0.01,
            'Pembayaran yang disetujui tapi belum ter-jurnal harus terlihat sebagai selisih.'
        );
        $this->assertEqualsWithDelta(1.0, (float) $kpi['jumlah_disetujui_belum_dijurnal_bulan_ini'], 0.01);

        app(SettlementJournalService::class)->recordApHonorSettlement($pembayaran, null, self::AKTOR_UJI);

        $kpi = app(ApHonorService::class)->dashboardSnapshot()['kpi'];
        $this->assertEqualsWithDelta(950_000.0, (float) $kpi['total_dibayar_bulan_ini'], 0.01);
        $this->assertEqualsWithDelta(950_000.0, (float) $kpi['total_disetujui_bulan_ini'], 0.01);
        $this->assertEqualsWithDelta(
            0.0,
            (float) $kpi['total_disetujui_belum_dijurnal_bulan_ini'],
            0.01,
            'Setelah jurnal settlement ada, tidak ada lagi selisih disetujui-belum-dijurnal.'
        );
    }

    // ─── Rekonsiliasi GL ↔ honor ──────────────────────────────────────────

    public function test_rekonsiliasi_mendeteksi_akrual_yang_hilang(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 0);

        $hasil = app(HonorReconciliationService::class)->rekonsiliasi();

        $kode = collect($hasil['temuan'])->pluck('kode');
        $this->assertTrue(
            $kode->contains(HonorReconciliationService::ISSUE_AKRUAL_TIDAK_ADA),
            'Entry honor tanpa jurnal akrual harus terdeteksi.'
        );
    }

    public function test_rekonsiliasi_mendeteksi_pembayaran_yang_belum_dijurnal(): void
    {
        [$entry] = $this->siapkanHonor(1_000_000, 50_000);

        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);
        app(ApHonorService::class)->approvePayment($pembayaran->id, self::AKTOR_UJI);

        $hasil = app(HonorReconciliationService::class)->rekonsiliasi();

        $kode = collect($hasil['temuan'])->pluck('kode');
        $this->assertTrue(
            $kode->contains(HonorReconciliationService::ISSUE_PEMBAYARAN_TANPA_JURNAL),
            'Pembayaran yang disetujui tapi belum dijurnal harus terdeteksi.'
        );
    }

    public function test_rekonsiliasi_hanya_baca_dan_hasilnya_stabil(): void
    {
        [$entry] = $this->siapkanHonor(1_000_000, 50_000);

        $sebelum = [
            'jurnal' => DB::table('jurnal_umum')->count(),
            'detail' => DB::table('jurnal_umum_detail')->count(),
            'entries' => DB::table('ledger_entries')->count(),
        ];

        $svc = app(HonorReconciliationService::class);
        $pertama = $svc->rekonsiliasi();
        $kedua = $svc->rekonsiliasi();

        $this->assertEquals($pertama, $kedua, 'Laporan rekonsiliasi harus stabil di pembacaan berulang.');
        $this->assertEquals($sebelum['jurnal'], DB::table('jurnal_umum')->count());
        $this->assertEquals($sebelum['detail'], DB::table('jurnal_umum_detail')->count());
        $this->assertEquals($sebelum['entries'], DB::table('ledger_entries')->count());
    }

    public function test_rekonsiliasi_mendeteksi_entitlement_dibatalkan_tanpa_jurnal_pembalik(): void
    {
        [$entry] = $this->siapkanHonor();

        $entry->forceFill(['status_pembayaran' => LedgerEntry::STATUS_DIBATALKAN])->save();

        $hasil = app(HonorReconciliationService::class)->rekonsiliasi();

        $kode = collect($hasil['temuan'])->pluck('kode');
        $this->assertTrue(
            $kode->contains(HonorReconciliationService::ISSUE_ENTITLEMENT_TIDAK_KONSISTEN),
            'Entitlement berstatus dibatalkan tanpa jurnal pembalik harus terdeteksi.'
        );
    }

    /**
     * Pembayaran honor yang sudah disetujui.
     */
    private function buatPembayaranHonor(LedgerEntry $entry, float $nominal): PembayaranHonor
    {
        $pembayaran = PembayaranHonor::create([
            'id' => (string) Str::uuid(),
            'nomor_pembayaran' => 'BYR/2026/03/'.Str::upper(Str::random(4)),
            'tanggal_pembayaran' => now()->toDateString(),
            'metode' => PembayaranHonor::METODE_TRANSFER,
            'total_nominal' => $nominal,
            'status' => PembayaranHonor::STATUS_DRAFT,
            'dibuat_oleh' => self::AKTOR_UJI,
        ]);

        PembayaranHonorDetail::create([
            'id' => (string) Str::uuid(),
            'pembayaran_honor_id' => $pembayaran->id,
            'ledger_entry_id' => $entry->id,
            'nominal_dibayar' => $nominal,
        ]);

        return $pembayaran;
    }
}
