<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Endpoint laporan keuangan — Neraca Saldo, Laba Rugi, Arus Kas.
 *
 * Men asserts reconcile: neraca saldo harus seimbang dan arus kas harus
 * cocok dengan saldo kas di buku besar.
 */
class LaporanKeuanganApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function actingAsKeuangan(): static
    {
        return $this->actingAs(AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail(), 'sanctum');
    }

    /**
     * COA di-scope per lembaga — kode yang sama ada di tiap lemma, jadi
     * lookup wajib dibatasi ke lemma user yang login.
     */
    private function coaId(string $kode): string
    {
        $user = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();

        return Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $user->lembaga_id)
            ->where('kode', $kode)
            ->firstOrFail()
            ->id;
    }

    /**
     * Buat jurnal berpasangan: akun `$debitKode` didebet, `$kreditKode` dikredit.
     */
    private function makeJurnal(string $tanggal, string $debitKode, string $kreditKode, float $nominal): void
    {
        $user = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/LAP/'.Str::upper(Str::random(6)),
            'tanggal' => $tanggal,
            'keterangan' => 'Jurnal uji laporan',
            'total_debit' => $nominal,
            'total_kredit' => $nominal,
            'dibuat_oleh' => $user->id,
            'lembaga_id' => $user->lembaga_id,
        ]);

        foreach ([[$debitKode, $nominal, 0], [$kreditKode, 0, $nominal]] as [$kode, $debit, $kredit]) {
            JurnalUmumDetail::withoutGlobalScope('lembaga')->create([
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnal->id,
                'coa_id' => $this->coaId($kode),
                'debit' => $debit,
                'kredit' => $kredit,
            ]);
        }
    }

    public function test_neraca_saldo_seimbang_dan_mencerminkan_mutasi_periode(): void
    {
        $this->makeJurnal(now()->startOfMonth()->addDay()->toDateString(), '1102', '4101', 5_000_000);

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/neraca-saldo?tahun='.now()->year.'&bulan='.now()->month)
            ->assertOk();

        $data = $res->json('data');
        $this->assertTrue($data['seimbang']);
        $this->assertEqualsWithDelta(0, $data['selisih'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $data['total']['mutasi_debit'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $data['total']['mutasi_kredit'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $data['total']['saldo_akhir_debit'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $data['total']['saldo_akhir_kredit'], 0.01);
    }

    public function test_neraca_saldo_periode_lain_kosong(): void
    {
        $this->makeJurnal(now()->startOfMonth()->addDay()->toDateString(), '1102', '4101', 5_000_000);

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/neraca-saldo?tahun='.now()->subYear()->year.'&bulan='.now()->month)
            ->assertOk();

        $data = $res->json('data');
        $this->assertEqualsWithDelta(0, $data['total']['mutasi_debit'], 0.01);
        $this->assertTrue($data['seimbang']);
    }

    public function test_laba_rugi_menghitung_pendapatan_kurang_beban(): void
    {
        $tanggal = now()->startOfMonth()->addDay()->toDateString();
        $this->makeJurnal($tanggal, '1102', '4101', 9_000_000);
        $this->makeJurnal($tanggal, '5303', '1102', 4_000_000);

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/laba-rugi?tahun='.now()->year.'&bulan='.now()->month)
            ->assertOk();

        $data = $res->json('data');
        $this->assertEqualsWithDelta(9_000_000, $data['pendapatan']['total_periode'], 0.01);
        $this->assertEqualsWithDelta(4_000_000, $data['beban']['total_periode'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $data['laba_rugi_periode'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $data['laba_rugi_ytd'], 0.01);
        $this->assertEquals('laba', $data['status']);
    }

    public function test_laba_rugi_rugi_bila_beban_melebihi_pendapatan(): void
    {
        $tanggal = now()->startOfMonth()->addDay()->toDateString();
        $this->makeJurnal($tanggal, '1102', '4101', 1_000_000);
        $this->makeJurnal($tanggal, '5303', '1102', 3_000_000);

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/laba-rugi?tahun='.now()->year.'&bulan='.now()->month)
            ->assertOk();

        $data = $res->json('data');
        $this->assertEqualsWithDelta(-2_000_000, $data['laba_rugi_periode'], 0.01);
        $this->assertEquals('rugi', $data['status']);
    }

    public function test_arus_kas_mencerminkan_masuk_keluar_dan_cocok_dengan_buku_besar(): void
    {
        $tanggal = now()->startOfMonth()->addDay()->toDateString();
        $this->makeJurnal($tanggal, '1102', '4101', 7_000_000);
        $this->makeJurnal($tanggal, '5303', '1102', 2_000_000);

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/arus-kas?tahun='.now()->year.'&bulan='.now()->month)
            ->assertOk();

        $data = $res->json('data');
        $this->assertEqualsWithDelta(7_000_000, $data['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(2_000_000, $data['total_keluar'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $data['kenaikan_kas'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $data['kas_akhir'], 0.01);
        $this->assertEqualsWithDelta($data['kas_akhir_buku'], $data['kas_akhir'], 0.01);
        $this->assertEqualsWithDelta(0, $data['selisih'], 0.01);

        // Kas masuk dari piutang (1105) dihitung sebagai aktivitas operasi.
        $this->assertEqualsWithDelta(7_000_000, $data['aktivitas']['operasi']['total_masuk'], 0.01);
        $this->assertEqualsWithDelta(2_000_000, $data['aktivitas']['operasi']['total_keluar'], 0.01);
    }

    public function test_arus_kas_menampilkan_kas_awal_periode_berikutnya(): void
    {
        $this->makeJurnal(now()->startOfMonth()->addDay()->toDateString(), '1102', '4101', 7_000_000);

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/arus-kas?tahun='.now()->addMonth()->year.'&bulan='.now()->addMonth()->month)
            ->assertOk();

        $data = $res->json('data');
        $this->assertEqualsWithDelta(7_000_000, $data['kas_awal'], 0.01);
        $this->assertEqualsWithDelta(0, $data['kenaikan_kas'], 0.01);
        $this->assertEqualsWithDelta(7_000_000, $data['kas_akhir'], 0.01);
    }

    public function test_endpoint_neraca_mengembalikan_aset_kewajiban_ekuitas_dan_selisih(): void
    {
        $tanggal = now()->startOfMonth()->addDay()->toDateString();
        $this->makeJurnal($tanggal, '1102', '4101', 7_000_000);
        $this->makeJurnal($tanggal, '5303', '1102', 2_000_000);

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/neraca?tanggal='.now()->toDateString())
            ->assertOk();

        $data = $res->json('data');

        $this->assertSame(now()->toDateString(), $data['as_of']);
        $this->assertEqualsWithDelta(5_000_000, (float) $data['total_aset'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $data['total_kewajiban'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, (float) $data['total_ekuitas'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $data['selisih'], 0.01);
        $this->assertTrue($data['lengkap']);
    }

    public function test_endpoint_rekonsiliasi_melaporkan_konsistensi_antar_laporan(): void
    {
        $tanggal = now()->startOfMonth()->addDay()->toDateString();
        $this->makeJurnal($tanggal, '1102', '4101', 7_000_000);
        $this->makeJurnal($tanggal, '5303', '1102', 2_000_000);

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/rekonsiliasi?tahun='.now()->year.'&bulan='.now()->month)
            ->assertOk();

        $data = $res->json('data');

        $this->assertTrue($data['lengkap'], 'Selisih: '.json_encode($data['selisih']));

        foreach ($data['cek'] as $cek) {
            $this->assertSame('seimbang', $cek['status'], $cek['label'].' harus seimbang.');
        }
    }

    public function test_endpoint_neraca_tidak_mencampur_lembaga_lain(): void
    {
        $user = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();
        $lembagaLain = '00000000-0000-0000-0000-000000000001';

        $sebelum = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/neraca?tanggal='.now()->toDateString())
            ->assertOk()
            ->json('data');

        $this->assertNotSame($lembagaLain, $user->lembaga_id, 'User uji harus beda dari lemma lain.');

        // COA + jurnal milik lembaga lain — harus tidak masuk ke laporan.
        $coaLain = Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaLain)
            ->where('kode', '1102')
            ->firstOrFail();

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/LAP2/'.Str::upper(Str::random(6)),
            'tanggal' => now()->startOfMonth()->addDay()->toDateString(),
            'keterangan' => 'Jurnal lemma lain',
            'total_debit' => 9_000_000,
            'total_kredit' => 9_000_000,
            'dibuat_oleh' => $user->id,
            'lembaga_id' => $lembagaLain,
        ]);

        JurnalUmumDetail::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnal->id,
            'coa_id' => $coaLain->id,
            'debit' => 9_000_000,
            'kredit' => 0,
        ]);

        $sesudah = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/neraca?tanggal='.now()->toDateString())
            ->assertOk()
            ->json('data');

        $this->assertEqualsWithDelta(
            (float) $sebelum['total_aset'],
            (float) $sesudah['total_aset'],
            0.01,
            'Jurnal lembaga lain tidak boleh masuk ke neraca lemma aktif.',
        );
        $this->assertEqualsWithDelta((float) $sebelum['total_ekuitas'], (float) $sesudah['total_ekuitas'], 0.01);
    }

    public function test_endpoint_pratinjau_penutupan_tahun_hanya_membaca(): void
    {
        $tanggal = now()->startOfMonth()->addDay()->toDateString();
        $this->makeJurnal($tanggal, '1102', '4101', 7_000_000);

        $tahun = now()->year - 1;

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/tutup-buku/tahun/pratinjau?'.http_build_query([
                'tahun' => $tahun,
                'periode_awal' => $tahun.'-01-01',
                'periode_akhir' => $tahun.'-12-31',
                'tanggal' => $tahun.'-12-31',
            ]))
            ->assertOk();

        $data = $res->json('data');

        $this->assertArrayHasKey('blocker', $data);
        $this->assertArrayHasKey('hasil_tahun', $data);

        // Pratinjau tidak boleh menulis jurnal penutup.
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', 'jurnal_penutup_tahun')
            ->count());
    }
}
