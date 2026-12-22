<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\Lembaga;
use App\Services\Keuangan\NeracaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Laporan neraca (posisi keuangan) — invariant D.1 / ACC-18.
 *
 * Yang diuji di sini:
 *
 *   - Aset = Kewajiban + Ekuitas, dengan selisih yang dilaporkan apa
 *     adanya (tidak ada pembulatan atau akun penyeimbang fiktif).
 *   - Akun tanpa pemetaan `jenis` membuat laporan dinyatakan tidak
 *     lengkap, bukan disembunyikan.
 *   - Saldo di luar sisi normal (kontra aset) mengurangi aset dan tetap
 *     terlihat.
 *   - Tanggal acuan inklusif dan tidak memasukkan mutasi setelahnya.
 *   - Sisa hasil tahun sebelumnya yang belum ditutup tidak diklaim sebagai
 *     laba tahun berjalan.
 *   - Isolasi tenant: mutasi lembaga lain tidak boleh masuk.
 *
 * Rujukan: QA/PROMPT_BATCH_FR.md FR-02, QA/ACCOUNTING_BUGS.md ACC-18.
 */
class LaporanNeracaTest extends TestCase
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

        // Akun ekuitas — fixture COA standar sengaja tidak menyertakan
        // akun modal karena pemetaannya ke laba ditahan belum disetujui.
        $this->makeCoa('3101', 'Modal Saham', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);
        $this->makeCoa('3102', 'Laba Ditahan', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);
    }

    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }

    private function neraca(array $filters = []): array
    {
        return app(NeracaService::class)->neraca($filters);
    }

    /**
     * Satu jurnal seimbang lewat jalur jurnal resmi aplikasi.
     *
     * @param  array<int, array{0: string, 1: float, 2: float}>  $baris
     */
    private function buatJurnal(string $tanggal, array $baris, string $keterangan = 'Uji neraca'): void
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
     * Jurnal milik lembaga lain — ditulis langsung ke tabel supaya tidak
     * melewati numbering dan validasi tenant milik lembaga aktif.
     */
    private function buatJurnalLembagaLain(string $lembagaId, string $tanggal, float $nominal): void
    {
        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/LAB/'.Str::upper(Str::random(6)),
            'tanggal' => $tanggal,
            'keterangan' => 'Jurnal lembaga lain',
            'total_debit' => $nominal,
            'total_kredit' => $nominal,
            'dibuat_oleh' => self::AKTOR,
            'lembaga_id' => $lembagaId,
        ]);

        foreach ([['1101', $nominal, 0], ['4101', 0, $nominal]] as [$kode, $debit, $kredit]) {
            $coa = Coa::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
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
    }

    /**
     * COA milik lembaga tertentu — bypass helper fixture yang selalu
     * memakai lemma aktif.
     */
    private function makeCoaLembaga(string $lembagaId, string $kode, string $nama, string $jenis, string $kelompok): Coa
    {
        return Coa::create([
            'id' => (string) Str::uuid(),
            'kode' => $kode,
            'nama' => $nama,
            'jenis' => $jenis,
            'kelompok' => $kelompok,
            'is_aktif' => true,
            'urutan' => 0,
            'lembaga_id' => $lembagaId,
        ]);
    }

    public function test_neraca_seimbang_dan_lengkap_untuk_buku_besar_yang_seimbang(): void
    {
        // Modal 10.000.000, pendapatan 6.000.000, beban 4.000.000.
        $this->buatJurnal('2026-03-10', [['1101', 10_000_000, 0], ['3101', 0, 10_000_000]]);
        $this->buatJurnal('2026-03-11', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2026-03-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);

        $neraca = $this->neraca(['tanggal' => '2026-03-31']);

        $this->assertEqualsWithDelta(12_000_000, (float) $neraca['total_aset'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $neraca['total_kewajiban'], 0.01);
        $this->assertEqualsWithDelta(12_000_000, (float) $neraca['total_ekuitas'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $neraca['selisih'], 0.01);
        $this->assertTrue($neraca['lengkap'], 'Semua akun punya pemetaan jenis.');
        $this->assertSame([], $neraca['akun_tidak_terpetakan']);

        // Ekuitas = modal + laba tahun berjalan (pendapatan 6.000.000
        // dikurangi beban 4.000.000), tanpa penghitungan ganda.
        $this->assertEqualsWithDelta(10_000_000, (float) $neraca['ekuitas']['modal'], 0.01);
        $this->assertEqualsWithDelta(2_000_000, (float) $neraca['ekuitas']['laba_rugi_berjalan'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $neraca['ekuitas']['hasil_sebelum_tahun_berjalan'], 0.01);
    }

    public function test_neraca_menampilkan_kontra_aset_tanpa_mengubah_tanda_saldo(): void
    {
        // "Piutang Usaha" (1105) dipakai sebagai akun kontra: bersaldo
        // kredit. Saldo aset harus berkurang, bukan dipaksa positif.
        $this->buatJurnal('2026-03-10', [['1101', 5_000_000, 0], ['4101', 0, 5_000_000]]);
        $this->buatJurnal('2026-03-11', [['4101', 1_000_000, 0], ['1105', 0, 1_000_000]]);

        $neraca = $this->neraca(['tanggal' => '2026-03-31']);

        $kontra = collect($neraca['aset']['items'])->firstWhere('kode', '1105');

        $this->assertNotNull($kontra, 'Akun kontra harus tetap muncul di laporan.');
        $this->assertEqualsWithDelta(-1_000_000, (float) $kontra['saldo'], 0.01);
        $this->assertTrue($kontra['di_luar_sisi_normal'], 'Saldo kontra harus ditandai sebagai di luar sisi normal.');
        $this->assertEqualsWithDelta(4_000_000, (float) $neraca['total_aset'], 0.01);
        $this->assertNotEmpty(
            $neraca['peringatan'],
            'Saldo di luar sisi normal harus muncul sebagai peringatan.'
        );
    }

    public function test_neraca_menandai_tidak_lengkap_saat_ada_akun_tanpa_pemetaan_jenis(): void
    {
        $this->makeCoa('1999', 'Akun Tanpa Pemetaan', 'lainnya', Coa::KELOMPOK_DEBIT);

        $this->buatJurnal('2026-03-10', [['1101', 5_000_000, 0], ['4101', 0, 5_000_000]]);
        $this->buatJurnal('2026-03-11', [['1999', 2_000_000, 0], ['1101', 0, 2_000_000]]);

        $neraca = $this->neraca(['tanggal' => '2026-03-31']);

        $this->assertFalse($neraca['lengkap'], 'Akun tanpa pemetaan harus membuat laporan tidak lengkap.');
        $this->assertCount(1, $neraca['akun_tidak_terpetakan']);
        $this->assertSame('1999', $neraca['akun_tidak_terpetakan'][0]['kode']);
        $this->assertNotEmpty($neraca['peringatan']);
        $this->assertEqualsWithDelta(
            -2_000_000,
            (float) $neraca['selisih'],
            0.01,
            'Selisih harus melaporkan selisih nyata, bukan dipaksa menjadi nol.'
        );
    }

    public function test_neraca_beracuan_tanggal_menyertakan_hari_yang_sama_dan_mengecualikan_mutasi_nanti(): void
    {
        $this->buatJurnal('2026-03-10', [['1101', 3_000_000, 0], ['4101', 0, 3_000_000]]);
        $this->buatJurnal('2026-03-31', [['1101', 2_000_000, 0], ['4101', 0, 2_000_000]]);
        $this->buatJurnal('2026-04-01', [['1101', 9_000_000, 0], ['4101', 0, 9_000_000]]);

        $neraca = $this->neraca(['tanggal' => '2026-03-31']);

        $this->assertEqualsWithDelta(5_000_000, (float) $neraca['total_aset'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $neraca['selisih'], 0.01);
    }

    public function test_neraca_memisahkan_sisa_hasil_tahun_sebelum_yang_belum_ditutup(): void
    {
        $this->buatJurnal('2025-12-20', [['1101', 5_000_000, 0], ['4101', 0, 5_000_000]]);
        $this->buatJurnal('2026-03-10', [['1101', 1_000_000, 0], ['4101', 0, 1_000_000]]);

        $neraca = $this->neraca(['tanggal' => '2026-03-31']);

        $this->assertEqualsWithDelta(1_000_000, (float) $neraca['ekuitas']['laba_rugi_berjalan'], 0.01);
        $this->assertEqualsWithDelta(
            5_000_000,
            (float) $neraca['ekuitas']['hasil_sebelum_tahun_berjalan'],
            0.01,
            'Sisa tahun sebelumnya harus ditampilkan terpisah, bukan diklaim sebagai laba berjalan.'
        );
        $this->assertEqualsWithDelta(6_000_000, (float) $neraca['total_ekuitas'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $neraca['selisih'], 0.01);
        $this->assertNotEmpty($neraca['peringatan'], 'Sisa yang belum ditutup harus muncul sebagai peringatan.');
    }

    public function test_neraca_hanya_menampilkan_mutasi_lembaga_aktif(): void
    {
        $this->buatJurnal('2026-03-10', [['1101', 3_000_000, 0], ['4101', 0, 3_000_000]]);

        $lembagaLain = Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => 'Lembaga Lain Uji Neraca',
        ]);

        $this->makeCoaLembaga($lembagaLain->id, '1101', 'Kas Tunai', Coa::JENIS_AKTIVA_LANCAR, Coa::KELOMPOK_DEBIT);
        $this->makeCoaLembaga($lembagaLain->id, '4101', 'Pendapatan', Coa::JENIS_PENDAPATAN, Coa::KELOMPOK_KREDIT);

        $this->buatJurnalLembagaLain($lembagaLain->id, '2026-03-10', 7_000_000);

        $neraca = $this->neraca(['tanggal' => '2026-03-31']);

        $this->assertEqualsWithDelta(3_000_000, (float) $neraca['total_aset'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $neraca['selisih'], 0.01);
    }

    public function test_neraca_memasukkan_akun_nonaktif_yang_pernah_bermutasi(): void
    {
        $this->buatJurnal('2026-03-10', [['1101', 4_000_000, 0], ['4101', 0, 4_000_000]]);

        $kas = $this->coa('1101');
        $kas->forceFill(['is_aktif' => false])->save();

        $neraca = $this->neraca(['tanggal' => '2026-03-31']);

        $baris = collect($neraca['aset']['items'])->firstWhere('kode', '1101');

        $this->assertNotNull($baris, 'Akun nonaktif yang pernah bermutasi harus tetap dilaporkan.');
        $this->assertFalse($baris['is_aktif']);
        $this->assertEqualsWithDelta(4_000_000, (float) $baris['saldo'], 0.01);
    }

    public function test_neraca_gagal_tanpa_konteks_lembaga(): void
    {
        $this->buatJurnal('2026-03-10', [['1101', 1_000_000, 0], ['4101', 0, 1_000_000]]);

        session()->forget('lembaga_id');

        $this->expectException(RuntimeException::class);

        $this->neraca(['tanggal' => '2026-03-31']);
    }

    public function test_neraca_tidak_membulatkan_satu_sen(): void
    {
        $this->buatJurnal('2026-03-10', [['1101', 100.10, 0], ['4101', 0, 100.10]]);
        $this->buatJurnal('2026-03-11', [['1101', 200.20, 0], ['4101', 0, 200.20]]);

        $neraca = $this->neraca(['tanggal' => '2026-03-31']);

        $this->assertSame('300.30', $neraca['total_aset']);
        $this->assertSame('0.00', $neraca['selisih']);
    }
}
