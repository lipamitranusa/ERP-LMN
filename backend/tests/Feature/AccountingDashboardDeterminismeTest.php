<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\Lembaga;
use App\Services\Keuangan\AccountingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Dasbor akuntansi tidak boleh bergantung pada tanggal eksekusi.
 *
 * DATE-01: `AccountingDashboardTest` menaruh jurnal di
 * `now()->startOfMonth()->addDays(2)`. Dasbor dengan sengaja tidak
 * menghitung jurnal bertanggal masa depan, sehingga pada tanggal 1 atau 2
 * setiap bulan jurnal uji berada di masa depan dan saldo kas menjadi 0.
 * Test itu lulus pada 30 November 2026 dan gagal pada 1 Desember 2026 —
 * baseline "443 PASS" hanya berlaku pada tanggal itu.
 *
 * Test di sini mengunci waktu pada batas-batas bulan dan tahun, lalu
 * membuktikan hasil dasbor identik di semua tanggal tersebut.
 */
class AccountingDashboardDeterminismeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Tanggal yang pernah menyesatkan: awal bulan (hari ke-1), akhir bulan
     * dengan 30/31 hari, akhir Februari pada tahun leap, pergantian tahun,
     * dan tengah bulan.
     *
     * @return array<int, array{0: string}>
     */
    public static function batasKalenderProvider(): array
    {
        return [
            'awal tahun' => ['2026-01-01'],
            'awal bulan pada tahun non-leap' => ['2026-02-01'],
            'akhir Februari tahun leap' => ['2024-02-29'],
            'akhir Februari tahun non-leap' => ['2026-02-28'],
            'akhir bulan 31 hari' => ['2026-03-31'],
            'tengah bulan' => ['2026-06-15'],
            'awal bulan terakhir' => ['2026-12-01'],
            'akhir tahun' => ['2026-12-31'],
            'pergantian tahun' => ['2027-01-01'],
        ];
    }

    #[DataProvider('batasKalenderProvider')]
    public function test_dasbor_memberi_hasil_sama_di_setiap_batas_kalender(string $tanggal): void
    {
        Carbon::setTestNow(Carbon::parse($tanggal.' 10:00:00'));

        try {
            $lembaga = Lembaga::create([
                'id' => (string) Str::uuid(),
                'nama' => 'Lembaga Batas '.$tanggal,
            ]);

            session(['lembaga_id' => $lembaga->id]);

            $bank = Coa::create([
                'id' => (string) Str::uuid(),
                'kode' => '1102',
                'nama' => 'Bank BCA',
                'jenis' => Coa::JENIS_AKTIVA_LANCAR,
                'kelompok' => 'debit',
                'is_aktif' => true,
                'urutan' => 0,
            ]);

            $piutang = Coa::create([
                'id' => (string) Str::uuid(),
                'kode' => '1105',
                'nama' => 'Piutang Usaha',
                'jenis' => Coa::JENIS_AKTIVA_LANCAR,
                'kelompok' => 'debit',
                'is_aktif' => true,
                'urutan' => 0,
            ]);

            // Tanggal jurnal memakai startOfMonth(): dijamin berada di dalam
            // periode berjalan dan tidak pernah di masa depan.
            $tanggalJurnal = now()->startOfMonth()->toDateString();
            $this->assertLessThanOrEqual(
                now()->toDateString(),
                $tanggalJurnal,
                'Tanggal jurnal uji harus tidak pernah berada di masa depan.'
            );

            $this->buatJurnal($tanggalJurnal, $bank, $piutang, 5_000_000);

            $dash = app(AccountingService::class)->dashboard();

            $this->assertSame(1, $dash['ringkasan']['jumlah_jurnal'], 'Jurnal periode berjalan harus terhitung.');
            $this->assertEqualsWithDelta(5_000_000, $dash['ringkasan']['total_debit'], 0.01);
            $this->assertEqualsWithDelta(5_000_000, $dash['ringkasan']['saldo_kas_bank'], 0.01);
            $this->assertSame((int) now()->month, $dash['periode']['bulan']);
            $this->assertSame((int) now()->year, $dash['periode']['tahun']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_jurnal_bertanggal_masa_depan_tidak_mengubah_saldo_kas(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-01 10:00:00'));

        try {
            $lembaga = Lembaga::create([
                'id' => (string) Str::uuid(),
                'nama' => 'Lembaga Jurnal Masa Depan',
            ]);

            session(['lembaga_id' => $lembaga->id]);

            $bank = Coa::create([
                'id' => (string) Str::uuid(),
                'kode' => '1102',
                'nama' => 'Bank BCA',
                'jenis' => Coa::JENIS_AKTIVA_LANCAR,
                'kelompok' => 'debit',
                'is_aktif' => true,
                'urutan' => 0,
            ]);

            $piutang = Coa::create([
                'id' => (string) Str::uuid(),
                'kode' => '1105',
                'nama' => 'Piutang Usaha',
                'jenis' => Coa::JENIS_AKTIVA_LANCAR,
                'kelompok' => 'debit',
                'is_aktif' => true,
                'urutan' => 0,
            ]);

            $this->buatJurnal(now()->startOfMonth()->toDateString(), $bank, $piutang, 5_000_000);
            $this->buatJurnal(now()->addDay()->toDateString(), $bank, $piutang, 7_000_000);

            $dash = app(AccountingService::class)->dashboard();

            // Jurnal masa depan tidak boleh ikut menambah saldo kas berjalan.
            $this->assertEqualsWithDelta(5_000_000, $dash['ringkasan']['saldo_kas_bank'], 0.01);
        } finally {
            Carbon::setTestNow();
        }
    }

    private function buatJurnal(string $tanggal, Coa $bank, Coa $piutang, float $nilai): void
    {
        $jurnal = JurnalUmum::create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/DET/'.Str::upper(Str::random(8)),
            'tanggal' => $tanggal,
            'keterangan' => 'Jurnal uji determinisme',
            'total_debit' => $nilai,
            'total_kredit' => $nilai,
            'dibuat_oleh' => null,
        ]);

        JurnalUmumDetail::create([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnal->id,
            'coa_id' => $bank->id,
            'debit' => $nilai,
            'kredit' => 0,
        ]);

        JurnalUmumDetail::create([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $jurnal->id,
            'coa_id' => $piutang->id,
            'debit' => 0,
            'kredit' => $nilai,
        ]);
    }
}
