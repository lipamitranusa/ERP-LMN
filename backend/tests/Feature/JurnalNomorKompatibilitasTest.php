<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Services\Keuangan\AccountingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Batch B — kompatibilitas penomoran jurnal dengan konsumen yang sudah ada.
 *
 * Jurnal lama (format legacy, 3 pemisah) dan jurnal baru (format
 * disetujui, 4 pemisah) harus sama-sama:
 *   - tampil utuh di API (tanpa pemotongan),
 *   - dapat dicari lewat filter `q`,
 *   - dapat dibaca lewat endpoint detail.
 */
class JurnalNomorKompatibilitasTest extends TestCase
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

    private function coaId(string $kode): string
    {
        return Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $this->user()->lembaga_id)
            ->where('kode', $kode)
            ->firstOrFail()
            ->id;
    }

    /**
     * Jurnal berformat legacy (3 pemisah) — dibuat langsung ke tabel,
     * meniru data historis yang tidak boleh diubah bentuknya.
     */
    private function buatJurnalLegacy(string $nomor): JurnalUmum
    {
        $lembagaId = $this->user()->lembaga_id;

        $jurnal = JurnalUmum::create([
            'id' => (string) Str::uuid(),
            'nomor' => $nomor,
            'tanggal' => '2026-03-10',
            'keterangan' => 'Jurnal legacy',
            'total_debit' => 100_000,
            'total_kredit' => 100_000,
            'dibuat_oleh' => (string) $this->user()->id,
            'lembaga_id' => $lembagaId,
        ]);

        foreach ([[$this->coaId('1101'), 100_000, 0], [$this->coaId('4101'), 0, 100_000]] as [$coaId, $debit, $kredit]) {
            JurnalUmumDetail::create([
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnal->id,
                'coa_id' => $coaId,
                'debit' => $debit,
                'kredit' => $kredit,
                'keterangan' => 'Jurnal legacy',
            ]);
        }

        return $jurnal;
    }

    private function buatJurnalBaru(): JurnalUmum
    {
        session(['lembaga_id' => $this->user()->lembaga_id]);

        $hasil = app(AccountingService::class)->createJurnal([
            'details' => [
                ['coa_id' => $this->coaId('1101'), 'debit' => 100_000, 'kredit' => 0, 'keterangan' => 'Uji'],
                ['coa_id' => $this->coaId('4101'), 'debit' => 0, 'kredit' => 100_000, 'keterangan' => 'Uji'],
            ],
            'tanggal' => '2026-03-10',
            'keterangan' => 'Jurnal format baru',
            'userId' => (string) $this->user()->id,
        ]);

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        return $hasil['jurnal'];
    }

    public function test_daftar_jurnal_menampilkan_nomor_legacy_dan_baru_utuh(): void
    {
        $legacy = $this->buatJurnalLegacy('JU/2026/03/0007');
        $baru = $this->buatJurnalBaru();

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/accounting/jurnal?tahun=2026&bulan=3')
            ->assertOk();

        $baris = collect($res->json('data'));

        $this->assertSame('JU/2026/03/0007', $baris->firstWhere('id', $legacy->id)['nomor'] ?? null);
        $this->assertSame($baru->nomor, $baris->firstWhere('id', $baru->id)['nomor'] ?? null);
        $this->assertSame(4, substr_count($baru->nomor, '/'));
        $this->assertSame(3, substr_count($legacy->nomor, '/'));
    }

    public function test_pencarian_mencakup_kedua_format_nomor(): void
    {
        $legacy = $this->buatJurnalLegacy('JU/2026/03/0007');
        $baru = $this->buatJurnalBaru();
        $kode = DB::table('lembaga')->where('id', $this->user()->lembaga_id)->value('kode_penomoran_jurnal');

        $cari = fn (string $q) => collect(
            $this->actingAsKeuangan()
                ->getJson('/api/keuangan/accounting/jurnal?q='.urlencode($q))
                ->assertOk()
                ->json('data')
        )->pluck('id');

        $this->assertTrue($cari('JU/2026/03/0007')->contains($legacy->id), 'Nomor legacy harus bisa dicari.');
        $this->assertTrue($cari($baru->nomor)->contains($baru->id), 'Nomor baru harus bisa dicari utuh.');
        $this->assertTrue($cari($kode)->contains($baru->id), 'Kode tenant harus bisa dicari.');
        $this->assertFalse($cari($kode)->contains($legacy->id), 'Kode tenant tidak boleh cocokkan jurnal legacy.');
    }

    public function test_nomor_urut_lima_digit_tidak_dipotong(): void
    {
        $baru = $this->buatJurnalBaru();

        DB::table('jurnal_nomor_urut')
            ->where('lembaga_id', $this->user()->lembaga_id)
            ->where('prefix', 'JU')
            ->where('tahun', 2026)
            ->where('bulan', 3)
            ->update(['nomor_urut' => 9999]);

        session(['lembaga_id' => $this->user()->lembaga_id]);

        $hasil = app(AccountingService::class)->createJurnal([
            'details' => [
                ['coa_id' => $this->coaId('1101'), 'debit' => 100_000, 'kredit' => 0, 'keterangan' => 'Uji'],
                ['coa_id' => $this->coaId('4101'), 'debit' => 0, 'kredit' => 100_000, 'keterangan' => 'Uji'],
            ],
            'tanggal' => '2026-03-10',
            'keterangan' => 'Jurnal nomor lima digit',
            'userId' => (string) $this->user()->id,
        ]);

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $nomor = $hasil['jurnal']->nomor;
        $kode = DB::table('lembaga')->where('id', $this->user()->lembaga_id)->value('kode_penomoran_jurnal');

        $this->assertSame("JU/{$kode}/2026/03/10000", $nomor);
        $this->assertLessThanOrEqual(50, strlen($nomor));

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/accounting/jurnal?q='.urlencode($nomor))
            ->assertOk();

        $row = collect($res->json('data'))->firstWhere('id', $hasil['jurnal']->id);

        $this->assertNotNull($row);
        $this->assertSame($nomor, $row['nomor']);
    }

    public function test_endpoint_detail_jurnal_menampilkan_nomor_utuh(): void
    {
        $legacy = $this->buatJurnalLegacy('JU/2026/03/0007');
        $baru = $this->buatJurnalBaru();

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/accounting/jurnal/'.$baru->id)
            ->assertOk();

        $this->assertSame($baru->nomor, $res->json('data.nomor'));

        $resLegacy = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/accounting/jurnal/'.$legacy->id)
            ->assertOk();

        $this->assertSame('JU/2026/03/0007', $resLegacy->json('data.nomor'));
    }
}
