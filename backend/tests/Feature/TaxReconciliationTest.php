<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\HutangPajak;
use App\Models\LedgerEntry;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\HutangPajakService;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Keuangan\TaxReconciliationService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch C.3A — rekonsiliasi GL vs subledger pajak (C3A-04).
 *
 * Sifat laporan yang diuji:
 *
 *   1. Dua sisi dihitung dari sumber yang berbeda (jurnal_umum_detail vs
 *      hutang_pajak), bukan satu sisi disalin dari sisi lain.
 *   2. Selisih diklasifikasi — cocok / selisih / tidak dapat dilakukan —
 *      dan tidak pernah dipaksa jadi nol.
 *   3. Kewajiban tanpa provenance tidak dilaporkan sebagai pasangan yang
 *      seimbang.
 *   4. Laporan read-only: tidak ada satu pun baris yang berubah.
 *   5. Tenant-aware: hanya kewajiban lemma aktif yang dihitung.
 */
class TaxReconciliationTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const TANGGAL = '2026-03-10';

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    public function test_rekonsiliasi_melaporkan_seimbang_saat_gl_dan_subledger_cocok(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $hasil = $this->rekonsiliasi();

        $this->assertSame('seimbang', $hasil['status']);
        $this->assertSame('0.00', $hasil['selisih']);
        $this->assertSame('50000.00', $hasil['gl']['saldo']);
        $this->assertSame('50000.00', $hasil['subledger']['sisa']);
        $this->assertSame(1, $hasil['ringkasan']['cocok']);
        $this->assertSame(0, $hasil['ringkasan']['selisih']);
    }

    public function test_rekonsiliasi_melaporkan_gl_tanpa_subledger_sebagai_selisih(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        // Baris subledger hilang: GL tetap mengakui kewajiban, tapi tidak
        // ada rinciannya. Ini persis gejala ACC-07 dan harus dilaporkan
        // sebagai selisih — bukan dianggap/seimbang.
        DB::table('hutang_pajak')->delete();

        $hasil = $this->rekonsiliasi();

        $this->assertSame('selisih', $hasil['status']);
        $this->assertSame('50000.00', $hasil['selisih']);
        $this->assertSame('50000.00', $hasil['gl']['saldo']);
        $this->assertSame('0.00', $hasil['subledger']['sisa']);

        $kategori = array_column($hasil['item'], 'kategori');

        $this->assertContains(
            TaxReconciliationService::KATEGORI_GL_TANPA_SUBLEDGER,
            $kategori,
            'Pengakuan GL tanpa baris subledger harus diklasifikasi sebagai selisih.'
        );
        $this->assertNotContains(
            TaxReconciliationService::KATEGORI_COCOK,
            $kategori,
            'Kewajiban tanpa pasangan subledger tidak boleh dilaporkan sebagai cocok.'
        );
    }

    public function test_rekonsiliasi_tidak_memperlakukan_kewajiban_tanpa_provenance_sebagai_cocok(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        // Kewajiban tanpa sumber, tanpa pembayaran, dan tanpa akun
        // pembuat: tidak bisa diatribusikan ke lembaga mana pun.
        HutangPajak::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'jenis_pajak' => HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI,
            'nama_wajib_pajak' => 'Tanpa Provenance',
            'nomor_pembayaran' => 'BYR/UJI/9',
            'tanggal_pembayaran_honor' => '2026-03-15',
            'dpp' => 500_000,
            'tarif_persen' => 5,
            'jumlah_pajak' => 25_000,
            'status' => HutangPajak::STATUS_BELUM_DIBAYAR,
            'tanggal_jatuh_tempo' => '2026-04-30',
            'dibuat_oleh' => null,
        ]);

        $idTanpaProvenance = DB::table('hutang_pajak')
            ->where('nama_wajib_pajak', 'Tanpa Provenance')
            ->value('id');

        $hasil = $this->rekonsiliasi();

        $kategori = array_column($hasil['item'], 'kategori');

        $this->assertSame(
            1,
            count(array_keys($kategori, TaxReconciliationService::KATEGORI_COCOK)),
            'Hanya kewajiban yang punya pengakuan GL yang boleh dihitung sebagai cocok.'
        );

        foreach ($hasil['item'] as $baris) {
            $this->assertNotSame(
                $idTanpaProvenance,
                $baris['hutang_id'] ?? null,
                'Kewajiban tanpa provenance tidak boleh dilaporkan sebagai pasangan yang seimbang.'
            );
        }

        $this->assertSame(
            1,
            $hasil['ringkasan']['cocok'],
            'Hanya kewajiban yang punya pengakuan GL yang boleh dihitung sebagai cocok.'
        );

        // Baris tanpa provenance tidak boleh ikut dihitung sebagai sisa
        // subledger: nilainya bisa milik tenant lain.
        $this->assertSame('50000.00', $hasil['subledger']['sisa']);

        $adaKeterbatasan = collect($hasil['keterbatasan'])
            ->contains(fn ($k) => str_contains($k, 'provenance hilang'));

        $this->assertTrue(
            $adaKeterbatasan,
            'Jumlah kewajiban tanpa provenance harus disebut di keterbatasan laporan.'
        );
    }

    public function test_rekonsiliasi_tidak_mengubah_data(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $sebelum = [
            'hutang' => DB::table('hutang_pajak')->get()->map(fn ($r) => (array) $r)->toArray(),
            'jurnal' => DB::table('jurnal_umum')->get()->map(fn ($r) => (array) $r)->toArray(),
            'detail' => DB::table('jurnal_umum_detail')->get()->map(fn ($r) => (array) $r)->toArray(),
        ];

        $this->rekonsiliasi();
        $this->rekonsiliasi();

        $sesudah = [
            'hutang' => DB::table('hutang_pajak')->get()->map(fn ($r) => (array) $r)->toArray(),
            'jurnal' => DB::table('jurnal_umum')->get()->map(fn ($r) => (array) $r)->toArray(),
            'detail' => DB::table('jurnal_umum_detail')->get()->map(fn ($r) => (array) $r)->toArray(),
        ];

        $this->assertSame($sebelum, $sesudah, 'Rekonsiliasi pajak tidak boleh menulis apa pun.');
    }

    public function test_rekonsiliasi_membatasi_diri_pada_lembaga_aktif(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklusA = $this->makeSiklus($this->makeFaskes('RS A'), $lembagaA->id);
        $entryA = $this->makeHonorEntry($siklusA, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        app(AccrualJournalService::class)->recordBebanHonor($entryA, self::USER_ID);

        $lembagaB = $this->makeLembaga('Lembaga B');
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklusB = $this->makeSiklus($this->makeFaskes('RS B'), $lembagaB->id);
        $entryB = $this->makeHonorEntry($siklusB, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 3_000_000, 90_000);
        app(AccrualJournalService::class)->recordBebanHonor($entryB, self::USER_ID);

        $hasil = $this->rekonsiliasi();

        $this->assertSame($lembagaB->id, $hasil['lembaga_id']);
        $this->assertSame('90000.00', $hasil['gl']['saldo'], 'GL harus hanya memuat kewajiban lembaga B.');
        $this->assertSame('90000.00', $hasil['subledger']['sisa'], 'Subledger harus hanya memuat kewajiban lembaga B.');
        $this->assertSame('0.00', $hasil['selisih']);
    }

    public function test_endpoint_rekonsiliasi_menampilkan_laporan_dan_tidak_menulis_data(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();
        session(['lembaga_id' => $user->lembaga_id]);

        $sebelum = [
            'hutang' => DB::table('hutang_pajak')->count(),
            'jurnal' => DB::table('jurnal_umum')->count(),
        ];

        $res = $this->actingAs($user, 'sanctum')->getJson('/api/keuangan/hutang-pajak/rekonsiliasi');

        $res->assertOk();
        $res->assertJsonPath('data.lembaga_id', $user->lembaga_id);
        $res->assertJsonStructure(['data' => ['status', 'selisih', 'gl', 'subledger', 'item', 'keterbatasan']]);

        $this->assertSame(
            $sebelum,
            [
                'hutang' => DB::table('hutang_pajak')->count(),
                'jurnal' => DB::table('jurnal_umum')->count(),
            ],
            'Endpoint rekonsiliasi tidak boleh menulis apa pun.'
        );
    }

    public function test_endpoint_rekonsiliasi_menolak_tamu(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->getJson('/api/keuangan/hutang-pajak/rekonsiliasi')->assertUnauthorized();
    }

    /**
     * C.3B-09 — setor di GL tanpa bukti setor terverifikasi.
     *
     * Jurnal setor PPh 21 yang ada tanpa bukti yang sudah diverifikasi
     * tidak boleh dilaporkan sebagai pasangan yang sehat.
     */
    public function test_rekonsiliasi_menandai_setor_tanpa_bukti_verifikasi(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $hutangId = HutangPajakService::idObyekPajak($entry->id);

        // Jurnal setor dibuat tanpa bukti yang diverifikasi — keadaan
        // yang harus terlihat sebagai selisih, bukan "cocok".
        $this->buatJurnalSetor($hutangId, '50000.00');

        $hasil = $this->rekonsiliasi();

        $kategori = array_column($hasil['item'], 'kategori');

        $this->assertContains(
            TaxReconciliationService::KATEGORI_PELUNASAN_TANPA_BUKTI,
            $kategori,
            'Setor tanpa bukti terverifikasi harus diklasifikasi sebagai selisih.',
        );

        // Yang dicatat sebagai "cokok" hanya pengakuan akrual, bukan
        // jurnal setor tanpa bukti.
        foreach ($hasil['item'] as $baris) {
            if (($baris['ref_type'] ?? null) === SettlementJournalService::REF_AP_PAJAK_SETTLEMENT) {
                $this->assertNotSame(
                    TaxReconciliationService::KATEGORI_COCOK,
                    $baris['kategori'],
                    'Jurnal setor tanpa bukti terverifikasi tidak boleh dilaporkan sebagai cocok.',
                );
            }
        }

        $this->assertSame('selisih', $hasil['status']);
    }

    /**
     * C.3B-09 — kewajiban terganda untuk event sumber yang sama.
     */
    public function test_rekonsiliasi_menandai_kewajiban_terganda(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        // Kewajiban kedua untuk event yang sama. Provenance eksplisit
        // (M-15) diisi penuh supaya CHECK all-or-none terpenuhi.
        HutangPajak::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'jenis_pajak' => HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI,
            'nama_wajib_pajak' => 'Ganda',
            'nomor_pembayaran' => 'BYR/UJI/10',
            'tanggal_pembayaran_honor' => '2026-03-15',
            'dpp' => 500_000,
            'tarif_persen' => 5,
            'jumlah_pajak' => 25_000,
            'status' => HutangPajak::STATUS_BELUM_DIBAYAR,
            'tanggal_jatuh_tempo' => '2026-04-30',
            'dibuat_oleh' => null,
            'ledger_entry_id' => $entry->id,
            'source_type' => 'akrual_beban_honor',
            'source_id' => $entry->id,
            'lembaga_id' => (string) session('lembaga_id'),
        ]);

        $hasil = $this->rekonsiliasi();

        $kategori = array_column($hasil['item'], 'kategori');

        $this->assertContains(
            TaxReconciliationService::KATEGORI_DUPLIKAT,
            $kategori,
            'Kewobligasi yang berasal dari event sumber yang sama harus ditandai duplikat.',
        );
        $this->assertSame('selisih', $hasil['status']);
    }

    /**
     * C.3B-09 — jurnal yang merujuk kewajiban milik lemma lain.
     *
     * Yang dilaporkan hanya fakta crossing-nya. Nominal maupun data
     * lain milik tenant lain tidak boleh ikut ke keluaran.
     */
    public function test_rekonsiliasi_menandai_jurnal_yang_merujuk_kewajiban_tenant_lain(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklusA = $this->makeSiklus($this->makeFaskes('RS A'), $lembagaA->id);
        $entryA = $this->makeHonorEntry($siklusA, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        app(AccrualJournalService::class)->recordBebanHonor($entryA, self::USER_ID);

        $lembagaB = $this->makeLembaga('Lembaga B');
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklusB = $this->makeSiklus($this->makeFaskes('RS B'), $lembagaB->id);
        $entryB = $this->makeHonorEntry($siklusB, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 3_000_000, 90_000);
        app(AccrualJournalService::class)->recordBebanHonor($entryB, self::USER_ID);

        $hutangB = HutangPajakService::idObyekPajak($entryB->id);

        // Jurnal di lemma A yang merujuk kewajiban milik lemma B.
        $coaUtangA = DB::table('coa')->where('lembaga_id', $lembagaA->id)->where('kode', '2102')->value('id');
        $coaBankA = DB::table('coa')->where('lembaga_id', $lembagaA->id)->where('kode', '1102')->value('id');

        // Nominal jurnal sengaja berbeda dari nominal kewajiban tenant
        // lain, supaya kebocoran nominal bisa dibedakan dari nominal
        // jurnal milik tenant aktif ini.
        $this->buatJurnalSetor($hutangB, '12345.00', $lembagaA->id, $coaUtangA, $coaBankA);

        $hasil = app(TaxReconciliationService::class)->rekonsiliasi(
            $lembagaA->id,
            Carbon::parse(self::TANGGAL),
        );

        $kategori = array_column($hasil['item'], 'kategori');

        $this->assertContains(
            TaxReconciliationService::KATEGORI_TANPA_LEGITIMASI_TENANT,
            $kategori,
            'Jurnal yang merujuk kewajiban tenant lain harus ditandai lintas tenant.',
        );

        // Tidak boleh ada nominal tenant lain yang bocor ke keluaran.
        $json = json_encode($hasil, JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString(
            '90000.00',
            $json,
            'Nominal kewajiban tenant lain tidak boleh ikut ke laporan tenant aktif.',
        );
        $this->assertStringNotContainsString(
            $hutangB,
            $json,
            'Identitas kewajiban tenant lain tidak boleh ikut ke laporan tenant aktif.',
        );
    }

    /**
     * Jurnal setor PPh 21 yang dibuat langsung di database.
     *
     * Dipakai untuk merekonstruksi keadaan yang tidak boleh muncul
     * lewat jalur aplikasi: jurnal setor tanpa bukti terverifikasi,
     * dan jurnal yang merujuk kewajiban milik tenant lain.
     */
    private function buatJurnalSetor(
        string $hutangId,
        string $nominal,
        ?string $lembagaId = null,
        ?string $coaUtangId = null,
        ?string $coaBankId = null,
    ): string {
        $lembagaId ??= (string) session('lembaga_id');
        $coaUtangId ??= (string) DB::table('coa')->where('lembaga_id', $lembagaId)->where('kode', '2102')->value('id');
        $coaBankId ??= (string) DB::table('coa')->where('lembaga_id', $lembagaId)->where('kode', '1102')->value('id');

        $jurnalId = (string) Str::uuid();

        DB::table('jurnal_umum')->insert([
            'id' => $jurnalId,
            'nomor' => 'BKK/UJI/2026/03/'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Setor PPh 21 uji rekonsiliasi',
            'ref_type' => SettlementJournalService::REF_AP_PAJAK_SETTLEMENT,
            'ref_id' => $hutangId,
            'lembaga_id' => $lembagaId,
            'dibuat_oleh' => null,
            'total_debit' => $nominal,
            'total_kredit' => $nominal,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('jurnal_umum_detail')->insert([
            [
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnalId,
                'coa_id' => $coaUtangId,
                'debit' => $nominal,
                'kredit' => 0,
                'keterangan' => 'Utang PPh 21',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnalId,
                'coa_id' => $coaBankId,
                'debit' => 0,
                'kredit' => $nominal,
                'keterangan' => 'Bank',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return $jurnalId;
    }

    // ─── Pembantu ───────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function rekonsiliasi(): array
    {
        return app(TaxReconciliationService::class)->rekonsiliasi(
            (string) session('lembaga_id'),
            Carbon::parse(self::TANGGAL),
        );
    }
}
