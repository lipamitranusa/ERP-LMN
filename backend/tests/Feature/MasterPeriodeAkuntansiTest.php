<?php

namespace Tests\Feature;

use App\Exceptions\PeriodeNonaktifException;
use App\Models\AkunPengguna;
use App\Models\PeriodeAkuntansi;
use App\Models\PeriodeTutup;
use App\Services\Keuangan\PeriodeAkuntansiService;
use App\Services\Keuangan\PeriodeTutupService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Master periode akuntansi — registri periode per lemma.
 *
 * Cakupan:
 *   - daftar 12 bulan satu tahun untuk satu lemma, dengan status master
 *     dan status penutupan (dari `periode_tutup`);
 *   - pendaftaran periode idempoten (satu bulan = satu baris);
 *   - generate satu tahun penuh;
 *   - proteksi: periode nonaktif menolak pencatatan, periode tertutup
 *     tidak bisa dihapus dari master;
 *   - fail-open: periode yang belum terdaftar di master tetap boleh dipakai.
 */
class MasterPeriodeAkuntansiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function actingAsMaster(): static
    {
        $user = AkunPengguna::where('email', 'admin@lembaga.local')->firstOrFail();

        return $this->actingAs($user, 'sanctum');
    }

    /**
     * Lemma milik user yang dipakai request — sama dengan yang di-resolve
     * middleware `lembaga`.
     */
    private function lemmaId(): string
    {
        return (string) AkunPengguna::where('email', 'admin@lembaga.local')->firstOrFail()->lembaga_id;
    }

    public function test_daftar_menampilkan_12_bulan_dengan_status_master_dan_tutup(): void
    {
        $response = $this->actingAsMaster()
            ->getJson('/api/master/periode-akuntansi?tahun=2026');

        $response->assertOk();

        $bulan = $response->json('data.bulan');
        $this->assertCount(12, $bulan);
        $this->assertSame('Januari', $bulan[0]['nama_bulan']);
        $this->assertSame(1, $bulan[0]['bulan']);
        $this->assertSame('Desember', $bulan[11]['nama_bulan']);
        $this->assertFalse($bulan[0]['terdaftar']);
        $this->assertFalse($bulan[0]['tertutup']);
        $this->assertSame(0, $response->json('data.ringkasan.terdaftar'));
    }

    public function test_mendaftarkan_periode_kemudian_terlihat_di_daftar(): void
    {
        $response = $this->actingAsMaster()->postJson('/api/master/periode-akuntansi', [
            'tahun' => 2026,
            'bulan' => 3,
            'catatan' => 'Buku bulan Maret 2026',
        ]);

        $response->assertCreated();

        $daftar = $this->actingAsMaster()
            ->getJson('/api/master/periode-akuntansi?tahun=2026')
            ->json('data.bulan');

        $maret = $daftar[2];
        $this->assertTrue($maret['terdaftar']);
        $this->assertSame(PeriodeAkuntansi::STATUS_TERDAFTAR, $maret['status']);
        $this->assertSame('Buku bulan Maret 2026', $maret['catatan']);
        $this->assertSame('2026-03-01', $maret['tanggal_mulai']);
        $this->assertSame('2026-03-31', $maret['tanggal_selesai']);
    }

    public function test_pendaftaran_bulan_yang_sama_tidak_menggandakan_baris(): void
    {
        $payload = ['tahun' => 2026, 'bulan' => 3];

        $this->actingAsMaster()->postJson('/api/master/periode-akuntansi', $payload)->assertCreated();
        $this->actingAsMaster()->postJson('/api/master/periode-akuntansi', $payload)->assertCreated();

        $jumlah = PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->lemmaId())
            ->where('tahun', 2026)
            ->where('bulan', 3)
            ->count();

        $this->assertSame(1, $jumlah);
    }

    public function test_generate_mendaftarkan_satu_tahun_penuh(): void
    {
        $response = $this->actingAsMaster()->postJson('/api/master/periode-akuntansi/generate', [
            'tahun' => 2026,
        ]);

        $response->assertOk();

        $jumlah = PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->lemmaId())
            ->where('tahun', 2026)
            ->count();

        $this->assertSame(12, $jumlah);
    }

    public function test_daftar_menampilkan_tahun_yang_sudah_terdaftar(): void
    {
        $this->actingAsMaster()->postJson('/api/master/periode-akuntansi', [
            'tahun' => 2028,
            'bulan' => 1,
        ])->assertCreated();

        $response = $this->actingAsMaster()
            ->getJson('/api/master/periode-akuntansi?tahun=2027');

        $response->assertOk();

        // Tahun terdaftar harus tetap dilaporkan walau yang diminta tahun lain,
        // supaya frontend tidak pernah menghilangkan tahun yang sudah ada di master.
        $this->assertSame([2028], $response->json('data.tahun_terdaftar'));
    }

    public function test_daftar_tahun_terdaftar_kosong_belum_ada_master(): void
    {
        $response = $this->actingAsMaster()
            ->getJson('/api/master/periode-akuntansi?tahun=2026');

        $response->assertOk();
        $this->assertSame([], $response->json('data.tahun_terdaftar'));
    }

    public function test_periode_nonaktif_menolak_pencatatan_jurnal(): void
    {
        $lembagaId = $this->lemmaId();

        PeriodeAkuntansi::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $lembagaId,
            'tahun' => 2026,
            'bulan' => 5,
            'tanggal_mulai' => '2026-05-01',
            'tanggal_selesai' => '2026-05-31',
            'status' => PeriodeAkuntansi::STATUS_NONAKTIF,
        ]);

        $svc = app(PeriodeTutupService::class);

        $this->expectException(PeriodeNonaktifException::class);

        $svc->assertTerbuka(now()->setYear(2026)->setMonth(5)->setDay(10), $lembagaId);
    }

    public function test_periode_yang_belum_terdaftar_tetap_boleh_dipakai(): void
    {
        $lembagaId = $this->lemmaId();

        app(PeriodeTutupService::class)
            ->assertTerbuka(now()->setYear(2026)->setMonth(5)->setDay(10), $lembagaId);

        $this->assertTrue(true);
    }

    public function test_periode_terdaftar_tetap_boleh_dipakai(): void
    {
        $lembagaId = $this->lemmaId();

        app(PeriodeAkuntansiService::class)->simpan($lembagaId, [
            'tahun' => 2026,
            'bulan' => 5,
        ]);

        app(PeriodeTutupService::class)
            ->assertTerbuka(now()->setYear(2026)->setMonth(5)->setDay(10), $lembagaId);

        $this->assertTrue(true);
    }

    public function test_periode_yang_sudah_tertutup_tidak_bisa_dihapus_dari_master(): void
    {
        $lembagaId = $this->lemmaId();

        $rec = PeriodeAkuntansi::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $lembagaId,
            'tahun' => 2026,
            'bulan' => 4,
            'tanggal_mulai' => '2026-04-01',
            'tanggal_selesai' => '2026-04-30',
            'status' => PeriodeAkuntansi::STATUS_TERDAFTAR,
        ]);

        PeriodeTutup::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $lembagaId,
            'tahun' => 2026,
            'bulan' => 4,
            'status' => PeriodeTutup::STATUS_TERTUTUP,
        ]);

        $this->actingAsMaster()
            ->deleteJson('/api/master/periode-akuntansi/'.$rec->id)
            ->assertStatus(422);

        $this->assertSame(1, PeriodeAkuntansi::withoutGlobalScope('lembaga')->count());
    }

    public function test_periode_biasa_bisa_dihapus_dari_master(): void
    {
        $lembagaId = $this->lemmaId();

        $rec = PeriodeAkuntansi::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $lembagaId,
            'tahun' => 2026,
            'bulan' => 4,
            'tanggal_mulai' => '2026-04-01',
            'tanggal_selesai' => '2026-04-30',
            'status' => PeriodeAkuntansi::STATUS_TERDAFTAR,
        ]);

        $this->actingAsMaster()
            ->deleteJson('/api/master/periode-akuntansi/'.$rec->id)
            ->assertOk();

        $this->assertSame(0, PeriodeAkuntansi::withoutGlobalScope('lembaga')->count());
    }
}
