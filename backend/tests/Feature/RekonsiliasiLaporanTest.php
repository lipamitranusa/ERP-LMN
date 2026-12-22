<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Services\Keuangan\LaporanKeuanganService;
use App\Services\Keuangan\PenutupanTahunService;
use App\Services\Keuangan\PeriodeTutupService;
use App\Services\Keuangan\RekonsiliasiLaporanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Integritas antar-laporan (Batch FR / FR-03).
 *
 * Test case: TC-ACC-087, TC-ACC-088, TC-ACC-094.
 *
 * Yang diuji di sini:
 *
 *   - Laba rugi = pendapatan − beban, untuk periode berjalan maupun YTD.
 *   - Laba rugi YTD tetap memuat akun yang dinonaktifkan di tengah tahun.
 *   - Neraca, neraca saldo, laba rugi, dan arus kas konsisten satu sama
 *     lain; selisih dilaporkan apa adanya, tidak pernah dipaksa menjadi
 *     nol.
 *   - Setelah penutupan tahunan, hasil tetap konsisten: pemindahan ke
 *     ekuitas dijelaskan, bukan dianggap selisih.
 *
 * Rujukan: QA/PROMPT_BATCH_FR.md FR-03, QA/ACCOUNTING_TEST_CASES.md.
 */
class RekonsiliasiLaporanTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const AKTOR = '00000000-0000-0000-0000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeLembaga();
        $this->makeAkunPengguna(self::AKTOR);
        $this->makeStandardCoa();
        $this->makeCoa('3101', 'Modal Saham', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);
        $this->makeCoa('3102', 'Laba Ditahan', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);
    }

    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }

    /**
     * @param  array<int, array{0: string, 1: float, 2: float}>  $baris
     */
    private function buatJurnal(string $tanggal, array $baris): void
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
            'keterangan' => 'Uji integritas laporan',
            'userId' => self::AKTOR,
        ]);

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
    }

    private function rekonsiliasi(array $filters = []): array
    {
        return app(RekonsiliasiLaporanService::class)->rekonsiliasi($filters);
    }

    // ═══════════════════════════════════════════════════════════════════

    public function test_tc_acc_087_laba_rugi_sama_dengan_pendapatan_dikurangi_beban(): void
    {
        $this->buatJurnal('2026-03-10', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2026-03-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);
        $this->buatJurnal('2026-04-05', [['5102', 1_000_000, 0], ['1101', 0, 1_000_000]]);

        $laporan = app(LaporanKeuanganService::class)
            ->labaRugi(['tahun' => 2026, 'bulan' => 3]);

        $totalPendapatanPeriode = array_sum(array_column($laporan['pendapatan']['items'], 'nilai_periode'));
        $totalBebanPeriode = array_sum(array_column($laporan['beban']['items'], 'nilai_periode'));

        $this->assertEqualsWithDelta(
            $totalPendapatanPeriode - $totalBebanPeriode,
            (float) $laporan['laba_rugi_periode'],
            0.01,
            'Laba rugi periode harus sama dengan pendapatan dikurangi beban.'
        );
        $this->assertEqualsWithDelta(2_000_000, (float) $laporan['laba_rugi_periode'], 0.01);

        $totalPendapatanYtd = array_sum(array_column($laporan['pendapatan']['items'], 'nilai_ytd'));
        $totalBebanYtd = array_sum(array_column($laporan['beban']['items'], 'nilai_ytd'));

        $this->assertEqualsWithDelta(
            $totalPendapatanYtd - $totalBebanYtd,
            (float) $laporan['laba_rugi_ytd'],
            0.01,
            'Laba rugi YTD harus sama dengan pendapatan YTD dikurangi beban YTD.'
        );
        $this->assertEqualsWithDelta(2_000_000, (float) $laporan['laba_rugi_ytd'], 0.01);

        // bulan April: beban tambahan masuk ke YTD, periode April sendiri
        // hanya memuat beban itu.
        $april = app(LaporanKeuanganService::class)
            ->labaRugi(['tahun' => 2026, 'bulan' => 4]);

        $this->assertEqualsWithDelta(-1_000_000, (float) $april['laba_rugi_periode'], 0.01);
        $this->assertEqualsWithDelta(1_000_000, (float) $april['laba_rugi_ytd'], 0.01);
    }

    public function test_tc_acc_088_laba_rugi_ytd_memasukkan_akun_yang_dinonaktifkan(): void
    {
        $this->buatJurnal('2026-03-10', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2026-03-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);

        $pendapatan = $this->coa('4101');
        $pendapatan->forceFill(['is_aktif' => false])->save();

        $laporan = app(LaporanKeuanganService::class)
            ->labaRugi(['tahun' => 2026, 'bulan' => 3]);

        $item = collect($laporan['pendapatan']['items'])->firstWhere('kode', '4101');

        $this->assertNotNull($item, 'Akun nonaktif yang pernah bermutasi harus tetap masuk laporan laba rugi.');
        $this->assertEqualsWithDelta(6_000_000, (float) $item['nilai_ytd'], 0.01);
        $this->assertEqualsWithDelta(2_000_000, (float) $laporan['laba_rugi_ytd'], 0.01);
    }

    public function test_tc_acc_094_laporan_konsisten_dengan_neraca_saldo(): void
    {
        $this->buatJurnal('2026-03-10', [['1101', 10_000_000, 0], ['3101', 0, 10_000_000]]);
        $this->buatJurnal('2026-03-11', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2026-03-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);

        $hasil = $this->rekonsiliasi(['tahun' => 2026, 'bulan' => 3]);

        $this->assertTrue($hasil['lengkap'], 'Selisih antar laporan: '.json_encode($hasil['selisih']));

        foreach ($hasil['cek'] as $cek) {
            $this->assertSame(
                'seimbang',
                $cek['status'],
                $cek['label'].' harus seimbang.'
            );
        }

        // Neraca harus memakai saldo yang sama dengan neraca saldo.
        $neracaSaldo = app(LaporanKeuanganService::class)
            ->neracaSaldo(['tahun' => 2026, 'bulan' => 3]);

        $kasTB = collect($neracaSaldo['akun'])->firstWhere('kode', '1101');

        $this->assertNotNull($kasTB);
        $this->assertEqualsWithDelta(12_000_000, (float) $kasTB['saldo_akhir_debit'], 0.01);
        $this->assertEqualsWithDelta(
            12_000_000,
            (float) $hasil['ringkasan']['total_aset'],
            0.01,
            'Total aset pada neraca harus sama dengan saldo aset pada neraca saldo.'
        );
    }

    public function test_rekonsiliasi_melaporkan_selisih_jika_buku_besar_tidak_seimbang(): void
    {
        // Jurnal dibuat langsung ke tabel supaya bisa dibuat tidak seimbang.
        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/RUSAK/'.Str::upper(Str::random(6)),
            'tanggal' => '2026-03-15',
            'keterangan' => 'Jurnal tidak seimbang',
            'total_debit' => 1_000_000,
            'total_kredit' => 900_000,
            'dibuat_oleh' => self::AKTOR,
            'lembaga_id' => session('lembaga_id'),
        ]);

        $jurnal->details()->create([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnal->id,
            'coa_id' => $this->coa('1101')->id,
            'debit' => 1_000_000,
            'kredit' => 0,
        ]);

        $jurnal->details()->create([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnal->id,
            'coa_id' => $this->coa('4101')->id,
            'debit' => 0,
            'kredit' => 900_000,
        ]);

        $hasil = $this->rekonsiliasi(['tahun' => 2026, 'bulan' => 3]);

        $this->assertFalse($hasil['lengkap'], 'Buku besar tidak seimbang harus membuat rekonsiliasi tidak lengkap.');
        $this->assertNotEqualsWithDelta(
            0,
            (float) $hasil['selisih']['trial_balance'],
            0.01,
            'Selisih neraca saldo harus dilaporkan apa adanya.'
        );
        $this->assertNotEqualsWithDelta(
            0,
            (float) $hasil['selisih']['neraca'],
            0.01,
            'Selisih neraca harus dilaporkan apa adanya, tidak dipaksa menjadi nol.'
        );
    }

    public function test_rekonsiliasi_tetap_konsisten_setelah_penutupan_tahunan(): void
    {
        $this->buatJurnal('2025-11-10', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2025-11-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);

        app(PeriodeTutupService::class)->tutup(2025, 11, self::AKTOR, 'Tutup bulanan.');

        $tutup = app(PenutupanTahunService::class)->tutupTahun([
            'tahun' => 2025,
            'periode_awal' => '2025-11-01',
            'periode_akhir' => '2025-12-31',
            'tanggal' => '2025-12-31',
            'userId' => self::AKTOR,
            'pemetaan_ekuitas' => [$this->coa('3102')->id => 2_000_000],
        ]);

        $this->assertTrue($tutup['success'], (string) ($tutup['error'] ?? ''));

        $hasil = $this->rekonsiliasi(['tahun' => 2025, 'bulan' => 12]);

        $this->assertTrue(
            $hasil['lengkap'],
            'Setelah penutupan tahunan semua laporan harus tetap konsisten: '.json_encode($hasil['selisih'])
        );
        $this->assertEqualsWithDelta(
            -2_000_000,
            (float) $hasil['ringkasan']['transfer_penutup'],
            0.01,
            'Efek jurnal penutup terhadap akun nominal harus tercatat.'
        );
        $this->assertNotEmpty($hasil['peringatan'], 'Penutupan tahun buku harus dijelaskan di peringatan.');
    }
}
