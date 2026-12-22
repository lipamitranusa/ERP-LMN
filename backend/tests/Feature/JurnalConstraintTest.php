<?php

namespace Tests\Feature;

use App\Exceptions\JurnalKodePenomoranException;
use App\Models\Coa;
use App\Models\Lembaga;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch B.1 — B1-06 constraint database.
 *
 * Menguji apa yang benar-benar ditegakkan database, bukan sekadar
 * validasi aplikasi.
 *
 * Catatan penting: MySQL **menerapkan** CHECK constraint sejak 8.0.16
 * (versi uji di sini 8.0.30). Pernyataan lama bahwa "MySQL mengabaikan
 * CHECK" tidak berlaku untuk versi ini — perbedaan itu hanya ada pada
 * MySQL 8.0.15 dan sebelumnya.
 *
 * Setiap penolakan diuji lewat jalur yang sama: penulisan langsung
 * (`DB::table()->insert()`), bukan lewat model. Dengan begitu yang diuji
 * benar-benar guarantor database.
 */
class JurnalConstraintTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeLembaga('Lembaga Uji Constraint');
        $this->makeStandardCoa();
    }

    /**
     * Jalankan operasi di dalam savepoint.
     *
     * PostgreSQL membatalkan seluruh transaksi begitu ada pelanggaran
     * constraint. Tanpa savepoint, satu penolakan akan membuat seluruh
     * test berikutnya tidak bisariamati. Savepoint mengembalikan koneksi
     * ke keadaan yang bisa dipakai lagi, dan berlaku untuk MySQL maupun
     * PostgreSQL.
     *
     * @param  callable(): void  $operasi
     */
    private function dalamSavepoint(callable $operasi): ?QueryException
    {
        $nama = 'b1_sp_'.Str::random(12);
        DB::statement('SAVEPOINT '.$nama);

        try {
            $operasi();
        } catch (QueryException $e) {
            DB::statement('ROLLBACK TO SAVEPOINT '.$nama);

            return $e;
        }

        DB::statement('RELEASE SAVEPOINT '.$nama);

        return null;
    }

    private function assertDitolak(callable $operasi, string $keterangan): void
    {
        $galat = $this->dalamSavepoint($operasi);

        $this->assertNotNull($galat, $keterangan.' — seharusnya ditolak database.');
    }

    /**
     * @param  array<string, mixed>  $nilai
     */
    private function sisipCounter(array $nilai): void
    {
        DB::table('jurnal_nomor_urut')->insert(array_merge([
            'id' => (string) Str::uuid(),
            'lembaga_id' => session('lembaga_id'),
            'prefix' => 'JU',
            'tahun' => 2026,
            'bulan' => 3,
            'nomor_urut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $nilai));
    }

    /**
     * @return list<string>
     */
    private function constraintCheck(): array
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            $rows = DB::select(
                'SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME LIKE ?',
                ['jurnal_nomor_urut%']
            );

            return collect($rows)->map(fn ($row) => $row->CONSTRAINT_NAME)->values()->all();
        }

        if ($driver === 'pgsql') {
            $rows = DB::select(
                "SELECT con.conname AS name FROM pg_constraint con
                 JOIN pg_class rel ON rel.oid = con.conrelid
                 WHERE rel.relname = 'jurnal_nomor_urut' AND con.contype = 'c'"
            );

            return collect($rows)->map(fn ($row) => $row->name)->values()->all();
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function daftarTrigger(): array
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            $rows = DB::select(
                'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS
                 WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE ?',
                ['%jurnal%']
            );

            return collect($rows)->map(fn ($row) => $row->TRIGGER_NAME)->values()->all();
        }

        if ($driver === 'pgsql') {
            $rows = DB::select(
                "SELECT tg.tgname AS name FROM pg_trigger tg
                 JOIN pg_class rel ON rel.oid = tg.tgrelid
                 WHERE NOT tg.tgisinternal AND rel.relname IN ('jurnal_nomor_urut', 'jurnal_umum', 'lembaga')"
            );

            return collect($rows)->map(fn ($row) => $row->name)->values()->all();
        }

        return [];
    }

    // ─── Keberadaan constraint ────────────────────────────────────────────

    public function test_keempat_constraint_nilai_counter_terpasang_di_database(): void
    {
        $daftar = $this->constraintCheck();

        foreach ([
            'jurnal_nomor_urut_bulan_check',
            'jurnal_nomor_urut_tahun_check',
            'jurnal_nomor_urut_nilai_check',
            'jurnal_nomor_urut_prefix_check',
        ] as $nama) {
            $this->assertContains($nama, $daftar, "Constraint {$nama} harus ada di database.");
        }
    }

    public function test_trigger_penjaga_counter_dan_nomor_jurnal_terpasang(): void
    {
        $daftar = $this->daftarTrigger();

        $this->assertContains('jurnal_nomor_urut_monoton', $daftar);
        $this->assertContains('jurnal_nomor_urut_lindungi_hapus', $daftar);
        $this->assertContains('jurnal_umum_nomor_immutable', $daftar);
        $this->assertContains('lemma_kode_penomoran_jurnal_immutable', $daftar);
    }

    // ─── Penolakan write langsung ─────────────────────────────────────────

    public function test_bulan_nol_ditolak_database(): void
    {
        $this->assertDitolak(
            fn () => $this->sisipCounter(['bulan' => 0]),
            'Bulan 0 di luar rentang 1-12.'
        );
    }

    public function test_bulan_tiga_belas_ditolak_database(): void
    {
        $this->assertDitolak(
            fn () => $this->sisipCounter(['bulan' => 13]),
            'Bulan 13 di luar rentang 1-12.'
        );
    }

    public function test_tahun_di_luar_rentang_ditolak_database(): void
    {
        $this->assertDitolak(
            fn () => $this->sisipCounter(['tahun' => 1899]),
            'Tahun 1899 di bawah batas bawah.'
        );

        $this->assertDitolak(
            fn () => $this->sisipCounter(['tahun' => 10000]),
            'Tahun 10000 di atas batas atas.'
        );
    }

    public function test_counter_negatif_ditolak_database(): void
    {
        $this->assertDitolak(
            fn () => $this->sisipCounter(['nomor_urut' => -1]),
            'Counter negatif.'
        );
    }

    public function test_counter_melimpah_ditolak_database(): void
    {
        $this->assertDitolak(
            fn () => $this->sisipCounter(['nomor_urut' => '18446744073709551616']),
            'Counter melebihi batas unsigned big integer.'
        );
    }

    public function test_prefix_tidak_dikenal_ditolak_database(): void
    {
        $this->assertDitolak(
            fn () => $this->sisipCounter(['prefix' => 'XX']),
            'Prefix di luar registry.'
        );
    }

    public function test_nilai_partisi_null_ditolak_database(): void
    {
        $this->assertDitolak(
            fn () => $this->sisipCounter(['bulan' => null]),
            'Bulan null.'
        );

        $this->assertDitolak(
            fn () => $this->sisipCounter(['tahun' => null]),
            'Tahun null.'
        );

        $this->assertDitolak(
            fn () => $this->sisipCounter(['prefix' => null]),
            'Prefix null.'
        );
    }

    public function test_partisi_duplikat_ditolak_database(): void
    {
        $this->sisipCounter(['prefix' => 'JU', 'tahun' => 2026, 'bulan' => 3, 'nomor_urut' => 1]);

        $this->assertDitolak(
            fn () => $this->sisipCounter(['prefix' => 'JU', 'tahun' => 2026, 'bulan' => 3, 'nomor_urut' => 2]),
            'Partisi sekuens ganda.'
        );
    }

    public function test_kode_tenant_duplikat_ditolak_database(): void
    {
        $lembagaId = (string) session('lembaga_id');
        $kode = (string) DB::table('lembaga')->where('id', $lembagaId)->value('kode_penomoran_jurnal');

        $this->assertNotEmpty($kode, 'Tenant uji harus punya kode penomoran.');

        // Baris kedua dibuat langsung lewat SQL dengan kode NULL, supaya
        // trigger immutabilitas tidak ikut menolak — trigger hanya
        // melarang perubahan nilai yang sudah terisi.
        $idBaru = (string) Str::uuid();

        DB::table('lembaga')->insert([
            'id' => $idBaru,
            'nama' => 'Lembaga Uji Constraint B',
            'kode_penomoran_jurnal' => null,
        ]);

        $this->assertDitolak(
            fn () => DB::table('lembaga')->where('id', $idBaru)->update(['kode_penomoran_jurnal' => $kode]),
            'Kode penomoran jurnal yang sama dipakai dua tenant.'
        );
    }

    public function test_kode_tenant_yang_sudah_diassign_tidak_bisa_diubah_lewat_sql(): void
    {
        $lembagaId = (string) session('lembaga_id');
        $kodeLama = (string) DB::table('lembaga')->where('id', $lembagaId)->value('kode_penomoran_jurnal');

        $this->assertDitolak(
            fn () => DB::table('lembaga')->where('id', $lembagaId)->update(['kode_penomoran_jurnal' => 'LAIN01']),
            'Kode penomoran jurnal harus immutable.'
        );

        $this->assertSame(
            $kodeLama,
            (string) DB::table('lembaga')->where('id', $lembagaId)->value('kode_penomoran_jurnal')
        );
    }

    public function test_counter_tidak_bisa_diturunkan_lewat_sql_langsung(): void
    {
        $this->sisipCounter(['nomor_urut' => 5]);

        $this->assertDitolak(
            fn () => DB::table('jurnal_nomor_urut')->update(['nomor_urut' => 4]),
            'Counter tidak boleh diturunkan.'
        );

        $this->assertSame(
            5,
            (int) DB::table('jurnal_nomor_urut')->max('nomor_urut'),
            'Nilai counter harus tetap.'
        );
    }

    public function test_counter_tidak_bisa_dihapus_lewat_sql_langsung(): void
    {
        $this->sisipCounter(['nomor_urut' => 5]);

        $this->assertDitolak(
            fn () => DB::table('jurnal_nomor_urut')->delete(),
            'Baris counter adalah bukti penerbitan nomor.'
        );

        $this->assertSame(1, DB::table('jurnal_nomor_urut')->count());
    }

    public function test_nomor_jurnal_yang_sudah_terbit_tidak_bisa_diubah_lewat_sql(): void
    {
        $hasil = $this->accounting()->createJurnal([
            'details' => [
                ['coa_id' => Coa::where('kode', '1101')->firstOrFail()->id, 'debit' => 1000, 'kredit' => 0, 'keterangan' => 'Kas'],
                ['coa_id' => Coa::where('kode', '4101')->firstOrFail()->id, 'debit' => 0, 'kredit' => 1000, 'keterangan' => 'Pendapatan'],
            ],
            'tanggal' => '2026-03-10',
            'keterangan' => 'Uji immutabilitas nomor',
            'userId' => self::USER_ID,
        ]);

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $nomorAwal = $hasil['jurnal']->nomor;

        $this->assertDitolak(
            fn () => DB::table('jurnal_umum')->where('id', $hasil['jurnal']->id)->update(['nomor' => 'JU/DIUBAH/2026/03/0001']),
            'Nomor jurnal yang sudah terbit tidak boleh diubah.'
        );

        $this->assertSame(
            $nomorAwal,
            (string) DB::table('jurnal_umum')->where('id', $hasil['jurnal']->id)->value('nomor')
        );
    }

    // ─── Batas aplikasi vs database ───────────────────────────────────────

    public function test_format_kode_tenant_hanya_divalidasi_di_level_aplikasi(): void
    {
        // Database hanya menegakkan panjang (varchar 12) dan keunikan.
        // Format huruf/angka adalah aturan aplikasi.
        foreach (['ada spasi', 'huruf kecil', 'memuat slash', 'ABCDEFGHIJKLM'] as $kodeBuruk) {
            try {
                Lembaga::normalisasiKodePenomoranJurnal($kodeBuruk);
                $this->fail("Kode '{$kodeBuruk}' seharusnya ditolak aplikasi.");
            } catch (JurnalKodePenomoranException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('ABC', Lembaga::normalisasiKodePenomoranJurnal('abc'));
    }

    public function test_kode_tenant_yang_sudah_diassign_ditolak_di_level_aplikasi(): void
    {
        $lembaga = Lembaga::withoutGlobalScope('lembaga')->find((string) session('lembaga_id'));

        $this->assertNotNull($lembaga);
        $this->assertNotEmpty((string) $lembaga->kode_penomoran_jurnal);

        $this->expectException(JurnalKodePenomoranException::class);

        $lembaga->assignKodePenomoranJurnal('LAIN02');
    }
}
