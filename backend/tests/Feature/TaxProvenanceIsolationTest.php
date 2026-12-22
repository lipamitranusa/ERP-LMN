<?php

namespace Tests\Feature;

use App\Models\HutangPajak;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Models\SiklusAkreditasi;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\HutangPajakService;
use App\Services\Keuangan\TaxProvenanceResolver;
use App\Services\Keuangan\TaxReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\AktorUji;
use Tests\TestCase;

/**
 * Batch C.3B-04 — provenance pajak, isolasi tenant, dan kompatibilitas
 * baris legacy.
 *
 * Yang diuji di sini:
 *
 *   1. **Baris baru membawa provenance eksplisit.** Kewajiban yang lahir
 *      saat akrual maupun saat pembayaran honor menyimpan sumber dan
 *      tenantnya di kolom tersendiri — bukan di `catatan`.
 *   2. **`catatan` bukan otoritas.** Catatan pengguna tidak pernah dipakai
 *      untuk menentukan siapa pemilik sebuah kewajiban, dan baris baru
 *      yang catatannya dipalsukan tidak berpindah tenant.
 *   3. **Baris legacy tetap terbaca.** Penanda akrual pada `catatan` milik
 *      baris lama tetap menjadi bukti kepemilikan yang sah.
 *   4. **Konflik fail-closed.** Dua sumber yang menunjuk tenant berbeda
 *      membuat baris tidak terlihat oleh siapa pun.
 *   5. **Tidak ada kebocoran lintas tenant.** Laporan rekonsiliasi tidak
 *      menyebut jumlah kewajiban milik tenant lain.
 *   6. **Selisih nol belum tentu seimbang.** Kewajiban tanpa provenance
 *      membuat laporan tidak berstatus "seimbang".
 */
class TaxProvenanceIsolationTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = AktorUji::ID;

    // ─────────────────────────────────────────────────────────────────────
    // 1. Provenance eksplisit pada baris baru
    // ─────────────────────────────────────────────────────────────────────

    public function test_kewajiban_akrual_baru_menulis_provenance_eksplisit_dan_catatan_tetap_kosong(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $entry = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes()));

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $row = DB::table('hutang_pajak')->first();

        $this->assertNotNull($row);
        $this->assertSame($entry->id, $row->ledger_entry_id, 'Sumber akrual harus tersimpan di kolom eksplisit.');
        $this->assertSame(HutangPajak::SUMBER_AKRUAL, $row->source_type);
        $this->assertSame($entry->id, $row->source_id);
        $this->assertSame($lembaga->id, $row->lembaga_id);
        $this->assertNull(
            $row->catatan,
            '`catatan` milik pengguna; penanda provenance tidak boleh ditulis ke sana.'
        );
    }

    public function test_kewajiban_pembayaran_baru_menulis_provenance_eksplisit(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $entry = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes()));
        $pembayaran = $this->buatPembayaranHonor($entry);

        app(HutangPajakService::class)->createFromPembayaran($pembayaran, self::USER_ID);

        $row = DB::table('hutang_pajak')->where('pembayaran_honor_id', $pembayaran->id)->first();

        $this->assertNotNull($row);
        $this->assertSame(HutangPajak::SUMBER_PEMBAYARAN, $row->source_type);
        $this->assertSame($pembayaran->id, $row->source_id);
        $this->assertSame($lembaga->id, $row->lembaga_id);
        $this->assertNull($row->catatan);
    }

    public function test_provenance_terbaca_lewat_resolver_dan_kolom_eksplisit(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $entry = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes()));
        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $hutang = HutangPajak::withoutGlobalScope('lembaga')->firstOrFail();
        $hasil = app(TaxProvenanceResolver::class)->resolve($hutang->id);

        $this->assertSame($lembaga->id, $hasil['tenant_id']);
        $this->assertFalse($hasil['konflik']);
        $this->assertSame($entry->id, $hasil['ledger_entry_id']);
        $this->assertSame(HutangPajak::SUMBER_AKRUAL, $hasil['sumber']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // 2. Isolasi tenant
    // ─────────────────────────────────────────────────────────────────────

    public function test_kewajiban_akrual_hanya_terlihat_oleh_lembaga_pemiliknya(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $entryA = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes('RS A')));
        app(AccrualJournalService::class)->recordBebanHonor($entryA, self::USER_ID);

        $this->assertCount(1, HutangPajak::all(), 'Kewajiban harus terlihat oleh pemiliknya.');

        $lembagaB = $this->makeLembaga('Lembaga B');
        $this->assertCount(0, HutangPajak::all(), 'Kewajiban lembaga lain tidak boleh terlihat.');
        $this->assertNotSame($lembagaA->id, $lembagaB->id);
    }

    public function test_aktor_pembuat_bukan_bukti_kepemilikan_tenant(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        // Baris tanpa provenance apa pun, tapi dibuat oleh akun milik
        // lembaga aktif. Akun aktor bukan bukti kepemilikan.
        $id = (string) Str::uuid();

        DB::table('hutang_pajak')->insert([
            'id' => $id,
            'jenis_pajak' => HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI,
            'nama_wajib_pajak' => 'Tanpa Provenance',
            'nomor_pembayaran' => 'BYR/2026/03/9999',
            'tanggal_pembayaran_honor' => '2026-03-10',
            'dpp' => 100000,
            'tarif_persen' => 5,
            'jumlah_pajak' => 5000,
            'status' => HutangPajak::STATUS_BELUM_DIBAYAR,
            'dibuat_oleh' => self::USER_ID,
            'created_at' => '2026-03-10 00:00:00',
            'updated_at' => '2026-03-10 00:00:00',
        ]);

        $this->assertCount(0, HutangPajak::all(), 'Aktor pembuat tidak boleh dipakai sebagai bukti tenant.');

        $hasil = app(TaxProvenanceResolver::class)->resolve($id);

        $this->assertNull($hasil['tenant_id']);
        $this->assertSame(HutangPajak::SUMBER_TANPA_PROVENANCE, $hasil['sumber']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // 3. Catatan pengguna tidak boleh menjadi provenance
    // ─────────────────────────────────────────────────────────────────────

    public function test_catatan_pengguna_tidak_dapat_meniru_provenance_tenant_lain(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $entryA = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes('RS A')));
        app(AccrualJournalService::class)->recordBebanHonor($entryA, self::USER_ID);

        $hutangA = HutangPajak::withoutGlobalScope('lembaga')->firstOrFail();

        // Catatan belonging A dipalsukan supaya menunjuk event milik
        // lembaga lain.
        $entryB = $this->entryMilikLembagaLain();
        HutangPajak::withoutGlobalScope('lembaga')
            ->whereKey($hutangA->id)
            ->update(['catatan' => HutangPajak::CATATAN_PROVENANCE_AKRUAL.$entryB->id]);

        $this->assertCount(1, HutangPajak::all(), 'Kewajiban tetap milik lembaga asalnya.');

        $this->makeLembaga('Lembaga B');
        $this->assertCount(
            0,
            HutangPajak::all(),
            'Catatan yang dipalsukan tidak boleh memindahkan kewajiban ke lembaga lain.'
        );

        $hasil = app(TaxProvenanceResolver::class)->resolve($hutangA->id);

        $this->assertSame($lembagaA->id, $hasil['tenant_id'], 'Sumber eksplisit menang atas catatan.');
    }

    // ─────────────────────────────────────────────────────────────────────
    // 4. Baris legacy
    // ─────────────────────────────────────────────────────────────────────

    public function test_baris_legacy_dengan_penanda_akrual_masih_terbaca_oleh_pemiliknya(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $entry = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes()));

        // Baris legacy: keempat kolom provenance kosong, sumbernya hanya
        // ada di penanda `catatan`.
        $id = (string) Str::uuid();

        DB::table('hutang_pajak')->insert([
            'id' => $id,
            'jenis_pajak' => HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI,
            'nama_wajib_pajak' => 'Penerima Uji',
            'nomor_pembayaran' => 'JU/LEGACY/2026/03/0001',
            'tanggal_pembayaran_honor' => '2026-03-10',
            'dpp' => 500000,
            'tarif_persen' => 5,
            'jumlah_pajak' => 50000,
            'status' => HutangPajak::STATUS_BELUM_DIBAYAR,
            'catatan' => HutangPajak::CATATAN_PROVENANCE_AKRUAL.$entry->id,
            'created_at' => '2026-03-10 00:00:00',
            'updated_at' => '2026-03-10 00:00:00',
        ]);

        $this->assertCount(1, HutangPajak::all(), 'Baris legacy harus tetap terlihat oleh pemiliknya.');

        $hasil = app(TaxProvenanceResolver::class)->resolve($id);

        $this->assertSame($lembaga->id, $hasil['tenant_id']);
        $this->assertSame($entry->id, $hasil['ledger_entry_id']);
    }

    public function test_penanda_legacy_yang_dilengkapi_catatan_pengguna_tetap_terbaca(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $entry = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes()));
        $id = (string) Str::uuid();

        DB::table('hutang_pajak')->insert([
            'id' => $id,
            'jenis_pajak' => HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI,
            'nama_wajib_pajak' => 'Penerima Uji',
            'nomor_pembayaran' => 'JU/LEGACY/2026/03/0002',
            'tanggal_pembayaran_honor' => '2026-03-10',
            'dpp' => 500000,
            'tarif_persen' => 5,
            'jumlah_pajak' => 50000,
            'status' => HutangPajak::STATUS_BELUM_DIBAYAR,
            'catatan' => HutangPajak::CATATAN_PROVENANCE_AKRUAL.$entry->id.' | Catatan pengguna',
            'created_at' => '2026-03-10 00:00:00',
            'updated_at' => '2026-03-10 00:00:00',
        ]);

        $this->assertCount(1, HutangPajak::all());
        $this->assertSame(
            $entry->id,
            app(TaxProvenanceResolver::class)->resolve($id)['ledger_entry_id'],
            'Catatan pengguna yang menempel setelah penanda tidak boleh menggeser UUID sumber.'
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // 5. Konflik fail-closed
    // ─────────────────────────────────────────────────────────────────────

    public function test_konflik_kepemilikan_men_fail_closed_dan_tidak_terlihat_oleh_siapa_pun(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $entryA = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes('RS A')));
        app(AccrualJournalService::class)->recordBebanHonor($entryA, self::USER_ID);

        $hutangA = HutangPajak::withoutGlobalScope('lembaga')->firstOrFail();

        // Sumber eksplisit menunjuk lembaga A, tapi event sumbernya milik
        // lembaga lain. Baris ini tidak boleh diatribusikan ke siapa pun.
        $entryB = $this->entryMilikLembagaLain();

        HutangPajak::withoutGlobalScope('lembaga')
            ->whereKey($hutangA->id)
            ->update(['ledger_entry_id' => $entryB->id]);

        $this->assertCount(0, HutangPajak::all(), 'Baris berkonflik tidak boleh terlihat oleh pemiliknya.');

        $this->makeLembaga('Lembaga B');
        $this->assertCount(0, HutangPajak::all(), 'Baris berkonflik tidak boleh terlihat oleh lembaga lain.');

        $hasil = app(TaxProvenanceResolver::class)->resolve($hutangA->id);

        $this->assertNull($hasil['tenant_id'], 'Konflik harus menghasilkan tenant null.');
        $this->assertTrue($hasil['konflik']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // 6. Laporan rekonsiliasi tidak membocorkan tenant lain
    // ─────────────────────────────────────────────────────────────────────

    public function test_laporan_rekonsiliasi_tidak_menyebut_jumlah_kewajiban_tenant_lain(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $entryA = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes('RS A')));
        app(AccrualJournalService::class)->recordBebanHonor($entryA, self::USER_ID);

        // Kewajiban milik lembaga lain.
        $this->makeLembaga('Lembaga B');
        $this->makeStandardCoa();
        $entryB = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes('RS B')));
        app(AccrualJournalService::class)->recordBebanHonor($entryB, self::USER_ID);

        session(['lembaga_id' => $lembagaA->id]);

        $hasil = app(TaxReconciliationService::class)->rekonsiliasi($lembagaA->id);

        foreach ($hasil['keterbatasan'] as $catatan) {
            $this->assertStringNotContainsString(
                'milik lembaga lain tidak dihitung',
                $catatan,
                'Keterbatasan tidak boleh menyebut jumlah kewajiban tenant lain.'
            );

            if (str_contains($catatan, 'tenant lain') || str_contains($catatan, 'bukan milik lembaga ini')) {
                $this->assertDoesNotMatchRegularExpression(
                    '/\d/',
                    $catatan,
                    'Keterbatasan lintas tenant tidak boleh memuat angka.'
                );
            }
        }
    }

    public function test_laporan_rekonsiliasi_tidak_seimbang_bila_masih_ada_kewajiban_tanpa_provenance(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $entry = $this->makeHonorEntry($this->makeSiklus($this->makeFaskes()));
        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        // Kewajiban tanpa provenance — ownership-nya belum dapat dipastikan.
        DB::table('hutang_pajak')->insert([
            'id' => (string) Str::uuid(),
            'jenis_pajak' => HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI,
            'nama_wajib_pajak' => 'Tanpa Provenance',
            'nomor_pembayaran' => 'BYR/2026/03/8888',
            'tanggal_pembayaran_honor' => '2026-03-10',
            'dpp' => 100000,
            'tarif_persen' => 5,
            'jumlah_pajak' => 5000,
            'status' => HutangPajak::STATUS_BELUM_DIBAYAR,
            'created_at' => '2026-03-10 00:00:00',
            'updated_at' => '2026-03-10 00:00:00',
        ]);

        $hasil = app(TaxReconciliationService::class)->rekonsiliasi($lembaga->id);

        $this->assertNotSame(
            'seimbang',
            $hasil['status'],
            'Selisih nol dengan kewajiban tanpa provenance belum boleh disebut seimbang.'
        );
        $this->assertSame('seimbang_dengan_keterbatasan', $hasil['status']);

        $keterbatasan = collect($hasil['keterbatasan'])->implode(' ');

        $this->assertStringContainsString('provenance hilang', $keterbatasan);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Pembantu
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Ledger entry milik lembaga lain, dibuat tanpa menyentuh session
     * tenant aktif.
     */
    private function entryMilikLembagaLain(): LedgerEntry
    {
        $lembagaLain = Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => 'Lembaga Event',
        ]);

        $siklus = SiklusAkreditasi::create([
            'id' => (string) Str::uuid(),
            'faskes_id' => $this->makeFaskes('RS Event')->id,
            'lembaga_id' => $lembagaLain->id,
            'tanggal_pengajuan' => '2026-01-15',
            'status' => 'menunggu_dokumen',
            'status_kelengkapan' => 'lengkap',
            'created_at' => '2026-01-15 08:00:00',
        ]);

        return LedgerEntry::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tipe' => LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
            'status_pembayaran' => LedgerEntry::STATUS_BELUM_DIBAYAR,
            'nominal_bruto' => 1_000_000,
            'potongan_ppn' => 0,
            'potongan_pph' => 50_000,
            'nominal_neto' => 950_000,
            'detail' => ['penerima_nama' => 'Penerima Event'],
            'created_at' => '2026-03-05 09:00:00',
        ]);
    }

    /**
     * Pembayaran honor berisi satu line item.
     */
    private function buatPembayaranHonor(LedgerEntry $entry): PembayaranHonor
    {
        $pembayaran = PembayaranHonor::create([
            'id' => (string) Str::uuid(),
            'nomor_pembayaran' => 'BYR/UJI/'.strtoupper(Str::random(6)),
            'tanggal_pembayaran' => '2026-03-10',
            'total_nominal' => 950_000,
            'metode' => PembayaranHonor::METODE_TRANSFER,
            'status' => PembayaranHonor::STATUS_DISETUJUI,
            'dibuat_oleh' => null,
        ]);

        PembayaranHonorDetail::create([
            'id' => (string) Str::uuid(),
            'pembayaran_honor_id' => $pembayaran->id,
            'ledger_entry_id' => $entry->id,
            'nominal_dibayar' => 950_000,
        ]);

        return $pembayaran;
    }
}
