<?php

namespace Tests\Feature;

use App\Exceptions\PeriodeTutupException;
use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Services\Keuangan\AccountingService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tutup buku (closing period) — pembekuan angka per periode.
 *
 * Men asserts: jurnal baru tidak boleh masuk ke periode tertutup, jurnal
 * di periode tertutup tidak boleh dihapus, dan membuka kembali periode
 * menghidupkan kembali pencatatan.
 */
class PeriodeTutupApiTest extends TestCase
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

    private function user(): AkunPengguna
    {
        return AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();
    }

    /**
     * COA di-scope per lembaga — kode yang sama ada di tiap lemma, jadi
     * lookup wajib dibatasi ke lemma user yang login.
     */
    private function coaId(string $kode): string
    {
        return Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->user()->lembaga_id)
            ->where('kode', $kode)
            ->firstOrFail()
            ->id;
    }

    /**
     * User dengan privilege "Lihat" saja pada modul Ledger/Keuangan —
     * dipakai untuk memastikan aksi tutup/buka hanya untuk "Setujui".
     */
    private function actingAsTanpaSetujui(): static
    {
        $roleId = DB::table('roles')->where('nama_role', 'Admin Lembaga')->value('id');

        $aksiIds = DB::table('menu_actions')
            ->where('modul', 'Ledger/Keuangan')
            ->whereIn('action', ['Lihat', 'Setujui'])
            ->pluck('id');

        DB::table('role_privileges')->where('role_id', $roleId)->whereIn('menu_action_id', $aksiIds)->delete();

        DB::table('role_privileges')->insert([
            'id' => (string) Str::uuid(),
            'role_id' => $roleId,
            'menu_action_id' => DB::table('menu_actions')
                ->where('modul', 'Ledger/Keuangan')
                ->where('action', 'Lihat')
                ->value('id'),
            'diizinkan' => true,
        ]);

        return $this->actingAs(AkunPengguna::where('email', 'operator@lembaga.local')->firstOrFail(), 'sanctum');
    }

    /**
     * Buat jurnal berpasangan pada tanggal tertentu.
     */
    private function makeJurnal(Carbon $tanggal, float $nominal = 1_000_000): JurnalUmum
    {
        $user = $this->user();

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/TUTUP/'.Str::upper(Str::random(6)),
            'tanggal' => $tanggal->toDateString(),
            'keterangan' => 'Jurnal uji tutup buku',
            'total_debit' => $nominal,
            'total_kredit' => $nominal,
            'dibuat_oleh' => $user->id,
            'lembaga_id' => $user->lembaga_id,
        ]);

        foreach ([['1102', $nominal, 0], ['4101', 0, $nominal]] as [$kode, $debit, $kredit]) {
            JurnalUmumDetail::withoutGlobalScope('lembaga')->create([
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnal->id,
                'coa_id' => $this->coaId($kode),
                'debit' => $debit,
                'kredit' => $kredit,
            ]);
        }

        return $jurnal;
    }

    /**
     * Buat jurnal yang tidak balanced — menyimulasikan data rusak.
     */
    private function makeJurnalTidakSeimbang(Carbon $tanggal): JurnalUmum
    {
        $user = $this->user();

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/TUTUP/RUSAK/'.Str::upper(Str::random(6)),
            'tanggal' => $tanggal->toDateString(),
            'keterangan' => 'Jurnal tidak seimbang',
            'total_debit' => 1_000_000,
            'total_kredit' => 500_000,
            'dibuat_oleh' => $user->id,
            'lembaga_id' => $user->lembaga_id,
        ]);

        foreach ([['1102', 1_000_000, 0], ['4101', 0, 500_000]] as [$kode, $debit, $kredit]) {
            JurnalUmumDetail::withoutGlobalScope('lembaga')->create([
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnal->id,
                'coa_id' => $this->coaId($kode),
                'debit' => $debit,
                'kredit' => $kredit,
            ]);
        }

        return $jurnal;
    }

    /**
     * Buat jurnal lewat service — jalur yang dipakai form jurnal umum.
     */
    private function createJurnalViaService(Carbon $tanggal): array
    {
        return app(AccountingService::class)->createJurnal([
            'tanggal' => $tanggal->toDateString(),
            'keterangan' => 'Jurnal uji tutup buku',
            'details' => [
                ['coa_id' => $this->coaId('1102'), 'debit' => 1_000_000, 'kredit' => 0],
                ['coa_id' => $this->coaId('4101'), 'debit' => 0, 'kredit' => 1_000_000],
            ],
            'userId' => $this->user()->id,
        ]);
    }

    public function test_daftar_periode_menampilkan_status_bulan(): void
    {
        $tahun = now()->year;

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/tutup-buku?tahun='.$tahun)
            ->assertOk();

        $data = $res->json('data');
        $this->assertCount(12, $data['bulan']);
        $this->assertSame($tahun, $data['tahun']);

        $bulanBerjalan = collect($data['bulan'])->firstWhere('bulan', now()->month);
        $this->assertTrue($bulanBerjalan['berjalan']);
        $this->assertFalse($bulanBerjalan['tertutup']);
    }

    public function test_periode_berjalan_tidak_bisa_ditutup(): void
    {
        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', [
                'tahun' => now()->year,
                'bulan' => now()->month,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Periode belum bisa ditutup.');

        $cek = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/tutup-buku/cek?tahun='.now()->year.'&bulan='.now()->month)
            ->assertOk();

        $this->assertFalse($cek->json('data.siap_ditutup'));
        $this->assertNotEmpty($cek->json('data.blocker'));
    }

    public function test_menutup_periode_lama_berhasil(): void
    {
        $periode = now()->subMonth()->startOfMonth();

        $res = $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', [
                'tahun' => $periode->year,
                'bulan' => $periode->month,
                'catatan' => 'Closing bulanan',
            ])
            ->assertOk();

        $this->assertStringContainsString('berhasil ditutup', $res->json('message'));

        $daftar = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/tutup-buku?tahun='.$periode->year)
            ->assertOk();

        $row = collect($daftar->json('data.bulan'))->firstWhere('bulan', $periode->month);
        $this->assertTrue($row['tertutup']);
        $this->assertSame('Closing bulanan', $row['catatan']);
    }

    public function test_jurnal_baru_ditolak_pada_periode_yang_sudah_ditutup(): void
    {
        $periode = now()->subMonth()->startOfMonth();

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();

        $hasil = $this->createJurnalViaService($periode->addDay());

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString('sudah ditutup', $hasil['error']);
    }

    public function test_jurnal_di_periode_terbuka_tetap_boleh_dicatat(): void
    {
        $periode = now()->subMonth()->startOfMonth();

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();

        $hasil = $this->createJurnalViaService(now()->startOfMonth()->addDay());

        $this->assertTrue($hasil['success'], $hasil['error'] ?? '');
    }

    public function test_hapus_jurnal_di_periode_tertutup_ditolak(): void
    {
        $periode = now()->subMonth()->startOfMonth();
        $jurnal = $this->makeJurnal($periode->addDay());

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/sudah ditutup/');

        app(AccountingService::class)->deleteJurnal($jurnal->id, $this->user()->id);
    }

    public function test_buka_kembali_periode_mengizinkan_jurnal_lagi(): void
    {
        $periode = now()->subMonth()->startOfMonth();

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku/buka', [
                'tahun' => $periode->year,
                'bulan' => $periode->month,
                'alasan' => 'Koreksi setelah audit internal',
            ])
            ->assertOk();

        $hasil = $this->createJurnalViaService($periode->addDay());

        $this->assertTrue($hasil['success'], $hasil['error'] ?? '');
    }

    public function test_periode_dengan_neraca_tidak_seimbang_tidak_bisa_ditutup(): void
    {
        $periode = now()->subMonth()->startOfMonth();
        $this->makeJurnalTidakSeimbang($periode->addDay());

        $cek = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/tutup-buku/cek?tahun='.$periode->year.'&bulan='.$periode->month)
            ->assertOk();

        $this->assertFalse($cek->json('data.siap_ditutup'));
        $this->assertFalse($cek->json('data.seimbang'));

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertStatus(422);
    }

    public function test_periode_kosong_tanpa_jurnal_tetap_bisa_ditutup(): void
    {
        $periode = now()->subMonths(2)->startOfMonth();

        $cek = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/tutup-buku/cek?tahun='.$periode->year.'&bulan='.$periode->month)
            ->assertOk();

        $this->assertTrue($cek->json('data.siap_ditutup'));
        $this->assertSame(0, $cek->json('data.jumlah_jurnal'));

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();
    }

    public function test_laporan_menandai_periode_yang_sudah_ditutup(): void
    {
        $periode = now()->subMonth()->startOfMonth();

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/neraca-saldo?tahun='.$periode->year.'&bulan='.$periode->month)
            ->assertOk();

        $this->assertTrue($res->json('data.periode.tertutup'));
    }

    public function test_status_endpoint_menandai_tanggal_yang_sudah_ditutup(): void
    {
        $periode = now()->subMonth()->startOfMonth();

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/tutup-buku/status?tanggal='.$periode->addDay()->toDateString())
            ->assertOk();

        $this->assertTrue($res->json('data.tertutup'));
        $this->assertSame($periode->year, $res->json('data.tahun'));
        $this->assertSame($periode->month, $res->json('data.bulan'));
        $this->assertStringContainsString((string) $periode->year, $res->json('data.label'));
    }

    public function test_status_endpoint_menandai_tanggal_yang_masih_terbuka(): void
    {
        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/tutup-buku/status?tanggal='.now()->toDateString())
            ->assertOk();

        $this->assertFalse($res->json('data.tertutup'));
    }

    public function test_status_endpoint_menolak_tanggal_tidak_valid(): void
    {
        $this->actingAsKeuangan()
            ->getJson('/api/keuangan/tutup-buku/status?tanggal=bukan-tanggal')
            ->assertStatus(422);
    }

    public function test_entri_jurnal_ke_periode_tertutup_dibalas_422(): void
    {
        $periode = now()->subMonth()->startOfMonth();

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/accounting/jurnal', [
                'tanggal' => $periode->addDay()->toDateString(),
                'keterangan' => 'Jurnal pada periode tertutup',
                'details' => [
                    ['coa_id' => $this->coaId('1102'), 'debit' => 1_000_000, 'kredit' => 0],
                    ['coa_id' => $this->coaId('4101'), 'debit' => 0, 'kredit' => 1_000_000],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'sudah ditutup'));
    }

    public function test_penolakan_periode_tertutup_dirender_sebagai_422(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        $response = $handler->render(
            Request::create('/api/keuangan/accounting/jurnal', 'POST'),
            new PeriodeTutupException('Periode Agustus 2026 sudah ditutup.', 2026, 8)
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Periode Agustus 2026 sudah ditutup.', $response->getData(true)['message']);
    }

    public function test_daftar_jurnal_menandai_jurnal_di_periode_tertutup(): void
    {
        $periode = now()->subMonth()->startOfMonth();
        $jurnal = $this->makeJurnal($periode->addDay());

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/accounting/jurnal?tahun='.$periode->year.'&bulan='.$periode->month)
            ->assertOk();

        $row = collect($res->json('data'))->firstWhere('id', $jurnal->id);

        $this->assertNotNull($row);
        $this->assertTrue($row['periode_tertutup']);
        $this->assertFalse($row['can_delete']);
    }

    public function test_daftar_jurnal_di_periode_terbuka_bisa_dihapus(): void
    {
        $periode = now()->startOfMonth();
        $jurnal = $this->makeJurnal($periode->copy()->addDay());

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/accounting/jurnal?tahun='.$periode->year.'&bulan='.$periode->month)
            ->assertOk();

        $row = collect($res->json('data'))->firstWhere('id', $jurnal->id);

        $this->assertNotNull($row);
        $this->assertFalse($row['periode_tertutup']);
        $this->assertTrue($row['can_delete']);
    }

    public function test_buku_besar_menandai_periode_yang_sudah_ditutup(): void
    {
        $periode = now()->subMonth()->startOfMonth();

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/accounting/buku-besar?tahun='.$periode->year.'&bulan='.$periode->month)
            ->assertOk();

        $this->assertTrue($res->json('periode.tertutup'));
        $this->assertSame(1, $res->json('periode.jumlah_bulan_tertutup'));
    }

    public function test_dasbor_akuntansi_menandai_periode_yang_sudah_ditutup(): void
    {
        $periode = now()->subMonth()->startOfMonth();

        $this->actingAsKeuangan()
            ->postJson('/api/keuangan/tutup-buku', ['tahun' => $periode->year, 'bulan' => $periode->month])
            ->assertOk();

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/accounting/dashboard?tahun='.$periode->year.'&bulan='.$periode->month)
            ->assertOk();

        $this->assertTrue($res->json('data.periode.tertutup'));
    }

    public function test_tutup_periode_menolak_user_tanpa_privilege_setujui(): void
    {
        $this->actingAsTanpaSetujui()
            ->postJson('/api/keuangan/tutup-buku', [
                'tahun' => now()->subMonth()->year,
                'bulan' => now()->subMonth()->month,
            ])
            ->assertStatus(403);
    }

    public function test_buka_kembali_menolak_user_tanpa_privilege_setujui(): void
    {
        $this->actingAsTanpaSetujui()
            ->postJson('/api/keuangan/tutup-buku/buka', [
                'tahun' => now()->subMonth()->year,
                'bulan' => now()->subMonth()->month,
                'alasan' => 'Koreksi setelah audit internal',
            ])
            ->assertStatus(403);
    }
}
