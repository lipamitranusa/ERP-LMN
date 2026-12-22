<?php

namespace Tests\Feature;

use App\Exceptions\PeriodeTutupException;
use App\Models\BuktiPembayaran;
use App\Models\Coa;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\PeriodeTutup;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\LaporanKeuanganService;
use App\Services\Keuangan\LedgerService;
use App\Services\Keuangan\PeriodeTutupService;
use App\Services\Keuangan\ReconciliationService;
use App\Services\Keuangan\SettlementJournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Remediation Batch A — regression test untuk setiap temuan yang diperbaiki.
 *
 * Cakupan:
 *   ACC-01  validasi COA lintas lembaga (fail-closed)
 *   ACC-03  presisi & pembulatan jurnal (header = jumlah detail)
 *   ACC-09  subledger piutang berstatus lunas
 *   ACC-10  saldo normal akun kredit pada Buku Besar
 *   ACC-11  kegagalan jurnal tidak dilaporkan sebagai transaksi berhasil
 *   ACC-14  duplikasi agregasi pada rekonsiliasi per Faskes
 *   ACC-26  detail jurnal hanya boleh satu sisi
 *   ACC-40  tutup buku diblokir bila ada pembayaran belum terjurnal
 *   ACC-42  identitas jurnal bermasalah ditampilkan saat cek tutup buku
 *   ACC-46  isBalanced() memeriksa jumlah detail
 *
 * Rujukan: QA/ACCOUNTING_BUGS.md dan QA/REMEDIATION_BATCH_A_REPORT.md.
 */
class RemediationBatchARegressionTest extends TestCase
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

    private function tutupPeriode(int $tahun, int $bulan): PeriodeTutup
    {
        // Idempotent: baris periode bisa sudah ada (dibuat otomatis
        // sebagai target kunci saat jurnal dicatat), jadi set statusnya
        // alih-alih insert baru.
        $rec = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', session('lembaga_id'))
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->first();

        if (! $rec) {
            $rec = new PeriodeTutup([
                'lembaga_id' => session('lembaga_id'),
                'tahun' => $tahun,
                'bulan' => $bulan,
            ]);
        }

        $rec->status = PeriodeTutup::STATUS_TERTUTUP;
        $rec->catatan = 'Uji periode tertutup';
        $rec->ditutup_oleh = self::USER_ID;
        $rec->ditutup_pada = '2026-04-01 10:00:00';
        $rec->save();

        return $rec;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // ACC-01 — validasi COA lintas lembaga
    // ═══════════════════════════════════════════════════════════════════════

    public function test_acc_01_jurnal_lintas_lembaga_ditolak(): void
    {
        $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $lembagaB = Lembaga::create(['id' => (string) Str::uuid(), 'nama' => 'Lembaga B']);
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

        $hasil = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 100_000, 0),
                $this->detailBaris($coaB->id, 0, 100_000),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji ACC-01 — lintas lembaga',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse($hasil['success'], 'Jurnal lintas lembaga harus ditolak.');
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_acc_01_jurnal_tidak_bisa_dibuat_tanpa_konteks_lembaga(): void
    {
        $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        session(['lembaga_id' => null]);

        $hasil = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 100_000, 0),
                $this->detailBaris($this->coa('4101')->id, 0, 100_000),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji ACC-01 — tanpa konteks lemma',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse($hasil['success'], 'Tanpa konteks lembaga jurnal harus ditolak.');
        $this->assertStringContainsString('lembaga', mb_strtolower((string) $hasil['error']));
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_acc_01_jalur_auto_juga_menolak_coa_lembaga_lain(): void
    {
        $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();

        $lembagaB = Lembaga::create(['id' => (string) Str::uuid(), 'nama' => 'Lembaga B']);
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

        $hasil = $this->accounting()->autoGenerateJurnal([
            'jenis' => 'bkm',
            'tanggal' => self::TANGGAL,
            'akun_kas_bank' => $kasB->id,
            'akun_counterpart' => $this->coa('4101')->id,
            'nominal' => 100_000,
            'keterangan' => 'Uji ACC-01 — jalur auto',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse($hasil['success'], 'Jalur auto-jurnal juga harus menolak COA lembaga lain.');
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    // ═══════════════════════════════════════════════════════════════════════
    // ACC-03 + ACC-46 — presisi, pembulatan, dan isBalanced()
    // ═══════════════════════════════════════════════════════════════════════

    public function test_acc_03_header_selalu_identik_dengan_jumlah_detail(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $jurnals = [];

        $jurnals[] = $this->buatJurnal([
            [$this->coa('1101')->id, 1_000_000, 0],
            [$this->coa('4101')->id, 0, 1_000_000],
        ]);

        $jurnals[] = $this->buatJurnal([
            [$this->coa('1101')->id, 333_333.33, 0],
            [$this->coa('1105')->id, 333_333.33, 0],
            [$this->coa('5101')->id, 333_333.34, 0],
            [$this->coa('4101')->id, 0, 1_000_000],
        ]);

        $jurnals[] = $this->buatJurnal([
            [$this->coa('1102')->id, 100, 0],
            [$this->coa('1101')->id, 0, 100],
        ]);

        foreach ($jurnals as $jurnal) {
            $baris = JurnalUmumDetail::where('jurnal_umum_id', $jurnal->id)->get();

            $this->assertEqualsWithDelta(
                (float) $baris->sum('debit'),
                (float) $jurnal->total_debit,
                0.0,
                'Total debit header harus identik dengan jumlah detail ('.$jurnal->nomor.').'
            );
            $this->assertEqualsWithDelta(
                (float) $baris->sum('kredit'),
                (float) $jurnal->total_kredit,
                0.0,
                'Total kredit header harus identik dengan jumlah detail ('.$jurnal->nomor.').'
            );
            $this->assertTrue($jurnal->isBalanced(), 'Jurnal '.$jurnal->nomor.' harus seimbang.');
        }
    }

    public function test_acc_46_is_balanced_menolak_header_yang_tidak_cocok_dengan_detail(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $jurnalId = (string) Str::uuid();

        DB::table('jurnal_umum')->insert([
            'id' => $jurnalId,
            'nomor' => 'JU/2026/03/9100',
            'tanggal' => self::TANGGAL,
            'kategori_id' => null,
            'keterangan' => 'Header seimbang, detail tidak',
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

        $this->assertFalse($jurnal->isBalanced(), 'isBalanced() harus memeriksa jumlah detail.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // ACC-26 — detail hanya satu sisi
    // ═══════════════════════════════════════════════════════════════════════

    public function test_acc_26_baris_detail_nol_nol_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 100_000, 0),
                $this->detailBaris($this->coa('4101')->id, 0, 100_000),
                $this->detailBaris($this->coa('5101')->id, 0, 0),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji ACC-26 — baris nol',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse($hasil['success'], 'Baris detail 0/0 harus ditolak.');
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_acc_26_baris_detail_debit_dan_kredit_sekali_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, 100_000, 100_000),
                $this->detailBaris($this->coa('4101')->id, 0, 100_000),
            ],
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji ACC-26 — baris ganda',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse($hasil['success'], 'Baris detail debit+kredit sekaligus harus ditolak.');
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    // ═══════════════════════════════════════════════════════════════════════
    // ACC-09 — subledger piutang berstatus lunas
    // ═══════════════════════════════════════════════════════════════════════

    public function test_acc_09_subledger_piutang_lunas_konsisten_dengan_gl(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        app(AccrualJournalService::class)
            ->recordPendapatanInvoice($invoice, self::USER_ID);

        $bukti = $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');
        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, self::USER_ID);

        $invoice->update(['status' => Invoice::STATUS_LUNAS]);
        app(LedgerService::class)->catatPiutangLunas($invoice->fresh());

        $entry = LedgerEntry::where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_PIUTANG_LUNAS)
            ->first();

        $this->assertNotNull($entry);
        $this->assertSame(
            LedgerEntry::STATUS_LUNAS,
            $entry->status_pembayaran,
            'Entri subledger piutang harus berstatus lunas.'
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            0.01,
            'Saldo GL piutang usaha harus nol setelah invoice lunas.'
        );
        $this->assertNotNull($bukti);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // ACC-10 — saldo normal akun kredit & konsistensi Buku Besar vs Neraca
    // ═══════════════════════════════════════════════════════════════════════

    public function test_acc_10_akun_kredit_normal_tidak_ditampilkan_sebagai_saldo_negatif(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $this->buatJurnal([
            [$this->coa('1101')->id, 2_925_000, 0],
            [$this->coa('4101')->id, 0, 2_925_000],
        ]);

        $daftar = collect($this->accounting()->bukuBesar([
            'coa_id' => $this->coa('4101')->id,
            'tahun' => 2026,
            'bulan' => 3,
        ]))->firstWhere('id', $this->coa('4101')->id);

        $this->assertNotNull($daftar);
        $this->assertGreaterThanOrEqual(0, (float) $daftar['saldo_akhir']);
        $this->assertEqualsWithDelta(2_925_000.0, (float) $daftar['saldo_akhir'], 0.01);
    }

    public function test_acc_10_daftar_dan_detail_buku_besar_punya_angka_sama(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $this->buatJurnal([
            [$this->coa('1101')->id, 2_925_000, 0],
            [$this->coa('4101')->id, 0, 2_925_000],
        ]);

        $filters = ['tahun' => 2026, 'bulan' => 3];

        foreach (['1101', '4101'] as $kode) {
            $coa = $this->coa($kode);

            $daftar = collect($this->accounting()->bukuBesar($filters + ['coa_id' => $coa->id]))
                ->firstWhere('id', $coa->id);
            $detail = $this->accounting()->bukuBesarDetail($coa->id, $filters);

            $this->assertEqualsWithDelta(
                (float) $detail['saldo_akhir'],
                (float) $daftar['saldo_akhir'],
                0.01,
                'Saldo akhir daftar dan detail buku besar harus sama ('.$kode.').'
            );
        }
    }

    public function test_acc_10_saldo_di_sisi_berlawanan_konsisten_antar_laporan(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        // Akun kas (debit-normal) berakhir dengan saldo kredit.
        $this->buatJurnal([
            [$this->coa('4101')->id, 1_000_000, 0],
            [$this->coa('1101')->id, 0, 1_000_000],
        ]);

        $filters = ['tahun' => 2026, 'bulan' => 3];
        $neraca = app(LaporanKeuanganService::class)->neracaSaldo($filters);
        $daftar = collect($this->accounting()->bukuBesar($filters))->keyBy('kode');

        $kas = collect($neraca['akun'])->firstWhere('kode', '1101');
        $this->assertNotNull($kas);

        $baris = $daftar->get('1101');
        $this->assertNotNull($baris);

        $this->assertEqualsWithDelta(
            (float) $kas['saldo_akhir_debit'] - (float) $kas['saldo_akhir_kredit'],
            (float) $baris['saldo_akhir'],
            0.01,
            'Saldo akun yang berada di sisi berlawanan harus sama antara neraca saldo dan buku besar.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // ACC-11 — kegagalan jurnal tidak dilaporkan sukses
    // ═══════════════════════════════════════════════════════════════════════

    public function test_acc_11_kegagalan_pembalikan_tidak_meninggalkan_invoice_superseded(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10', Invoice::STATUS_LUNAS);

        // Jurnal akrual dibuat saat periode masih terbuka.
        app(AccrualJournalService::class)
            ->recordPendapatanInvoice($invoice, self::USER_ID);

        // Setelah itu periode asal DAN periode berjalan ditutup — jurnal
        // pembalik tidak bisa dibuat di keduanya.
        $this->tutupPeriode(2026, 3);
        $this->tutupPeriode((int) now()->year, (int) now()->month);

        try {
            app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji ACC-11');
            $this->fail('Kegagalan jurnal pembalik harus dilaporkan ke pemanggil.');
        } catch (PeriodeTutupException $e) {
            $this->assertStringContainsString('sudah ditutup', $e->getMessage());
        }

        $this->assertSame(
            Invoice::STATUS_LUNAS,
            $invoice->fresh()->status,
            'Status invoice tidak boleh berubah menjadi superseded bila pembalikan jurnal gagal.'
        );
        $this->assertSame(
            0,
            LedgerEntry::where('invoice_id', $invoice->id)
                ->where('tipe', LedgerEntry::TIPE_PENYESUAIAN_PKS)
                ->count(),
            'Entri penyesuaian tidak boleh dibuat bila pembalikan jurnal gagal.'
        );
    }

    public function test_acc_11_jurnal_pembalik_berada_di_periode_asal(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        $accrual = app(AccrualJournalService::class);
        $accrual->recordPendapatanInvoice($invoice, self::USER_ID);

        app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji ACC-11 — periode asal');

        $pembalik = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_REVERSAL)
            ->first();

        $this->assertNotNull($pembalik, 'Jurnal pembalik pendapatan harus terbentuk.');
        $this->assertEquals(
            '2026-03-10',
            $pembalik->tanggal->toDateString(),
            'Jurnal pembalik harus bertanggal sama dengan jurnal akrual aslinya.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // ACC-14 — rekonsiliasi per Faskes tidak menghitung ganda
    // ═══════════════════════════════════════════════════════════════════════

    public function test_acc_14_rekonsiliasi_per_faskes_tidak_mengembang_antar_siklus(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $faskes = $this->makeFaskes();

        foreach (range(1, 2) as $i) {
            $siklus = $this->makeSiklus($faskes);
            $invoice = $this->makeInvoice($siklus, 1_000_000, '2026-03-10');

            LedgerEntry::create([
                'id' => (string) Str::uuid(),
                'siklus_id' => $siklus->id,
                'invoice_id' => $invoice->id,
                'tipe' => LedgerEntry::TIPE_PIUTANG_LUNAS,
                'nominal_bruto' => 1_000_000,
                'potongan_ppn' => 0,
                'potongan_pph' => 0,
                'nominal_neto' => 1_000_000,
                'created_at' => '2026-03-15 10:00:00',
            ]);

            $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 100_000, 5_000);
            $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR, 50_000, 2_500);
        }

        $rows = app(ReconciliationService::class)->perFaskes();

        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(2.0, (float) $rows[0]->jumlah_siklus, 0.0);
        $this->assertEqualsWithDelta(
            2_000_000.0,
            (float) $rows[0]->total_pemasukan,
            0.01,
            'Total pemasukan harus penjumlahan seluruh entri tanpa pengali.'
        );
        $this->assertEqualsWithDelta(
            200_000.0,
            (float) $rows[0]->total_honor_surveior,
            0.01,
            'Total honor surveior harus penjumlahan seluruh entri tanpa pengali.'
        );
        $this->assertEqualsWithDelta(
            100_000.0,
            (float) $rows[0]->total_honor_verifikator,
            0.01,
            'Total honor verifikator harus penjumlahan seluruh entri tanpa pengali.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // ACC-40 + ACC-42 — pemeriksaan kesiapan menutup buku
    // ═══════════════════════════════════════════════════════════════════════

    public function test_acc_40_pembayaran_diterima_tanpa_jurnal_memblokir_tutup_buku(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');

        $cek = app(PeriodeTutupService::class)->cek(2026, 3);

        $this->assertFalse($cek['siap_ditutup']);
        $this->assertTrue(
            collect($cek['blocker'])->contains(fn ($b) => str_contains(mb_strtolower($b), 'settlement')),
            'Blocker harus menyebut jurnal settlement yang belum dibuat. Blocker: '.implode(' | ', $cek['blocker'])
        );
    }

    public function test_acc_40_pembayaran_yang_sudah_terjurnal_tidak_memblokir(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');
        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, self::USER_ID);

        $cek = app(PeriodeTutupService::class)->cek(2026, 3);

        $this->assertFalse(
            collect($cek['blocker'])->contains(fn ($b) => str_contains(mb_strtolower($b), 'settlement')),
            'Pembayaran yang sudah punya jurnal settlement tidak boleh jadi blocker. Blocker: '.implode(' | ', $cek['blocker'])
        );
    }

    public function test_acc_42_blocker_menyebut_nomor_jurnal_yang_rusak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $jurnalId = (string) Str::uuid();

        DB::table('jurnal_umum')->insert([
            'id' => $jurnalId,
            'nomor' => 'JU/2026/03/9001',
            'tanggal' => self::TANGGAL,
            'kategori_id' => null,
            'keterangan' => 'Jurnal header seimbang, detail berbeda',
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
                'kredit' => 500.00,
                'keterangan' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $cek = app(PeriodeTutupService::class)->cek(2026, 3);

        $this->assertFalse($cek['siap_ditutup']);
        $this->assertTrue(
            collect($cek['blocker'])->contains(fn ($b) => str_contains($b, 'JU/2026/03/9001')),
            'Blocker harus menyebut nomor jurnal yang bermasalah. Blocker: '.implode(' | ', $cek['blocker'])
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Buat jurnal lewat service dan kembalikan modelnya.
     *
     * @param  array<int, array{0: string, 1: float, 2: float}>  $baris
     */
    private function buatJurnal(array $baris): JurnalUmum
    {
        $details = array_map(
            fn (array $b) => $this->detailBaris($b[0], $b[1], $b[2]),
            $baris
        );

        $hasil = $this->accounting()->createJurnal([
            'details' => $details,
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji regresi Batch A',
            'userId' => self::USER_ID,
        ]);

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        return $hasil['jurnal'];
    }
}
