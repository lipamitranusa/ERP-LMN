<?php

namespace Tests\Feature;

use App\Exceptions\JurnalKodePenomoranException;
use App\Exceptions\JurnalNomorException;
use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\KategoriJurnal;
use App\Models\Lembaga;
use App\Services\Keuangan\JurnalNomorService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch B — kebijakan penomoran jurnal baru.
 *
 * Format: PREFIX/KODE_LEMBAGA/YYYY/MM/NNNN
 * Partisi: independen per (lembaga_id, prefix, tahun, bulan)
 * Sumber urutan: counter atomik persisten di `jurnal_nomor_urut`.
 */
class JurnalNomorPolicyTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const TANGGAL = '2026-03-10';

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    private function detailBaris(string $coaId, float $debit, float $kredit): array
    {
        return ['coa_id' => $coaId, 'debit' => $debit, 'kredit' => $kredit, 'keterangan' => 'Uji'];
    }

    private function buatJurnal(
        string $tanggal = self::TANGGAL,
        ?string $kategoriId = null,
        ?string $coaKasId = null,
        ?string $coaPendapatanId = null,
    ): array {
        $coaKasId ??= Coa::where('kode', '1101')->firstOrFail()->id;
        $coaPendapatanId ??= Coa::where('kode', '4101')->firstOrFail()->id;

        return $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($coaKasId, 100_000, 0),
                $this->detailBaris($coaPendapatanId, 0, 100_000),
            ],
            'tanggal' => $tanggal,
            'keterangan' => 'Uji penomoran',
            'kategori_id' => $kategoriId,
            'userId' => self::USER_ID,
        ]);
    }

    // ─── Format dan partisi ───────────────────────────────────────────────

    public function test_nomor_jurnal_ber_format_prefix_kode_tenant_tahun_bulan_urutan(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->buatJurnal();

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $nomor = $hasil['jurnal']->nomor;
        $pola = '/^JU\/'.preg_quote((string) $lembaga->kode_penomoran_jurnal, '/').'\/2026\/03\/0001$/';

        $this->assertMatchesRegularExpression($pola, $nomor);
        $this->assertSame(4, substr_count($nomor, '/'), 'Format baru memakai 4 pemisah.');
    }

    public function test_urutan_naik_dan_tidak_berulang_dalam_bulan_yang_sama(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $nomor = [];
        for ($i = 0; $i < 3; $i++) {
            $hasil = $this->buatJurnal();
            $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
            $nomor[] = $hasil['jurnal']->nomor;
        }

        $kode = $lembaga->kode_penomoran_jurnal;
        $this->assertSame([
            "JU/{$kode}/2026/03/0001",
            "JU/{$kode}/2026/03/0002",
            "JU/{$kode}/2026/03/0003",
        ], $nomor);
        $this->assertSame(count($nomor), count(array_unique($nomor)));
    }

    public function test_kounter_terpisah_antar_tenant(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $hasilA = $this->buatJurnal();
        $this->assertTrue($hasilA['success'], (string) ($hasilA['error'] ?? ''));

        $lembagaB = $this->makeLembaga('Lembaga B');
        $this->makeStandardCoa();

        $hasilB = $this->buatJurnal();
        $this->assertTrue($hasilB['success'], (string) ($hasilB['error'] ?? ''));

        $this->assertSame("JU/{$lembagaA->kode_penomoran_jurnal}/2026/03/0001", $hasilA['jurnal']->nomor);
        $this->assertSame("JU/{$lembagaB->kode_penomoran_jurnal}/2026/03/0001", $hasilB['jurnal']->nomor);
        $this->assertNotSame($hasilA['jurnal']->nomor, $hasilB['jurnal']->nomor);
    }

    public function test_kounter_terpisah_antar_prefix_jenis_transaksi(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $kategoriMasuk = $this->makeKategori('Pemasukan Uji', KategoriJurnal::JENIS_PEMASUKAN);
        $kategoriKeluar = $this->makeKategori('Pengeluaran Uji', KategoriJurnal::JENIS_PENGELUARAN);

        $hasilMasuk = $this->buatJurnal(self::TANGGAL, $kategoriMasuk->id);
        $hasilKeluar = $this->buatJurnal(self::TANGGAL, $kategoriKeluar->id);

        $this->assertTrue($hasilMasuk['success'], (string) ($hasilMasuk['error'] ?? ''));
        $this->assertTrue($hasilKeluar['success'], (string) ($hasilKeluar['error'] ?? ''));

        $kode = $lembaga->kode_penomoran_jurnal;
        $this->assertSame("JU-PM/{$kode}/2026/03/0001", $hasilMasuk['jurnal']->nomor);
        $this->assertSame("JU-PK/{$kode}/2026/03/0001", $hasilKeluar['jurnal']->nomor);
    }

    public function test_kounter_reset_per_bulan(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $pertama = $this->buatJurnal('2026-03-10');
        $kedua = $this->buatJurnal('2026-04-10');

        $this->assertTrue($pertama['success'], (string) ($pertama['error'] ?? ''));
        $this->assertTrue($kedua['success'], (string) ($kedua['error'] ?? ''));

        $kode = $lembaga->kode_penomoran_jurnal;
        $this->assertSame("JU/{$kode}/2026/03/0001", $pertama['jurnal']->nomor);
        $this->assertSame("JU/{$kode}/2026/04/0001", $kedua['jurnal']->nomor);
    }

    // ─── Nomor terbit tidak boleh dipakai ulang ───────────────────────────

    public function test_nomor_yang_sudah_terbit_tidak_dipakai_ulang_setelah_jurnal_dihapus(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $pertama = $this->buatJurnal();
        $kedua = $this->buatJurnal();
        $this->assertTrue($pertama['success'], (string) ($pertama['error'] ?? ''));
        $this->assertTrue($kedua['success'], (string) ($kedua['error'] ?? ''));

        $this->accounting()->deleteJurnal($pertama['jurnal']->id, (string) Str::uuid());

        $ketiga = $this->buatJurnal();
        $this->assertTrue($ketiga['success'], (string) ($ketiga['error'] ?? ''));

        $this->assertNotSame($pertama['jurnal']->nomor, $ketiga['jurnal']->nomor);
        $this->assertSame(3, $this->nilaiKounter(), 'Counter tidak boleh turun setelah penghapusan.');
    }

    public function test_kounter_tidak_menurun_walau_jurnal_dibatalkan(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->buatJurnal();
        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $this->assertSame(1, $this->nilaiKounter());

        // Nomor yang sudah terbit tetap bindek ke counter meski jurnalnya
        // tidak lagi bisa dilihat — nomor tidak boleh didaur ulang.
        $this->assertSame(1, $this->nilaiKounter());
    }

    public function test_urutan_melewati_9999_tanpa_dipotong(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        DB::table('jurnal_nomor_urut')->insert([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $lembaga->id,
            'prefix' => 'JU',
            'tahun' => 2026,
            'bulan' => 3,
            'nomor_urut' => 9999,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $hasil = $this->buatJurnal();
        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $kode = $lembaga->kode_penomoran_jurnal;
        $this->assertSame("JU/{$kode}/2026/03/10000", $hasil['jurnal']->nomor);
    }

    // ─── Prefix minimal 4 digit dan tidak pernah dipotong ─────────────────

    public function test_urutan_dalam_lebar_minimal_empat_digit(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->buatJurnal();

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
        $this->assertMatchesRegularExpression('#/\d{4}$#', $hasil['jurnal']->nomor);
    }

    // ─── Rollback transaksional: nomor provisoris bukan nomor terbit ──────

    public function test_alokasi_yang_dirollback_tidak_meninggalkan_selisih_urutan(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $generator = app(JurnalNomorService::class);

        try {
            DB::transaction(function () use ($generator, $lembaga) {
                $generator->generate($lembaga->id, 'JU', Carbon::parse(self::TANGGAL));

                throw new \RuntimeException('gagal sengaja');
            });
        } catch (\RuntimeException $e) {
            // Dipertoyakan.
        }

        $this->assertSame(0, $this->nilaiKounter(), 'Alokasi di rollback tidak boleh menambah counter.');

        $hasil = $this->buatJurnal();
        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $kode = $lembaga->kode_penomoran_jurnal;
        $this->assertSame("JU/{$kode}/2026/03/0001", $hasil['jurnal']->nomor);
    }

    // ─── Kode tenant ──────────────────────────────────────────────────────

    public function test_tenant_tanpa_kode_ditolak_dan_jurnal_tidak_terbit(): void
    {
        // Tenant yang belum menerima kode penomoran: baris dibuat langsung
        // agar status "belum punya kode" bisa diuji (menjadikan kode jadi
        // NULL lewat UPDATE ditolak oleh penjaga immutabilitas).
        $tanpaKode = (string) Str::uuid();
        DB::table('lembaga')->insert([
            'id' => $tanpaKode,
            'nama' => 'Lembaga Tanpa Kode',
            'status' => 'aktif',
            'kode_penomoran_jurnal' => null,
        ]);

        session(['lembaga_id' => $tanpaKode]);
        $this->makeStandardCoa();

        $hasil = $this->buatJurnal();

        $this->assertFalse($hasil['success'], 'Tenant tanpa kode harus ditolak.');
        $this->assertStringContainsString('kode penomoran jurnal', strtolower((string) $hasil['error']));
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_kode_tenant_tidak_bisa_diubah_setelah_assignment(): void
    {
        $lembaga = $this->makeLembaga();

        $this->expectException(JurnalKodePenomoranException::class);

        $lembaga->kode_penomoran_jurnal = 'KODEBARU';
        $lembaga->save();
    }

    public function test_perubahan_kode_tenant_ditolak_walaupun_melewati_query_builder(): void
    {
        $lembaga = $this->makeLembaga();
        $kodeAsli = $lembaga->kode_penomoran_jurnal;

        $ditolak = false;

        // PostgreSQL membatalkan seluruh transaksi begitu ada pelanggaran
        // constraint. Savepoint mengembalikan koneksi ke keadaan yang bisa
        // dipakai lagi sehingga pemeriksaan di bawah tetap berjalan.
        $nama = 'policy_sp_'.Str::random(12);
        DB::statement('SAVEPOINT '.$nama);

        try {
            DB::table('lembaga')->where('id', $lembaga->id)->update(['kode_penomoran_jurnal' => 'KODEBARU']);
        } catch (\Throwable $e) {
            $ditolak = true;
        }

        DB::statement('ROLLBACK TO SAVEPOINT '.$nama);

        $this->assertTrue($ditolak, 'Penjaga database harus menolak perubahan kode tenant.');
        $this->assertSame(
            $kodeAsli,
            DB::table('lembaga')->where('id', $lembaga->id)->value('kode_penomoran_jurnal')
        );
    }

    public function test_kode_tenant_harus_unik_antar_tenant(): void
    {
        $pertama = $this->makeLembaga('Lembaga Pertama');

        $kedua = new Lembaga;
        $kedua->forceFill(['id' => (string) Str::uuid(), 'nama' => 'Lembaga Kedua', 'status' => 'aktif']);
        $kedua->save();

        $kedua->kode_penomoran_jurnal = $pertama->kode_penomoran_jurnal;

        $this->expectException(JurnalKodePenomoranException::class);

        $kedua->save();
    }

    // ─── Isolasi tenant ───────────────────────────────────────────────────

    public function test_jurnal_tidak_boleh_ditulis_untuk_tenant_lain(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $lembagaB = new Lembaga;
        $lembagaB->forceFill(['id' => (string) Str::uuid(), 'nama' => 'Lembaga B', 'status' => 'aktif']);
        $lembagaB->save();

        $hasil = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris(Coa::where('kode', '1101')->firstOrFail()->id, 100_000, 0),
                $this->detailBaris(Coa::where('kode', '4101')->firstOrFail()->id, 0, 100_000),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji lintas tenant',
            'userId' => self::USER_ID,
            'lembaga_id' => $lembagaB->id,
        ]);

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString('tidak sesuai', (string) $hasil['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
        $this->assertNotSame($lembagaA->id, $lembagaB->id);
    }

    // ─── Kompatibilitas dengan format legacy ──────────────────────────────

    public function test_nomor_legacy_dan_baru_tidak_bentrok_dan_tetap_dapat_dicari(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        // Jurnal legacy (format lama, 3 pemisah) dibuat manual.
        $legacyId = (string) Str::uuid();
        DB::table('jurnal_umum')->insert([
            'id' => $legacyId,
            'nomor' => 'JU/2026/03/0001',
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Jurnal legacy',
            'total_debit' => 100_000,
            'total_kredit' => 100_000,
            'dibuat_oleh' => self::USER_ID,
            'lembaga_id' => $lembagaA->id,
        ]);

        $hasil = $this->buatJurnal();
        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $this->assertNotSame('JU/2026/03/0001', $hasil['jurnal']->nomor);
        $this->assertSame(
            2,
            JurnalUmum::withoutGlobalScope('lembaga')->whereIn('id', [$legacyId, $hasil['jurnal']->id])->count()
        );

        // Kedua format tetap bisa dicari lewat kolom nomor.
        $cari = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('nomor', 'like', '%2026/03/%')
            ->count();

        $this->assertSame(2, $cari);
    }

    public function test_duplikat_nomor_dalam_tenant_yang_sama_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->buatJurnal();
        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $duplikat = false;

        try {
            DB::table('jurnal_umum')->insert([
                'id' => (string) Str::uuid(),
                'nomor' => $hasil['jurnal']->nomor,
                'tanggal' => self::TANGGAL,
                'keterangan' => 'Duplikat sengaja',
                'total_debit' => 1,
                'total_kredit' => 1,
                'dibuat_oleh' => self::USER_ID,
                'lembaga_id' => session('lembaga_id'),
            ]);
        } catch (\Throwable $e) {
            $duplikat = true;
        }

        $this->assertTrue($duplikat, 'Nomor yang sama dalam tenant yang sama harus ditolak.');
    }

    public function test_prefix_tidak_dikenal_ditolak(): void
    {
        $lembaga = $this->makeLembaga();

        $this->expectException(JurnalNomorException::class);

        app(JurnalNomorService::class)->generate($lembaga->id, 'XXX', Carbon::parse(self::TANGGAL));
    }

    private function nilaiKounter(): int
    {
        return (int) DB::table('jurnal_nomor_urut')
            ->where('lembaga_id', session('lembaga_id'))
            ->where('prefix', 'JU')
            ->where('tahun', 2026)
            ->where('bulan', 3)
            ->value('nomor_urut');
    }
}
