<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\Lembaga;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch 1 — invariant dasar double entry pada jurnal umum.
 *
 * Test case: TC-ACC-010, 011, 012, 013, 014, 015, 017, 020, 027, 028, 117.
 * Rujukan: QA/ACCOUNTING_TEST_CASES.md dan QA/ACCOUNTING_BUGS.md.
 */
class AccountingInvariantJurnalTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const TANGGAL = '2026-03-10';

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }

    private function detailBaris(string $coaId, float $debit, float $kredit): array
    {
        return ['coa_id' => $coaId, 'debit' => $debit, 'kredit' => $kredit, 'keterangan' => 'Uji'];
    }

    // ─── TC-ACC-010 … 012: validasi balance saat create ────────────────────

    public function test_tc_acc_010_jurnal_tidak_seimbang_ditolak_sebelum_insert(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 100_000, 0),
                $this->detailBaris($this->coa('1105')->id, 0, 200_000),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-010 — tidak seimbang',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse($result['success'], 'Jurnal tidak seimbang harus ditolak.');
        $this->assertStringContainsString('harus sama dengan', (string) $result['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
        $this->assertSame(0, DB::table('jurnal_umum_detail')->count());
    }

    public function test_tc_acc_011_jurnal_dengan_satu_baris_detail_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 100_000, 100_000),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-011 — satu baris',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Minimal 2 baris', (string) $result['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_tc_acc_012_jurnal_dengan_total_nol_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 0, 0),
                $this->detailBaris($this->coa('1105')->id, 0, 0),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-012 — total nol',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('tidak boleh nol', (string) $result['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    // ─── TC-ACC-013, 014: konsistensi header vs jumlah detail ─────────────

    public function test_tc_acc_013_total_header_jurnal_sama_dengan_jumlah_baris_detail(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 1_000_000, 0),
                $this->detailBaris($this->coa('1105')->id, 500_000, 0),
                $this->detailBaris($this->coa('4101')->id, 0, 1_500_000),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-013',
            'userId' => self::USER_ID,
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $jurnal = $result['jurnal'];

        $baris = JurnalUmumDetail::where('jurnal_umum_id', $jurnal->id)->get();

        $this->assertEqualsWithDelta(
            (float) $baris->sum('debit'),
            (float) $jurnal->total_debit,
            0.01,
            'total_debit header harus sama dengan jumlah debit detail.'
        );
        $this->assertEqualsWithDelta(
            (float) $baris->sum('kredit'),
            (float) $jurnal->total_kredit,
            0.01,
            'total_kredit header harus sama dengan jumlah kredit detail.'
        );
    }

    public function test_tc_acc_014_jurnal_dengan_nilai_lebih_dari_dua_desimal_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        // Tiga baris dengan tiga desimal: pembulatan per-baris (333,34)
        // tidak sama dengan pembulatan total (1.000,00). Selisih satu sen
        // ini tidak boleh hilang diam-diam — jurnal ditolak.
        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 333.335, 0),
                $this->detailBaris($this->coa('1105')->id, 333.335, 0),
                $this->detailBaris($this->coa('5101')->id, 333.33, 0),
                $this->detailBaris($this->coa('4101')->id, 0, 1000.00),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-014 — pembulatan',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse(
            $result['success'],
            'Jurnal dengan nominal lebih dari 2 desimal tidak dapat disimpan tanpa mengubah total.'
        );
        $this->assertStringContainsString('2 desimal', (string) $result['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_tc_acc_014_header_jurnal_sama_dengan_jumlah_baris_detail(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        // Tiga baris 2 desimal yang persis berjumlah 1.000,00.
        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 333.33, 0),
                $this->detailBaris($this->coa('1105')->id, 333.33, 0),
                $this->detailBaris($this->coa('5101')->id, 333.34, 0),
                $this->detailBaris($this->coa('4101')->id, 0, 1000.00),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-014 — header = jumlah detail',
            'userId' => self::USER_ID,
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $jurnal = $result['jurnal'];

        $baris = JurnalUmumDetail::where('jurnal_umum_id', $jurnal->id)->get();

        $this->assertEqualsWithDelta(
            (float) $baris->sum('debit'),
            (float) $jurnal->total_debit,
            0.0,
            'Header harus identik dengan jumlah detail.'
        );
        $this->assertEqualsWithDelta(
            (float) $baris->sum('kredit'),
            (float) $jurnal->total_kredit,
            0.0,
            'Header harus identik dengan jumlah detail.'
        );
    }

    public function test_tc_acc_014_jurnal_dengan_selisih_pembulatan_satu_sen_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        // 100,005 vs 100,004 — berbeda 0,001; bccomp(..., 2) memotong
        // (bukan membulatkan) sehingga kedua sisi dianggap sama.
        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 100.005, 0),
                $this->detailBaris($this->coa('1105')->id, 0, 100.004),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-014 — selisih pembulatan',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse(
            $result['success'],
            'Jurnal dengan total_debit != total_kredit tidak boleh tersimpan.'
        );
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    // ─── TC-ACC-015: baris detail "ganda" ─────────────────────────────────

    public function test_tc_acc_015_baris_detail_debit_dan_kredit_sekali_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 100_000, 100_000),
                $this->detailBaris($this->coa('1105')->id, 0, 0),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-015 — baris ganda',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse(
            $result['success'],
            'Baris detail yang punya debit dan kredit sekaligus harus ditolak.'
        );
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    // ─── TC-ACC-017: validasi COA per lembaga ─────────────────────────────

    public function test_tc_acc_017_detail_coa_lembaga_lain_ditolak(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();
        $coaA = $this->coa('1101');

        $lembagaB = Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => 'Lembaga B',
        ]);
        $coaB = Coa::create([
            'id' => (string) Str::uuid(),
            'kode' => '1101',
            'nama' => 'Kas Tunai B',
            'jenis' => Coa::JENIS_AKTIVA_LANCAR,
            'kelompok' => Coa::KELOMPOK_DEBIT,
            'is_aktif' => true,
            'urutan' => 0,
            'lembaga_id' => $lembagaB->id,
        ]);

        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($coaA->id, 100_000, 0),
                $this->detailBaris($coaB->id, 0, 100_000),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-017 — COA lembaga lain',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse(
            $result['success'],
            'Jurnal yang memakai COA lembaga lain harus ditolak.'
        );
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_tc_acc_017_detail_coa_lembaga_lain_ditolak_tanpa_konteks_lembaga(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $lembagaB = Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => 'Lembaga B',
        ]);
        $coaB = Coa::create([
            'id' => (string) Str::uuid(),
            'kode' => '1101',
            'nama' => 'Kas Tunai B',
            'jenis' => Coa::JENIS_AKTIVA_LANCAR,
            'kelompok' => Coa::KELOMPOK_DEBIT,
            'is_aktif' => true,
            'urutan' => 0,
            'lembaga_id' => $lembagaB->id,
        ]);

        // Superadmin tanpa memilih lembaga → global scope tidak berlaku.
        session(['lembaga_id' => null]);

        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($coaB->id, 100_000, 0),
                $this->detailBaris($coaB->id, 0, 100_000),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-017 — lintas tenant tanpa konteks',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse(
            $result['success'],
            'Validasi COA tidak boleh bergantung pada session — jurnal lintas lembaga harus ditolak.'
        );
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    // ─── TC-ACC-020: posting atomik ────────────────────────────────────────

    public function test_tc_acc_020_jurnal_yatim_tidak_pernah_ada_setelah_detail_gagal_disimpan(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        JurnalUmumDetail::creating(function () {
            throw new \RuntimeException('Uji atomicity: insert detail gagal.');
        });

        try {
            $this->accounting()->createJurnal([
                'details' => [
                    $this->detailBaris($this->coa('1101')->id, 100_000, 0),
                    $this->detailBaris($this->coa('1105')->id, 0, 100_000),
                ],
                'tanggal' => self::TANGGAL,
                'keterangan' => 'Uji TC-ACC-020 — atomic',
                'userId' => self::USER_ID,
            ]);
            $this->fail('createJurnal seharusnya gagal saat menyimpan detail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('insert detail gagal', $e->getMessage());
        } finally {
            JurnalUmumDetail::flushEventListeners();
        }

        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Header jurnal tidak boleh tertinggal (jurnal yatim) saat insert detail gagal.'
        );
        $this->assertSame(0, DB::table('jurnal_umum_detail')->count());
    }

    // ─── TC-ACC-027, 028: nomor jurnal ─────────────────────────────────────

    public function test_tc_acc_027_nomor_jurnal_unik_dan_berurutan(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();

        $nomor = [];
        for ($i = 0; $i < 3; $i++) {
            $result = $this->accounting()->createJurnal([
                'details' => [
                    $this->detailBaris($this->coa('1101')->id, 100_000, 0),
                    $this->detailBaris($this->coa('4101')->id, 0, 100_000),
                ],
                'tanggal' => self::TANGGAL,
                'keterangan' => 'Uji TC-ACC-027 '.$i,
                'userId' => self::USER_ID,
            ]);

            $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
            $nomor[] = $result['jurnal']->nomor;
        }

        // Format Batch B: PREFIX/KODE_LEMBAGA/YYYY/MM/NNNN — kode tenant
        // membuat nomor unik lintas tenant tanpa mengubah klasifikasi
        // akuntansi prefix lama.
        $kode = $lembaga->kode_penomoran_jurnal;

        $this->assertSame([
            "JU/{$kode}/2026/03/0001",
            "JU/{$kode}/2026/03/0002",
            "JU/{$kode}/2026/03/0003",
        ], $nomor);
        $this->assertSame(count($nomor), count(array_unique($nomor)), 'Nomor jurnal harus unik.');
    }

    public function test_tc_acc_027_nomor_jurnal_tidak_dipakai_ulang_setelah_jurnal_dihapus(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $buat = function (string $keterangan) {
            $result = $this->accounting()->createJurnal([
                'details' => [
                    $this->detailBaris($this->coa('1101')->id, 100_000, 0),
                    $this->detailBaris($this->coa('4101')->id, 0, 100_000),
                ],
                'tanggal' => self::TANGGAL,
                'keterangan' => $keterangan,
                'userId' => self::USER_ID,
            ]);

            $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));

            return $result['jurnal'];
        };

        $pertama = $buat('Uji TC-ACC-027 — pertama');
        $kedua = $buat('Uji TC-ACC-027 — kedua');

        $this->accounting()->deleteJurnal($pertama->id, (string) Str::uuid());

        try {
            $ketiga = $buat('Uji TC-ACC-027 — ketiga');
        } catch (\Throwable $e) {
            $this->fail(
                'Jurnal setelah penghapusan gagal disimpan: '.get_class($e).' — '.$e->getMessage()
            );
        }

        $this->assertNotSame(
            $pertama->nomor,
            $ketiga->nomor,
            'Nomor jurnal yang sudah dipakai tidak boleh dipakai ulang.'
        );
        $this->assertNotSame($kedua->nomor, $ketiga->nomor);
    }

    public function test_tc_acc_028_nomor_jurnal_tidak_bentrok_antar_lembaga(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $hasilA = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 100_000, 0),
                $this->detailBaris($this->coa('4101')->id, 0, 100_000),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-028 — lembaga A',
            'userId' => self::USER_ID,
        ]);

        $this->assertTrue($hasilA['success'], (string) ($hasilA['error'] ?? ''));

        $lembagaB = Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => 'Lembaga B',
        ]);
        session(['lembaga_id' => $lembagaB->id]);

        $kasB = Coa::create([
            'id' => (string) Str::uuid(),
            'kode' => '1101',
            'nama' => 'Kas Tunai B',
            'jenis' => Coa::JENIS_AKTIVA_LANCAR,
            'kelompok' => Coa::KELOMPOK_DEBIT,
            'is_aktif' => true,
            'urutan' => 0,
            'lembaga_id' => $lembagaB->id,
        ]);
        $pendapatanB = Coa::create([
            'id' => (string) Str::uuid(),
            'kode' => '4101',
            'nama' => 'Pendapatan B',
            'jenis' => Coa::JENIS_PENDAPATAN,
            'kelompok' => Coa::KELOMPOK_KREDIT,
            'is_aktif' => true,
            'urutan' => 0,
            'lembaga_id' => $lembagaB->id,
        ]);

        try {
            $hasilB = $this->accounting()->createJurnal([
                'details' => [
                    $this->detailBaris($kasB->id, 100_000, 0),
                    $this->detailBaris($pendapatanB->id, 0, 100_000),
                ],
                'tanggal' => self::TANGGAL,
                'keterangan' => 'Uji TC-ACC-028 — lembaga B',
                'userId' => self::USER_ID,
            ]);
        } catch (\Throwable $e) {
            $this->fail(
                'Jurnal lembaga kedua gagal disimpan (bentrok nomor antar lembaga): '
                .get_class($e).' — '.$e->getMessage()
            );
        }

        $this->assertTrue($hasilB['success'], (string) ($hasilB['error'] ?? ''));
        $this->assertNotSame(
            $hasilA['jurnal']->nomor,
            $hasilB['jurnal']->nomor,
            'Nomor jurnal antar lembaga tidak boleh bentrok.'
        );

        // Nomor memuat kode tenant masing-masing — identitas tenant melekat
        // pada nomor, bukan hanya pada baris database.
        $this->assertStringContainsString(
            (string) $lembagaA->kode_penomoran_jurnal,
            $hasilA['jurnal']->nomor
        );
        $this->assertStringContainsString(
            (string) $lembagaB->kode_penomoran_jurnal,
            $hasilB['jurnal']->nomor
        );
    }

    // ─── TC-ACC-117: header seimbang tapi jumlah detail berbeda ───────────

    public function test_tc_acc_117_jurnal_header_seimbang_tetapi_jumlah_detail_berbeda_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        // Header hasil round(total) = 666,67 / 666,67 (seimbang),
        // jumlah detail = 666,68 / 666,68 (berbeda 0,01).
        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 333.335, 0),
                $this->detailBaris($this->coa('1105')->id, 333.335, 0),
                $this->detailBaris($this->coa('4101')->id, 0, 333.335),
                $this->detailBaris($this->coa('5101')->id, 0, 333.335),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji TC-ACC-117',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse(
            $result['success'],
            'Jurnal yang header-nya seimbang tetapi jumlah detail-nya berbeda harus ditolak.'
        );
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_tc_acc_117_is_balanced_jurnal_memeriksa_jumlah_detail(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $jurnalId = (string) Str::uuid();

        DB::table('jurnal_umum')->insert([
            'id' => $jurnalId,
            'nomor' => 'JU/2026/03/9001',
            'tanggal' => self::TANGGAL,
            'kategori_id' => null,
            'keterangan' => 'Jurnal rusak untuk uji isBalanced',
            'ref_type' => null,
            'ref_id' => null,
            'total_debit' => 1000.00,
            'total_kredit' => 1000.00,
            'path_lampiran' => null,
            'dibuat_oleh' => null,
            'lembaga_id' => session('lembaga_id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('jurnal_umum_detail')->insert([
            [
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnalId,
                'coa_id' => $this->coa('1101')->id,
                'debit' => 1000.00,
                'kredit' => 0,
                'keterangan' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnalId,
                'coa_id' => $this->coa('4101')->id,
                'debit' => 0,
                'kredit' => 900.00,
                'keterangan' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->findOrFail($jurnalId);

        $this->assertFalse(
            $jurnal->isBalanced(),
            'isBalanced() harus memverifikasi jumlah detail, bukan hanya header.'
        );
    }
}
