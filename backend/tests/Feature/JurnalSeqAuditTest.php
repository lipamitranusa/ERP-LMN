<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Services\Keuangan\JurnalSeqAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch B.1 — B1-05 audit celah sekuens nomor jurnal.
 *
 * Audit celah sekuens membandingkan counter `jurnal_nomor_urut` dengan
 * nomor-nomor yang benar-benar terbit. Celah sendiri bukan selalu cacat —
 * nomor yang terbit lalu dihapus, atau nomor yang hanya dialokasikan,
 * sama-sama meninggalkan celah. Yang harmful adalah celah yang tidak
 * dijelaskan, sehingga audit harus bisa memisahkannya.
 *
 * Test ini memverifikasi klasifikasi celah dan, yang sama pentingnya,
 * memverifikasi bahwa audit **tidak pernah mengubah apa pun**.
 */
class JurnalSeqAuditTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeLembaga('Lembaga Uji Seq Audit');
        $this->makeStandardCoa();
    }

    private function lemmaId(): string
    {
        return (string) session('lembaga_id');
    }

    private function kodeLembaga(): string
    {
        return (string) DB::table('lembaga')->where('id', $this->lemmaId())->value('kode_penomoran_jurnal');
    }

    /**
     * @param  array<string, mixed>  $nilai
     */
    private function sisipCounter(array $nilai = []): void
    {
        DB::table('jurnal_nomor_urut')->insert(array_merge([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $this->lemmaId(),
            'prefix' => 'JU',
            'tahun' => 2026,
            'bulan' => 3,
            'nomor_urut' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $nilai));
    }

    private function sisipJurnal(int $urutan, string $prefix = 'JU', int $tahun = 2026, int $bulan = 3): string
    {
        $id = (string) Str::uuid();
        $nomor = sprintf('%s/%s/%04d/%02d/%04d', $prefix, $this->kodeLembaga(), $tahun, $bulan, $urutan);

        DB::table('jurnal_umum')->insert([
            'id' => $id,
            'nomor' => $nomor,
            'tanggal' => sprintf('%04d-%02d-10', $tahun, $bulan),
            'keterangan' => 'Uji audit sekuens',
            'total_debit' => 1000,
            'total_kredit' => 1000,
            'dibuat_oleh' => self::USER_ID,
            'lembaga_id' => $this->lemmaId(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * @return list<string>
     */
    private function kategoriTemuan(): array
    {
        return collect(JurnalSeqAudit::jalankan()['temuan'])
            ->map(fn (array $temuan) => (string) $temuan['kategori'])
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function kategoriCelahPartisi(string $partisi): array
    {
        $laporan = JurnalSeqAudit::jalankan();

        foreach ($laporan['partisi'] as $baris) {
            if ($baris['partisi'] === $partisi) {
                return $baris['kategori_hilang'];
            }
        }

        return [];
    }

    public function test_partisi_lengkap_tanpa_celah(): void
    {
        $this->sisipCounter(['nomor_urut' => 3]);
        $this->sisipJurnal(1);
        $this->sisipJurnal(2);
        $this->sisipJurnal(3);

        $laporan = JurnalSeqAudit::jalankan();

        $this->assertSame([], $laporan['temuan'], 'Partisi lengkap tidak boleh menghasilkan temuan.');
        $this->assertSame(1, $laporan['ringkasan']['partisi']);
    }

    public function test_nomor_awal_yang_hilang_diklasifikasikan_sebagai_celah_awal(): void
    {
        $this->sisipCounter(['nomor_urut' => 5]);
        $this->sisipJurnal(2);
        $this->sisipJurnal(3);
        $this->sisipJurnal(4);
        $this->sisipJurnal(5);

        $kategori = $this->kategoriCelahPartisi($this->lemmaId().'|JU|2026-03');

        $this->assertContains('celah_awal', $kategori);
        $this->assertNotContains('celah_tengah', $kategori);
        $this->assertNotContains('celah_akhir', $kategori);
    }

    public function test_nomor_tengah_yang_hilang_diklasifikasikan_sebagai_celah_tengah(): void
    {
        $this->sisipCounter(['nomor_urut' => 3]);
        $this->sisipJurnal(1);
        $this->sisipJurnal(3);

        $kategori = $this->kategoriCelahPartisi($this->lemmaId().'|JU|2026-03');

        $this->assertContains('celah_tengah', $kategori);
    }

    public function test_nomor_akhir_yang_hilang_diklasifikasikan_sebagai_celah_akhir(): void
    {
        $this->sisipCounter(['nomor_urut' => 5]);
        $this->sisipJurnal(1);
        $this->sisipJurnal(2);

        $kategori = $this->kategoriCelahPartisi($this->lemmaId().'|JU|2026-03');

        $this->assertContains('celah_akhir', $kategori);
    }

    public function test_counter_positif_tanpa_jurnal_diklasifikasikan_sebagai_reservasi(): void
    {
        $this->sisipCounter(['nomor_urut' => 3]);

        $kategori = $this->kategoriCelahPartisi($this->lemmaId().'|JU|2026-03');

        $this->assertContains('reservasi_tanpa_jurnal', $kategori);
    }

    public function test_jurnal_tanpa_baris_counter_diklasifikasikan_sebagai_counter_hilang(): void
    {
        $this->sisipJurnal(1);

        $this->assertContains('counter_hilang', $this->kategoriTemuan());
    }

    public function test_counter_lebih_kecil_dari_nomor_terbit_diklasifikasikan_sebagai_nomor_di_luar_counter(): void
    {
        $this->sisipCounter(['nomor_urut' => 2]);
        $this->sisipJurnal(1);
        $this->sisipJurnal(5);

        $this->assertContains('nomor_di_luar_counter', $this->kategoriTemuan());
    }

    public function test_jurnal_dengan_prefix_di_luar_registry_ditandai_counter_hilang(): void
    {
        // Prefix 'XX' tidak ada di registry penomoran, jadi partisinya
        // tidak mungkin punya baris counter yang sah.
        $this->sisipJurnal(1, 'XX');

        $this->assertContains('counter_hilang', $this->kategoriTemuan());
    }

    public function test_nomor_yang_terbit_lalu_dihapus_diklasifikasikan_sebagai_terbit_lalu_dihapus(): void
    {
        $hasil = $this->accounting()->createJurnal([
            'details' => [
                ['coa_id' => Coa::where('kode', '1101')->firstOrFail()->id, 'debit' => 1000, 'kredit' => 0, 'keterangan' => 'Kas'],
                ['coa_id' => Coa::where('kode', '4101')->firstOrFail()->id, 'debit' => 0, 'kredit' => 1000, 'keterangan' => 'Pendapatan'],
            ],
            'tanggal' => '2026-03-10',
            'keterangan' => 'Uji penerbitan lalu hapus',
            'userId' => self::USER_ID,
        ]);

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $this->assertTrue($this->accounting()->deleteJurnal($hasil['jurnal']->id, self::USER_ID));

        $kategori = $this->kategoriCelahPartisi($this->lemmaId().'|JU|2026-03');

        $this->assertContains('terbit_lalu_dihapus', $kategori);
        $this->assertNotContains('celah_akhir', $kategori);
    }

    public function test_audit_tidak_pernah_mengubah_counter_atau_mengisi_celah(): void
    {
        $this->sisipCounter(['nomor_urut' => 5]);
        $this->sisipJurnal(1);
        $this->sisipJurnal(3);

        $counterSebelum = DB::table('jurnal_nomor_urut')->orderBy('id')->get()->map(fn ($row) => (int) $row->nomor_urut)->all();
        $jurnalSebelum = JurnalUmum::withoutGlobalScope('lembaga')->count();

        JurnalSeqAudit::jalankan();
        JurnalSeqAudit::jalankan();

        $counterSesudah = DB::table('jurnal_nomor_urut')->orderBy('id')->get()->map(fn ($row) => (int) $row->nomor_urut)->all();

        $this->assertSame($counterSebelum, $counterSesudah, 'Audit tidak boleh mengubah counter.');
        $this->assertSame($jurnalSebelum, JurnalUmum::withoutGlobalScope('lembaga')->count(), 'Audit tidak boleh menambah jurnal.');
    }

    public function test_audit_melaporkan_batas_yang_tidak_bisa_dideteksi(): void
    {
        $laporan = JurnalSeqAudit::jalankan();

        $this->assertNotEmpty($laporan['batasan'], 'Batas audit harus dinyatakan.');
        $this->assertStringContainsString('rollback', implode(' ', $laporan['batasan']));
    }

    public function test_perintah_audit_bersifat_read_only(): void
    {
        $this->sisipCounter(['nomor_urut' => 2]);
        $this->sisipJurnal(1);

        $this->artisan('jurnal:seq:audit')->assertSuccessful();
    }
}
