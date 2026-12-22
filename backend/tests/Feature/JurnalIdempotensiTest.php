<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalUmum;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch B.1 — B1-03 idempotensi pada referensi bisnis.
 *
 * `jurnal_umum` memiliki unique global pada `(ref_type, ref_id)`. Dengan
 * unique itu, permintaan kedua untuk referensi yang sama pasti ditolak
 * database. Yang diuji di sini adalah perilaku aplikasi di atas unique
 * tersebut:
 *
 * - permintaan identik → mengembalikan jurnal yang sudah ada (bukan galat),
 * - permintaan dengan isi berbeda → ditolak secara eksplisit,
 * - konflik tidak meninggalkan jurnal yatim dan tidak menggeser counter,
 * - jurnal milik tenant lain tidak pernah diekspos,
 * - kegagalan infrastruktur bukan pelanggaran referensi tetap diteruskan,
 * - semantik pembatalan transaksi PostgreSQL dipahami dan dihormati.
 */
class JurnalIdempotensiTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    private const TANGGAL = '2026-03-10';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeLembaga('Lembaga Uji Idempotensi');
        $this->makeStandardCoa();
    }

    /**
     * @param  array<string, mixed>  $tambahan
     * @return array<string, mixed>
     */
    private function payload(string $refType, string $refId, float $nominal = 100_000, array $tambahan = []): array
    {
        $coaKas = Coa::where('kode', '1101')->firstOrFail()->id;
        $coaPendapatan = Coa::where('kode', '4101')->firstOrFail()->id;

        return array_merge([
            'details' => [
                ['coa_id' => $coaKas, 'debit' => $nominal, 'kredit' => 0, 'keterangan' => 'Kas'],
                ['coa_id' => $coaPendapatan, 'debit' => 0, 'kredit' => $nominal, 'keterangan' => 'Pendapatan'],
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji idempotensi',
            'ref_type' => $refType,
            'ref_id' => $refId,
            'userId' => self::USER_ID,
        ], $tambahan);
    }

    private function counterPartisi(): int
    {
        $nilai = DB::table('jurnal_nomor_urut')
            ->where('lembaga_id', session('lembaga_id'))
            ->max('nomor_urut');

        return (int) $nilai;
    }

    public function test_percobaan_ulang_identik_mengembalikan_jurnal_yang_sudah_ada(): void
    {
        $refId = (string) Str::uuid();

        $pertama = $this->accounting()->createJurnal($this->payload('invoice', $refId));
        $kedua = $this->accounting()->createJurnal($this->payload('invoice', $refId));

        $this->assertTrue($pertama['success'], (string) ($pertama['error'] ?? ''));
        $this->assertTrue($kedua['success'], (string) ($kedua['error'] ?? ''));
        $this->assertTrue($kedua['idempotent'] ?? false, 'Percobaan ulang identik harus ditandai idempoten.');
        $this->assertSame($pertama['jurnal']->id, $kedua['jurnal']->id);
        $this->assertSame($pertama['jurnal']->nomor, $kedua['jurnal']->nomor);
        $this->assertSame(1, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_percobaan_ulang_dengan_isi_berbeda_ditolak_dan_jurnal_tidak_berlipat(): void
    {
        $refId = (string) Str::uuid();

        $pertama = $this->accounting()->createJurnal($this->payload('invoice', $refId, 100_000));
        $kedua = $this->accounting()->createJurnal($this->payload('invoice', $refId, 250_000));

        $this->assertTrue($pertama['success'], (string) ($pertama['error'] ?? ''));
        $this->assertFalse($kedua['success']);
        $this->assertStringContainsString('Referensi sudah dipakai', (string) $kedua['error']);
        $this->assertSame(1, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_konflik_referensi_tidak_meninggalkan_jurnal_yatim_atau_counter_melenceng(): void
    {
        $refId = (string) Str::uuid();

        $this->accounting()->createJurnal($this->payload('invoice', $refId, 100_000));
        $counterSetelahSatu = $this->counterPartisi();

        $this->assertSame(1, $counterSetelahSatu, 'Satu jurnal harus memakai satu counter.');

        $detailSebelum = DB::table('jurnal_umum_detail')->count();

        $konflik = $this->accounting()->createJurnal($this->payload('invoice', $refId, 250_000));

        $this->assertFalse($konflik['success']);

        $this->assertSame(1, JurnalUmum::withoutGlobalScope('lembaga')->count(), 'Tidak boleh ada jurnal kedua.');
        $this->assertSame(
            $detailSebelum,
            DB::table('jurnal_umum_detail')->count(),
            'Detail jurnal tidak boleh bertambah karena permintaan yang ditolak.'
        );
        $this->assertSame(
            0,
            DB::table('jurnal_umum_detail')
                ->whereNotIn('jurnal_umum_id', DB::table('jurnal_umum')->select('id'))
                ->count(),
            'Detail yatim tidak boleh tersisa.'
        );
        $this->assertSame(
            $counterSetelahSatu,
            $this->counterPartisi(),
            'Counter tidak boleh bergerak karena permintaan yang ditolak.'
        );
    }

    public function test_referensi_yang_dipakai_tenant_lain_tidak_ever_diekspos(): void
    {
        $refId = (string) Str::uuid();

        $lembagaA = session('lembaga_id');
        $pertama = $this->accounting()->createJurnal($this->payload('invoice', $refId, 100_000));

        $this->assertTrue($pertama['success'], (string) ($pertama['error'] ?? ''));

        // Tenant lain mencoba memakai referensi yang sama.
        $lembagaB = $this->makeLembaga('Lembaga Uji Idempotensi B');
        $this->makeStandardCoa();

        $kedua = $this->accounting()->createJurnal($this->payload('invoice', $refId, 100_000));

        $this->assertFalse($kedua['success']);
        $this->assertStringContainsString('Referensi sudah dipakai', (string) $kedua['error']);

        // Isi jurnal tenant lain tidak boleh bocor ke tenant pemanggil.
        $pesan = (string) $kedua['error'];
        $this->assertStringNotContainsString($pertama['jurnal']->nomor, $pesan);
        $this->assertStringNotContainsString($pertama['jurnal']->id, $pesan);
        $this->assertStringNotContainsString((string) $lembagaA, $pesan);
        $this->assertStringNotContainsString((string) $lembagaB->id, $pesan);

        $this->assertSame(
            1,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Jurnal tenant lain tidak boleh ikut terduplikasi.'
        );
    }

    public function test_kegagalan_infrastruktur_bukan_pelanggaran_referensi_diteruskan(): void
    {
        $refId = (string) Str::uuid();

        // `keterangan` adalah kolom NOT NULL tanpa default. Mengirim null
        // membuat insert gagal di level database — kegagalan infrastruktur,
        // bukan konflik referensi.
        $payload = $this->payload('invoice', $refId);
        $payload['keterangan'] = null;

        $this->expectException(QueryException::class);

        $this->accounting()->createJurnal($payload);
    }

    public function test_counter_tidak_bergeser_untuk_permintaan_idempoten(): void
    {
        $refId = (string) Str::uuid();

        $this->accounting()->createJurnal($this->payload('invoice', $refId));
        $sebelum = $this->counterPartisi();

        for ($i = 0; $i < 3; $i++) {
            $hasil = $this->accounting()->createJurnal($this->payload('invoice', $refId));
            $this->assertTrue($hasil['success']);
        }

        $this->assertSame($sebelum, $this->counterPartisi());
    }

    /**
     * Semantik pembatalan transaksi PostgreSQL.
     *
     * PostgreSQL membatalkan seluruh transaksi begitu ada pelanggaran
     * unique, sehingga kueri berikutnya pada koneksi yang sama gagal sampai
     * transaksi selesai. MySQL tidak punya sifat itu. Perbedaan inilah yang
     * membuat penanganan balapan referensi harus berada DI LUAR
     * `DB::transaction`.
     *
     * Test ini mendokumentasikan perbedaan itu secara eksplisit, bukan
     * menyamakannya — perilaku keduanya memang berbeda dan itu disengaja.
     */
    public function test_pelanggaran_unik_membatalkan_transaksi_di_postgresql_tetapi_tidak_di_mysql(): void
    {
        $driver = DB::connection()->getDriverName();

        $refId = (string) Str::uuid();
        $hasil = $this->accounting()->createJurnal($this->payload('invoice', $refId));
        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $baris = [
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/DUPLIKAT/2026/03/9999',
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Duplikat referensinya',
            'ref_type' => 'invoice',
            'ref_id' => $refId,
            'total_debit' => 1000,
            'total_kredit' => 1000,
            'dibuat_oleh' => self::USER_ID,
            'lembaga_id' => session('lembaga_id'),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $abortTerjadi = false;

        try {
            DB::transaction(function () use ($baris) {
                try {
                    DB::table('jurnal_umum')->insert($baris);
                } catch (QueryException) {
                    // Pelanggaran unique ditangkap DI DALAM transaksi.
                }

                // Kueri lanjutan pada koneksi yang sama.
                DB::table('jurnal_umum')->count();
            });
        } catch (QueryException) {
            $abortTerjadi = true;
        }

        $this->assertSame(
            $driver === 'pgsql',
            $abortTerjadi,
            'Hanya PostgreSQL yang membatalkan seluruh transaksi pada pelanggaran unique.'
        );
    }
}
