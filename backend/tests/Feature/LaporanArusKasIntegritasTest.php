<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\Lembaga;
use App\Services\Keuangan\LaporanKeuanganService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Integritas arus kas — ACC-15 / TC-ACC-068, 091, 092, 093.
 *
 * Aturan yang diuji:
 *
 *   - **Perpindahan internal antar kas/bank milik entitas yang sama bukan
 *     arus kas entitas.** Tidak boleh muncul di total masuk/keluar maupun
 *     di CFO/CFI/CFF.
 *   - **Jurnal campuran** (kas↔kas plus non-kas) hanya bagian eksternal
 *     yang dihitung; bagian internal dipotong, biaya eksternal tetap
 *     tercatat.
 *   - **Movemen kas yang tidak bisa dipetakan** dilaporkan terpisah,
 *     termasuk dalam total pergerakan kas, tetapi tidak diassigned ke
 *     aktivitas mana pun, dan selisih terhadap buku besar tidak dipaksa
 *     menjadi nol.
 *   - **Transaksi tidak berpasangan dengan nominal sama tidak boleh
 *     saling meniadakan** — keduanya tetap terlihat di aktivitasnya.
 *   - Jurnal penutup tidak menghasilkan arus kas.
 *   - Isolasi tenant dan pemotongan tanggal tetap berlaku.
 *
 * Rujukan: QA/PROMPT_BATCH_FR.md FR-07, QA/ACCOUNTING_BUGS.md ACC-15.
 */
class LaporanArusKasIntegritasTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const AKTOR = '00000000-0000-0000-0000-000000000001';

    private const TAHUN = 2026;

    private const BULAN = 3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeLembaga();
        $this->makeAkunPengguna(self::AKTOR);
        $this->makeStandardCoa();
    }

    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }

    private function arusKas(): array
    {
        return app(LaporanKeuanganService::class)->arusKas(['tahun' => self::TAHUN, 'bulan' => self::BULAN]);
    }

    /**
     * Jurnal seimbang lewat jalur jurnal resmi aplikasi.
     *
     * @param  array<int, array{0: string, 1: float, 2: float}>  $baris
     */
    private function buatJurnal(array $baris, string $tanggal = '2026-03-10', string $keterangan = 'Uji arus kas'): void
    {
        $details = array_map(fn (array $b) => [
            'coa_id' => $this->coa($b[0])->id,
            'debit' => $b[1],
            'kredit' => $b[2],
            'keterangan' => 'Uji',
        ], $baris);

        $hasil = $this->accounting()->createJurnal([
            'details' => $details,
            'tanggal' => $tanggal,
            'keterangan' => $keterangan,
            'userId' => self::AKTOR,
        ]);

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
    }

    /**
     * Jurnal mentah — untuk membuat keadaan yang tidak boleh dibiarkan
     * terjadi (jurnal tidak seimbang) supaya lapangannya terlihat.
     *
     * @param  array<int, array{0: string, 1: float, 2: float}>  $baris
     */
    private function buatJurnalMentah(array $baris, string $tanggal, ?string $refType = null): void
    {
        $totalDebit = 0.0;
        $totalKredit = 0.0;

        foreach ($baris as [$kode, $debit, $kredit]) {
            $totalDebit += $debit;
            $totalKredit += $kredit;
        }

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/ARUS/'.Str::upper(Str::random(6)),
            'tanggal' => $tanggal,
            'keterangan' => 'Uji arus kas mentah',
            'ref_type' => $refType,
            'total_debit' => $totalDebit,
            'total_kredit' => $totalKredit,
            'dibuat_oleh' => self::AKTOR,
            'lembaga_id' => session('lembaga_id'),
        ]);

        foreach ($baris as [$kode, $debit, $kredit]) {
            JurnalUmumDetail::withoutGlobalScope('lembaga')->create([
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnal->id,
                'coa_id' => $this->coa($kode)->id,
                'debit' => $debit,
                'kredit' => $kredit,
            ]);
        }
    }

    // ─── Perpindahan internal ────────────────────────────────────────────

    public function test_perpindahan_internal_antar_kas_tidak_menjadi_arus_kas_entitas(): void
    {
        // Dr Bank BCA 10.000.000 / Cr Kas Tunai 10.000.000 — uang pindah
        // tempat, tidak masuk dan tidak keluar dari entitas.
        $this->buatJurnal([['1102', 10_000_000, 0], ['1101', 0, 10_000_000]]);

        $data = $this->arusKas();

        $this->assertEqualsWithDelta(0, $data['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(0, $data['total_keluar'], 0.01);
        $this->assertEqualsWithDelta(0, $data['kenaikan_kas'], 0.01);
        $this->assertEqualsWithDelta(10_000_000, $data['transfer_internal'], 0.01);
        $this->assertEqualsWithDelta(0, $data['aktivitas']['operasi']['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(0, $data['aktivitas']['operasi']['total_keluar'], 0.01);
        $this->assertEqualsWithDelta(0, $data['tanpa_klasifikasi']['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(0, $data['tanpa_klasifikasi']['total_keluar'], 0.01);
        $this->assertEqualsWithDelta(0, $data['selisih'], 0.01);
        $this->assertEqualsWithDelta($data['kas_akhir_buku'], $data['kas_akhir'], 0.01);
    }

    public function test_jurnal_campuran_menahan_bagian_internal_tetapi_mencatat_biaya_eksternal(): void
    {
        // Dr Bank 99 / Dr Beban 1 / Cr Kas 100 — 99 perpindahan internal,
        // 1 biaya bank yang benar-benar keluar.
        $this->buatJurnal([
            ['1102', 99, 0],
            ['5101', 1, 0],
            ['1101', 0, 100],
        ]);

        $data = $this->arusKas();

        $this->assertEqualsWithDelta(99, $data['transfer_internal'], 0.01);
        $this->assertEqualsWithDelta(0, $data['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(1, $data['total_keluar'], 0.01);
        $this->assertEqualsWithDelta(-1, $data['kenaikan_kas'], 0.01);
        $this->assertEqualsWithDelta(1, $data['aktivitas']['operasi']['total_keluar'], 0.01);
        $this->assertEqualsWithDelta(0, $data['selisih'], 0.01);
    }

    // ─── Movemen yang tidak bisa dipetakan ───────────────────────────────

    public function test_perpindahan_kas_tanpa_lawan_dilaporkan_terpisah_dan_tidak_dipaksa_nol(): void
    {
        // Jurnal tidak seimbang: kas masuk 100 tanpa pasangan non-kas.
        $this->buatJurnalMentah([['1101', 100, 0]], '2026-03-10');

        $data = $this->arusKas();

        $this->assertEqualsWithDelta(100, $data['tanpa_klasifikasi']['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(0, $data['aktivitas']['operasi']['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(100, $data['total_masuk'], 0.01);
        $this->assertFalse($data['lengkap'], 'Movemen kas tanpa lawan harus ditandai tidak lengkap.');
        $this->assertNotEmpty($data['peringatan']);
        $this->assertEqualsWithDelta(0, $data['selisih'], 0.01);
    }

    public function test_lawan_dengan_jenis_tidak_dikenal_tidak_diassigned_ke_aktivitas(): void
    {
        $this->makeCoa('1999', 'Akun Tanpa Pemetaan', 'lainnya', Coa::KELOMPOK_KREDIT);

        $this->buatJurnal([['1101', 100, 0], ['1999', 0, 100]]);

        $data = $this->arusKas();

        $this->assertEqualsWithDelta(0, $data['aktivitas']['operasi']['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(100, $data['tanpa_klasifikasi']['total_masuk'], 0.01);
        $this->assertFalse($data['lengkap']);
    }

    // ─── Transaksi biasa dan yang tidak boleh saling meniadakan ──────────

    public function test_penerimaan_dan_pembayaran_biasa_masuk_aktivitas_yang_tepat(): void
    {
        $this->buatJurnal([['1101', 7_000_000, 0], ['4101', 0, 7_000_000]]);
        $this->buatJurnal([['5101', 2_000_000, 0], ['1101', 0, 2_000_000]]);

        $data = $this->arusKas();

        $this->assertEqualsWithDelta(7_000_000, $data['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(2_000_000, $data['total_keluar'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $data['kenaikan_kas'], 0.01);
        $this->assertEqualsWithDelta(7_000_000, $data['aktivitas']['operasi']['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(2_000_000, $data['aktivitas']['operasi']['total_keluar'], 0.01);
        $this->assertEqualsWithDelta(0, $data['selisih'], 0.01);
        $this->assertTrue($data['lengkap']);
    }

    public function test_transaksi_tidak_berpasangan_dengan_nominal_sama_tidak_saling_meniadakan(): void
    {
        // Satu penerimaan 5.000.000 dan satu pembayaran 5.000.000 di jurnal
        // berbeda — keduanya harus tetap terlihat di aktivitasnya.
        $this->buatJurnal([['1101', 5_000_000, 0], ['4101', 0, 5_000_000]], '2026-03-10');
        $this->buatJurnal([['5101', 5_000_000, 0], ['1101', 0, 5_000_000]], '2026-03-20');

        $data = $this->arusKas();

        $this->assertEqualsWithDelta(5_000_000, $data['aktivitas']['operasi']['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $data['aktivitas']['operasi']['total_keluar'], 0.01);
        $this->assertEqualsWithDelta(0, $data['kenaikan_kas'], 0.01);
        $this->assertEqualsWithDelta(0, $data['transfer_internal'], 0.01);
        $this->assertEqualsWithDelta(0, $data['selisih'], 0.01);
    }

    // ─── Batas lain ───────────────────────────────────────────────────────

    public function test_jurnal_penutup_tidak_menghasilkan_arus_kas(): void
    {
        $this->buatJurnalMentah(
            [['1101', 100, 0], ['4101', 0, 100]],
            '2026-03-31',
            'jurnal_penutup_tahun'
        );

        $data = $this->arusKas();

        $this->assertEqualsWithDelta(0, $data['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(0, $data['total_keluar'], 0.01);
        $this->assertEqualsWithDelta(0, $data['transfer_internal'], 0.01);
    }

    public function test_mutasi_setelah_periode_tidak_masuk_periode_laporan(): void
    {
        $this->buatJurnal([['1101', 3_000_000, 0], ['4101', 0, 3_000_000]], '2026-03-10');
        $this->buatJurnal([['1101', 9_000_000, 0], ['4101', 0, 9_000_000]], '2026-04-05');

        $data = $this->arusKas();

        $this->assertEqualsWithDelta(3_000_000, $data['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(3_000_000, $data['kas_akhir_buku'], 0.01);
    }

    public function test_mutasi_lembaga_lain_tidak_masuk_arus_kas(): void
    {
        $this->buatJurnal([['1101', 3_000_000, 0], ['4101', 0, 3_000_000]]);

        $lembagaLain = Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => 'Lembaga Lain Uji Arus Kas',
        ]);

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/LAB/'.Str::upper(Str::random(6)),
            'tanggal' => '2026-03-10',
            'keterangan' => 'Jurnal lembaga lain',
            'total_debit' => 7_000_000,
            'total_kredit' => 7_000_000,
            'dibuat_oleh' => self::AKTOR,
            'lembaga_id' => $lembagaLain->id,
        ]);

        foreach ([['1101', 7_000_000, 0], ['4101', 0, 7_000_000]] as [$kode, $debit, $kredit]) {
            $coa = Coa::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaLain->id)
                ->where('kode', $kode)
                ->first();

            if (! $coa) {
                continue;
            }

            JurnalUmumDetail::withoutGlobalScope('lembaga')->create([
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnal->id,
                'coa_id' => $coa->id,
                'debit' => $debit,
                'kredit' => $kredit,
            ]);
        }

        $data = $this->arusKas();

        $this->assertEqualsWithDelta(3_000_000, $data['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(0, $data['selisih'], 0.01);
    }
}
