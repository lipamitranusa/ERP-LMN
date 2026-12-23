<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

/**
 * Ekspor laporan keuangan (PDF & Excel).
 *
 * Endpoint ini read-only: tidak menulis jurnal, hanya membaca data
 * yang sama dengan layar. Yang diperiksa di sini: gate autentikasi &
 * privilege, penolakan jenis/format tak dikenal, dan isi berkas yang
 * benar-benar bisa dibuka (PDF header %PDF, XLSX berupa zip).
 */
class LaporanEksporTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        // Logo lembaga dibaca dari disk r2 saat membuat kop — jangan
        // menyentuh bucket sungguhan saat test.
        Storage::fake('r2');
    }

    private function actingAsKeuangan(): static
    {
        return $this->actingAs(
            AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail(),
            'sanctum'
        );
    }

    private function url(string $jenis, string $format): string
    {
        return sprintf(
            '/api/keuangan/laporan/%s/export?format=%s&tahun=%d&bulan=%d&tanggal=%s',
            $jenis,
            $format,
            now()->year,
            now()->month,
            now()->toDateString()
        );
    }

    public static function jenisLaporan(): array
    {
        return [
            'neraca' => ['neraca'],
            'neraca saldo' => ['neraca-saldo'],
            'laba rugi' => ['laba-rugi'],
            'arus kas' => ['arus-kas'],
            'rekonsiliasi' => ['rekonsiliasi'],
            'buku besar' => ['buku-besar'],
            'jurnal umum' => ['jurnal-umum'],
        ];
    }

    public function test_tanpa_login_ditolak(): void
    {
        $this->get($this->url('neraca', 'pdf'))->assertUnauthorized();
    }

    public function test_tanak_privilege_ekspor_ditolak(): void
    {
        // Admin Lembaga tidak punya aksi Ledger/Keuangan sama sekali.
        $this->actingAs(AkunPengguna::where('email', 'admin@lembaga.local')->firstOrFail(), 'sanctum')
            ->get($this->url('neraca', 'pdf'))
            ->assertForbidden();
    }

    public function test_jenis_laporan_tidak_dikenal_ditolak(): void
    {
        $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/bukan-laporan/export?format=pdf')
            ->assertNotFound();
    }

    public function test_format_tidak_dikenal_ditolak(): void
    {
        $this->actingAsKeuangan()
            ->getJson('/api/keuangan/laporan/neraca/export?format=csv')
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Format tidak dikenal. Gunakan pdf atau xlsx.']);
    }

    #[DataProvider('jenisLaporan')]
    public function test_pdf_laporan_dapat_diunduh(string $jenis): void
    {
        $res = $this->actingAsKeuangan()->get($this->url($jenis, 'pdf'));

        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment;', (string) $res->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
    }

    #[DataProvider('jenisLaporan')]
    public function test_excel_laporan_dapat_diunduh(string $jenis): void
    {
        $res = $this->actingAsKeuangan()->get($this->url($jenis, 'xlsx'));

        $res->assertOk();
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $res->headers->get('Content-Type')
        );
        $this->assertStringStartsWith('PK', $res->getContent());
    }

    public function test_nama_berkas_mencerminkan_jenis_dan_periode(): void
    {
        $res = $this->actingAsKeuangan()->get($this->url('laba-rugi', 'pdf'));

        $res->assertOk();
        $this->assertStringContainsString(
            'Laporan-Laba-Rugi-'.now()->year.'-'.now()->month.'.pdf',
            (string) $res->headers->get('Content-Disposition')
        );
    }

    public function test_nama_berkas_buku_besar_mencerminkan_bulan(): void
    {
        $res = $this->actingAsKeuangan()->get($this->url('buku-besar', 'xlsx'));

        $res->assertOk();
        $this->assertStringContainsString(
            'Laporan-Buku-Besar-'.now()->year.'-'.now()->month.'.xlsx',
            (string) $res->headers->get('Content-Disposition')
        );
    }

    public function test_angka_pada_excel_sama_dengan_data_jurnal(): void
    {
        $nominal = 7_500_000;

        $user = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();

        $coa = Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $user->lembaga_id)
            ->whereIn('kode', ['111', '601'])
            ->orderBy('kode')
            ->get()
            ->keyBy('kode');

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/EKS/'.Str::upper(Str::random(6)),
            'tanggal' => now()->startOfMonth()->addDay()->toDateString(),
            'keterangan' => 'Jurnal uji ekspor',
            'total_debit' => $nominal,
            'total_kredit' => $nominal,
            'dibuat_oleh' => $user->id,
            'lembaga_id' => $user->lembaga_id,
        ]);

        foreach ([['111', $nominal, 0], ['601', 0, $nominal]] as [$kode, $debit, $kredit]) {
            JurnalUmumDetail::withoutGlobalScope('lembaga')->create([
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnal->id,
                'coa_id' => $coa[$kode]->id,
                'debit' => $debit,
                'kredit' => $kredit,
            ]);
        }

        $res = $this->actingAsKeuangan()->get($this->url('jurnal-umum', 'xlsx'));

        $res->assertOk();

        $zip = new ZipArchive;
        $zip->open($this->tellTempFile($res->getContent()));

        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        $this->assertIsString($sheet);
        $this->assertStringContainsString($jurnal->nomor, $sheet);
        $this->assertStringContainsString((string) (int) $nominal, $sheet);
    }

    /**
     * Tulis isi berkas ke file sementara supaya bisa dibuka ZipArchive.
     */
    private function tellTempFile(string $isi): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ekspor-test-');
        file_put_contents($path, $isi);

        return $path;
    }
}
