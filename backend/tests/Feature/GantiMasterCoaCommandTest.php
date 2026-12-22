<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Faskes;
use App\Models\JenisFaskes;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Services\Keuangan\MasterCoaDaftar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Penggantian master akun lama → **Daftar Kode Akun LMN**.
 *
 * Yang diuji:
 *   - dry-run benar-benar tidak mengubah apa pun;
 *   - akun lama diganti, jurnal dialihkan, penunjuk lemma diarahkan;
 *   - pemetaan kontekstual (piutang/pendapatan per jenis faskes, utang
 *     honor per peran);
 *   - fail-closed: baris jurnal yang tak terpetakan membatalkan
 *     penggantian — akun lama tidak dihapus.
 */
class GantiMasterCoaCommandTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    public function test_dry_run_tidak_mengubah_data_apa_pun(): void
    {
        $this->makeLembaga();
        $bank = $this->makeCoa('1102', 'Bank BCA');
        $this->buatJurnal('JU/UJI/0001', null, null, [
            ['coa_id' => $bank->id, 'debit' => '100', 'kredit' => '0'],
        ]);

        $this->artisan('akuntansi:ganti-master-coa', [
            '--dry-run' => true,
            '--lembaga' => [session('lembaga_id')],
        ])->assertSuccessful();

        $this->assertSame(1, Coa::withoutGlobalScope('lembaga')->where('kode', '1102')->count());
        $this->assertSame(0, Coa::withoutGlobalScope('lembaga')->where('kode', '111')->count());
        $this->assertSame(
            $bank->id,
            DB::table('jurnal_umum_detail')->value('coa_id'),
            'Dry-run tidak boleh mengalihkan baris jurnal.',
        );
    }

    public function test_akun_lama_diganti_dan_jurnal_dialihkan(): void
    {
        $this->makeLembaga();
        $bank = $this->makeCoa('1102', 'Bank BCA');
        $perlengkapan = $this->makeCoa('1206', 'Peralatan Kantor');
        $jurnal = $this->buatJurnal('JU/UJI/0001', null, null, [
            ['coa_id' => $bank->id, 'debit' => '0', 'kredit' => '100'],
            ['coa_id' => $perlengkapan->id, 'debit' => '100', 'kredit' => '0'],
        ]);

        $lembagaId = session('lembaga_id');
        DB::table('lembaga')->where('id', $lembagaId)->update(['default_bank_coa_id' => $bank->id]);

        $this->artisan('akuntansi:ganti-master-coa', [
            '--lembaga' => [session('lembaga_id')],
        ])->assertSuccessful();

        // Akun baru lengkap untuk lemma tersebut.
        $this->assertSame(
            count(MasterCoaDaftar::akun()),
            Coa::withoutGlobalScope('lembaga')->where('lembaga_id', $lembagaId)->count(),
        );

        // Akun lama hilang.
        $this->assertSame(0, Coa::withoutGlobalScope('lembaga')->where('kode', '1102')->count());
        $this->assertSame(0, Coa::withoutGlobalScope('lembaga')->where('kode', '1206')->count());

        // Jurnal menunjuk akun baru.
        $kodeDetail = DB::table('jurnal_umum_detail as d')
            ->join('coa as c', 'c.id', '=', 'd.coa_id')
            ->where('d.jurnal_umum_id', $jurnal->id)
            ->orderBy('c.kode')
            ->pluck('c.kode')
            ->all();

        $this->assertSame(['111', '201'], $kodeDetail);

        // Penunjuk kas/bank lemma diarahkan ke akun baru.
        $pointer = DB::table('lembaga')->where('id', $lembagaId)->value('default_bank_coa_id');
        $kodePointer = Coa::withoutGlobalScope('lembaga')->where('id', $pointer)->value('kode');

        $this->assertSame('111', $kodePointer);
    }

    public function test_piutang_dan_pendapatan_dipetakan_per_jenis_faskes(): void
    {
        $this->makeLembaga();

        $jenis = JenisFaskes::create([
            'id' => 'jf-uji-klinik',
            'nama' => 'Klinik Pratama',
            'kode' => 'KLINIK-UJI',
            'status' => 'aktif',
        ]);

        $faskes = Faskes::create([
            'id' => (string) Str::uuid(),
            'nama' => 'Klinik Uji',
            'tipe_faskes' => 'Klinik',
            'jenis_faskes_id' => $jenis->id,
            'status' => 'Aktif',
        ]);

        $invoice = $this->makeInvoice($this->makeSiklus($faskes));

        $piutang = $this->makeCoa('1105', 'Piutang Usaha');
        $pendapatan = $this->makeCoa('4101', 'Pendapatan Survei');

        $jurnal = $this->buatJurnal('JU/UJI/0001', 'akrual_pendapatan_invoice', $invoice->id, [
            ['coa_id' => $piutang->id, 'debit' => '100', 'kredit' => '0'],
            ['coa_id' => $pendapatan->id, 'debit' => '0', 'kredit' => '100'],
        ]);

        $this->artisan('akuntansi:ganti-master-coa', [
            '--lembaga' => [session('lembaga_id')],
        ])->assertSuccessful();

        $kodeDetail = DB::table('jurnal_umum_detail as d')
            ->join('coa as c', 'c.id', '=', 'd.coa_id')
            ->where('d.jurnal_umum_id', $jurnal->id)
            ->orderBy('c.kode')
            ->pluck('c.kode')
            ->all();

        // Klinik → piutang 114 & pendapatan 602 (bukan 113 & 601).
        $this->assertSame(['114', '602'], $kodeDetail);
    }

    public function test_jurnal_yang_tidak_bisa_dipetakan_membatalkan_penggantian(): void
    {
        $this->makeLembaga();

        $piutang = $this->makeCoa('1105', 'Piutang Usaha');
        $this->buatJurnal('JU/UJI/0001', null, null, [
            ['coa_id' => $piutang->id, 'debit' => '100', 'kredit' => '0'],
        ]);

        $this->artisan('akuntansi:ganti-master-coa', [
            '--lembaga' => [session('lembaga_id')],
        ])->assertFailed();

        // Fail-closed: akun lama tetap ada, akun baru tidak dibuat.
        $this->assertSame(1, Coa::withoutGlobalScope('lembaga')->where('kode', '1105')->count());
        $this->assertSame(0, Coa::withoutGlobalScope('lembaga')->where('kode', '113')->count());
        $this->assertSame(
            $piutang->id,
            DB::table('jurnal_umum_detail')->value('coa_id'),
        );
    }

    /**
     * Buat jurnal + detail sederhana.
     *
     * @param  array<int, array{coa_id: string, debit: string, kredit: string}>  $baris
     */
    private function buatJurnal(string $nomor, ?string $refType, ?string $refId, array $baris): JurnalUmum
    {
        $jurnal = JurnalUmum::create([
            'nomor' => $nomor,
            'tanggal' => '2026-11-01',
            'keterangan' => 'Jurnal uji',
            'ref_type' => $refType,
            'ref_id' => $refId,
            'total_debit' => '100',
            'total_kredit' => '100',
            'lembaga_id' => session('lembaga_id'),
        ]);

        foreach ($baris as $b) {
            JurnalUmumDetail::create([
                'jurnal_umum_id' => $jurnal->id,
                'coa_id' => $b['coa_id'],
                'debit' => $b['debit'],
                'kredit' => $b['kredit'],
            ]);
        }

        return $jurnal;
    }
}
