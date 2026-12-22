<?php

namespace Tests\Feature;

use App\Models\BuktiPembayaran;
use App\Models\Coa;
use App\Models\HutangPajak;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\LaporanKeuanganService;
use App\Services\Keuangan\NeracaService;
use App\Services\Keuangan\PenutupanTahunService;
use App\Services\Keuangan\PeriodeTutupService;
use App\Services\Keuangan\ReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch 1 — invariant laporan akuntansi dan rekonsiliasi.
 *
 * Test case: TC-ACC-032, 033, 038, 039, 060, 065, 089, 090, 110, 113, 114.
 * Rujukan: QA/ACCOUNTING_TEST_CASES.md dan QA/ACCOUNTING_BUGS.md.
 */
class AccountingInvariantLaporanTest extends TestCase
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

    /**
     * Satu jurnal pendapatan (Dr Kas / Cr Pendapatan).
     */
    private function buatJurnalPendapatan(float $nominal = 1_000_000, string $tanggal = self::TANGGAL): JurnalUmum
    {
        $result = $this->accounting()->createJurnal([
            'details' => [
                $this->detailBaris($this->coa('1101')->id, $nominal, 0),
                $this->detailBaris($this->coa('4101')->id, 0, $nominal),
            ],
            'tanggal' => $tanggal,
            'keterangan' => 'Uji laporan',
            'userId' => self::USER_ID,
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));

        return $result['jurnal'];
    }

    // ─── TC-ACC-032, 033: daftar vs detail buku besar ──────────────────────

    public function test_tc_acc_032_saldo_akhir_daftar_buku_besar_sama_dengan_detail_buku_besar(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();
        $this->buatJurnalPendapatan(2_925_000);

        $pendapatan = $this->coa('4101');
        $filters = ['tahun' => 2026, 'bulan' => 3];

        $daftar = collect($this->accounting()->bukuBesar($filters + ['coa_id' => $pendapatan->id]))
            ->firstWhere('id', $pendapatan->id);
        $detail = $this->accounting()->bukuBesarDetail($pendapatan->id, $filters);

        $this->assertNotNull($daftar);
        $this->assertNotNull($detail);
        $this->assertEqualsWithDelta(
            (float) $detail['saldo_akhir'],
            (float) $daftar['saldo_akhir'],
            0.01,
            'Saldo akhir pada daftar buku besar harus sama dengan detail buku besar.'
        );
    }

    public function test_tc_acc_033_akun_kredit_normal_tidak_ditampilkan_sebagai_saldo_negatif(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();
        $this->buatJurnalPendapatan(2_925_000);

        $pendapatan = $this->coa('4101');
        $daftar = collect($this->accounting()->bukuBesar([
            'coa_id' => $pendapatan->id,
            'tahun' => 2026,
            'bulan' => 3,
        ]))->firstWhere('id', $pendapatan->id);

        $this->assertNotNull($daftar);
        $this->assertGreaterThanOrEqual(
            0,
            (float) $daftar['saldo_akhir'],
            'Saldo akun kredit-normal tidak boleh tampil negatif.'
        );
        $this->assertEqualsWithDelta(
            2_925_000.0,
            (float) $daftar['saldo_akhir'],
            0.01,
            'Akun kredit-normal harus menampilkan saldo pada sisi kredit (2.925.000).'
        );
    }

    // ─── TC-ACC-038, 039: trial balance ────────────────────────────────────

    public function test_tc_acc_038_neraca_saldo_dalam_keadaan_seimbang(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();
        $this->buatJurnalPendapatan();

        $neraca = app(LaporanKeuanganService::class)->neracaSaldo(['tahun' => 2026, 'bulan' => 3]);

        $this->assertEqualsWithDelta(0.0, (float) $neraca['selisih'], 0.01);
        $this->assertTrue($neraca['seimbang'], 'Neraca saldo harus seimbang.');
        $this->assertEqualsWithDelta(
            (float) $neraca['total']['mutasi_debit'],
            (float) $neraca['total']['mutasi_kredit'],
            0.01,
            'Total mutasi debit harus sama dengan total mutasi kredit.'
        );
    }

    public function test_tc_acc_039_saldo_per_akun_neraca_saldo_sama_dengan_buku_besar(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();
        $this->buatJurnalPendapatan(2_925_000);

        $filters = ['tahun' => 2026, 'bulan' => 3];
        $neraca = app(LaporanKeuanganService::class)->neracaSaldo($filters);
        $daftar = $this->accounting()->bukuBesar($filters);

        $daftarPerKode = collect($daftar)->keyBy('kode');

        $this->assertNotEmpty($neraca['akun']);

        foreach ($neraca['akun'] as $akun) {
            $baris = $daftarPerKode->get($akun['kode']);
            $this->assertNotNull($baris, 'Akun '.$akun['kode'].' tidak ada di buku besar.');

            // Neraca saldo menampilkan sisi debit dan sisi kredit sebagai
            // magnitudo positif (gross signed). Buku besar menampilkan
            // saldo pada sisi normal akun. Keduanya dibandingkan pada
            // sisi normal yang sama.
            $debit = (float) $akun['saldo_akhir_debit'];
            $kredit = (float) $akun['saldo_akhir_kredit'];
            $saldoNeraca = $baris['kelompok'] === Coa::KELOMPOK_KREDIT
                ? $kredit - $debit
                : $debit - $kredit;

            $this->assertEqualsWithDelta(
                $saldoNeraca,
                (float) $baris['saldo_akhir'],
                0.01,
                'Saldo akun '.$akun['kode'].' di neraca saldo harus sama dengan buku besar.'
            );

            $this->assertEqualsWithDelta(
                (float) $akun['mutasi_debit'],
                (float) $baris['mutasi_debit'],
                0.01,
                'Mutasi debit akun '.$akun['kode'].' harus sama antara neraca saldo dan buku besar.'
            );
        }
    }

    // ─── TC-ACC-060: GL utang pajak vs subledger hutang_pajak ─────────────

    /**
     * ACC-07 — GL dan subledger harus cocok pada event yang sama.
     *
     * Catatan perubahan fixture (Batch C.3A, C3A-11):
     *
     *   Fixture lama menyisipkan satu baris `hutang_pajak` secara manual
     *   (50.000) tanpa event pengakuan apa pun — tanpa jurnal akrual dan
     *   tanpa siklus pembayaran honor. Baris seperti itu persis gigih
     *   ACC-07: kewajiban ada di subledger tapi tidak pernah diakui di GL,
     *   sehingga Kewajiban GL tidak bisa disetor lewat aplikasi.
     *
     *   Setelah perbaikan (kewajiban PPh 21 lahir pada event akrual yang
     *   sama dengan pengakuan GL), keadaan itu tidak lagi bisa dihasilkan
     *   oleh jalur pencatatan yang benar. Mempertahankan sisipan manual
     *   tersebut berarti memaksa keadaan yang justru harus dihindari.
     *   Jadi sisipan manualnya dihapus, sementara **assertion dan tujuan
     *   tes tidak berubah**: saldo GL 2102 tetap harus sama dengan total
     *   `hutang_pajak` yang belum dibayar.
     *
     *   Cakupan equivalent yang hilang — skenario "hanya honor pertama
     *   yang masuk siklus pembayaran" — dipindahkan ke
     *   `tests/Feature/TaxRecognitionIntegrityTest.php`
     *   (test_kewajiban_pph21_yang_lahir_saat_akrual_disambungkan_ke_pembayaran).
     *
     *   Tes ini tetap gagal pada kode sebelum perbaikan (GL 100.000 vs
     *   subledger 0), jadi bug-nya masih tereproduksi.
     */
    public function test_tc_acc_060_saldo_gl_utang_pajak_sama_dengan_subledger_pajak_belum_dibayar(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $accrual = app(AccrualJournalService::class);

        // Dua honor terakru, masing-masing dengan PPh 21 50.000.
        $entry1 = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        $entry2 = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 2_000_000, 50_000);

        $accrual->recordBebanHonor($entry1, self::USER_ID);
        $accrual->recordBebanHonor($entry2, self::USER_ID);

        $glUtangPajak = $this->glSaldoNormal($this->coa('2102')->id);
        $subledger = (float) DB::table('hutang_pajak')
            ->where('status', HutangPajak::STATUS_BELUM_DIBAYAR)
            ->sum('jumlah_pajak');

        $this->assertEqualsWithDelta(
            $subledger,
            $glUtangPajak,
            0.01,
            'Saldo GL 2102 harus sama dengan total hutang_pajak yang belum dibayar.'
        );
    }

    // ─── TC-ACC-065: saldo kas/bank dasbor vs buku besar ────────────────────

    public function test_tc_acc_065_saldo_kas_bank_dasbor_sama_dengan_buku_besar(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();
        $this->buatJurnalPendapatan(1_500_000);

        $dasbor = $this->accounting()->dashboard(['tahun' => 2026, 'bulan' => 3]);

        $ekspeksi = 0.0;
        foreach (['1101', '1102'] as $kode) {
            $ekspeksi += $this->glSaldoNormal($this->coa($kode)->id);
        }

        $this->assertEqualsWithDelta(
            $ekspeksi,
            (float) $dasbor['ringkasan']['saldo_kas_bank'],
            0.01,
            'Saldo kas/bank pada dasbor harus sama dengan buku besar.'
        );
    }

    // ─── TC-ACC-089: laporan neraca (posisi keuangan) ─────────────────────

    /**
     * ACC-18 / TC-ACC-089 — aplikasi menyediakan laporan neraca.
     *
     * **Perubahan kontrak (Batch FR, FR-02, disetujui Product Owner).**
     *
     * Kontrak lama hanya memeriksa keberadaan route yang mengandung
     * "neraca" — tidak ada laporan yang benar-benar dihitung, sehingga
     * ACC-18 bisa lolos tanpa implementasi apa pun. Kontrak lama tetap
     * dipertahankan sebagai salah satu assertion, dan di atasnya
     * ditambahkan invariant substantif:
     *
     *   - endpoint `GET /api/keuangan/laporan/neraca` benar-benar
     *     menghasilkan laporan;
     *   - aset = kewajiban + ekuitas (selisih nol) untuk buku besar yang
     *     seimbang;
     *   - laporan menyatakan dirinya lengkap;
     *   - hasil tahun berjalan tidak dihitung dua kali.
     *
     * Rujukan: QA/PROMPT_BATCH_FR.md FR-02, QA/ACCOUNTING_BUGS.md ACC-18.
     */
    public function test_tc_acc_089_aplikasi_menyediakan_laporan_neraca(): void
    {
        $paths = collect(app('router')->getRoutes()->getRoutes())
            ->map(fn ($route) => $route->uri())
            ->all();

        $adaNeraca = collect($paths)->contains(
            fn ($uri) => str_contains($uri, 'neraca') && ! str_contains($uri, 'neraca-saldo')
        );

        $this->assertTrue(
            $adaNeraca,
            'Aplikasi harus menyediakan laporan neraca (aktiva = kewajiban + modal). '
            .'Endpoint keuangan yang ada: '.implode(', ', collect($paths)->filter(
                fn ($uri) => str_contains($uri, 'laporan') || str_contains($uri, 'akuntansi')
            )->values()->all()).
            ' Rujukan: QA/ACCOUNTING_BUGS.md ACC-18.'
        );

        // ── Invariant substantif: neraca harus benar-benar dihitung. ─────────
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();
        $this->buatJurnalPendapatan(2_925_000);

        $neraca = app(NeracaService::class)->neraca(['tanggal' => '2026-03-31']);

        $this->assertEqualsWithDelta(
            2_925_000,
            (float) $neraca['total_aset'],
            0.01,
            'Aset neraca harus sama dengan kas yang masuk.'
        );
        $this->assertEqualsWithDelta(
            0,
            (float) $neraca['total_kewajiban'],
            0.01,
            'Tidak ada kewajiban pada skenario ini.'
        );
        $this->assertEqualsWithDelta(
            2_925_000,
            (float) $neraca['total_ekuitas'],
            0.01,
            'Ekuitas harus sama dengan laba tahun berjalan.'
        );
        $this->assertEqualsWithDelta(
            0,
            (float) $neraca['selisih'],
            0.01,
            'Aset harus sama dengan kewajiban + ekuitas.'
        );
        $this->assertTrue($neraca['lengkap'], 'Laporan harus dinyatakan lengkap.');
        $this->assertSame([], $neraca['akun_tidak_terpetakan']);
        $this->assertEqualsWithDelta(
            2_925_000,
            (float) $neraca['ekuitas']['laba_rugi_berjalan'],
            0.01,
            'Laba tahun berjalan harus dihitung satu kali saja.'
        );
    }

    // ─── TC-ACC-090: jurnal penutup ────────────────────────────────────────

    /**
     * **Perubahan kontrak (disetujui Product Owner, Batch FR FR-05):**
     * penutupan bulanan dan tahunan adalah dua operasi berbeda. Penutupan
     * bulanan hanya mengunci periode; jurnal penutup dibuat saat penutupan
     * **tahunan**, yang memindahkan saldo akun nominal ke akun modal yang
     * dipetakan pemanggil. Test case ini karena itu menguji dua hal:
     * penutupan bulanan tidak membuat jurnal, dan penutupan tahunan
     * memindahkan hasil ke ekuitas.
     *
     * Rujukan: QA/PROMPT_BATCH_FR.md FR-05, QA/ACCOUNTING_BUGS.md ACC-19.
     */
    public function test_tc_acc_090_tutup_periode_membuat_jurnal_penutup(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();
        $this->makeCoa('3102', 'Laba Ditahan', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);

        $this->buatJurnalPendapatan(1_000_000, '2025-11-10');

        // ── Penutupan bulanan: hanya mengunci periode ──────────────────
        $periodeTutup = app(PeriodeTutupService::class);
        $hasil = $periodeTutup->tutup(2025, 11, self::USER_ID, 'Uji TC-ACC-090');

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $this->assertFalse(
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', PenutupanTahunService::REF_JURNAL_PENUTUP)
                ->exists(),
            'Penutupan bulanan hanya mengunci periode; jurnal penutup dibuat saat penutupan tahunan.'
        );

        // ── Penutupan tahunan: memindahkan hasil ke ekuitas ──────────────
        $tutupTahun = app(PenutupanTahunService::class)->tutupTahun([
            'tahun' => 2025,
            'periode_awal' => '2025-11-01',
            'periode_akhir' => '2025-12-31',
            'tanggal' => '2025-12-31',
            'userId' => self::USER_ID,
            'pemetaan_ekuitas' => [$this->coa('3102')->id => 1_000_000],
        ]);

        $this->assertTrue($tutupTahun['success'], (string) ($tutupTahun['error'] ?? ''));

        $saldoPendapatan = $this->glSaldoNormal($this->coa('4101')->id);

        $this->assertEqualsWithDelta(
            0.0,
            $saldoPendapatan,
            0.01,
            'Jurnal penutup harus memindahkan saldo akun laba rugi ke laba ditahan / modal.'
        );

        $adaJurnalPenutup = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', PenutupanTahunService::REF_JURNAL_PENUTUP)
            ->exists();

        $this->assertTrue(
            $adaJurnalPenutup,
            'Penutupan tahun buku harus membuat jurnal penutup. Rujukan: QA/ACCOUNTING_BUGS.md ACC-19.'
        );

        // Hasil sebelum tutup harus sama dengan yang dipindahkan ke ekuitas.
        $this->assertEqualsWithDelta(
            1_000_000.0,
            $this->glSaldoNormal($this->coa('3102')->id),
            0.01,
            'Nilai yang masuk ke ekuitas harus sama dengan hasil tahun buku.'
        );
    }

    // ─── TC-ACC-110: rekonsiliasi per faskes (join kartesial) ──────────────

    public function test_tc_acc_110_rekonsiliasi_per_faskes_tidak_menghitung_ganda_pemasukan(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 2_000_000, '2026-03-10');

        // Dua entri pemasukan (piutang lunas) 1.000.000 masing-masing.
        foreach (range(1, 2) as $i) {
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
        }

        // Tiga entri honor surveior — ikut menggandakan baris hasil join.
        foreach (range(1, 3) as $i) {
            $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 100_000, 5_000);
        }

        $rows = app(ReconciliationService::class)->perFaskes();

        $this->assertCount(1, $rows);

        $this->assertEqualsWithDelta(
            2_000_000.0,
            (float) $rows[0]->total_pemasukan,
            0.01,
            'Total pemasukan harus dihitung satu kali per entri — join kartesial membuat nilai terinflasi.'
        );
        $this->assertEqualsWithDelta(
            300_000.0,
            (float) $rows[0]->total_honor_surveior,
            0.01,
            'Total honor harus dihitung satu kali per entri.'
        );
    }

    // ─── TC-ACC-113: cek tutup buku vs kas masuk belum terjurnal ────────────

    public function test_tc_acc_113_cek_tutup_buku_menolak_bukti_pembayaran_yang_belum_terjurnal(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        // Bukti diterima, tapi jurnal settlement belum pernah dibuat.
        $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');

        // Jurnal lain yang seimbang supaya trial balance tidak jadi blocker.
        $this->buatJurnalPendapatan(1_000_000);

        $cek = app(PeriodeTutupService::class)->cek(2026, 3);

        $this->assertFalse(
            $cek['siap_ditutup'],
            'Bukti pembayaran diterima tanpa jurnal settlement harus menjadi blocker saat cek tutup buku.'
        );
    }

    // ─── TC-ACC-114: cek tutup buku vs jurnal header ≠ jumlah detail ───────

    private function insertJurnalRusak(): void
    {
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
                'kredit' => 900.00,
                'keterangan' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function test_tc_acc_114_jurnal_rusak_menghasilkan_blocker_saat_cek_tutup_buku(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();
        $this->insertJurnalRusak();

        $cek = app(PeriodeTutupService::class)->cek(2026, 3);

        $this->assertFalse(
            $cek['siap_ditutup'],
            'Periode dengan jurnal tidak seimbang harus diblokir saat cek tutup buku.'
        );
        $this->assertNotEmpty($cek['blocker']);
    }

    public function test_tc_acc_114_jurnal_tidak_balanced_teridentifikasi_spesifik_saat_cek_tutup_buku(): void
    {
        $this->makeLembaga();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();
        $this->insertJurnalRusak();

        $cek = app(PeriodeTutupService::class)->cek(2026, 3);

        $menyebutJurnal = collect($cek['blocker'])->contains(
            fn ($blokir) => str_contains(mb_strtolower($blokir), 'jurnal')
        );

        $this->assertTrue(
            $menyebutJurnal,
            'Cek tutup buku harus menandai jurnal yang jumlah detail-nya tidak cocok dengan header. '
            .'Blocker yang muncul: '.implode(' | ', $cek['blocker']).
            ' Rujukan: QA/ACCOUNTING_BUGS.md ACC-42.'
        );
    }
}
