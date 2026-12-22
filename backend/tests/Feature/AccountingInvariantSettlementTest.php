<?php

namespace Tests\Feature;

use App\Exceptions\PeriodeTutupException;
use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\Coa;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\HutangPajak;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Models\PeriodeTutup;
use App\Models\Role;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\ApHonorService;
use App\Services\Keuangan\LedgerService;
use App\Services\Keuangan\SettlementJournalService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch 1 — invariant jalur settlement (kas masuk / kas keluar) dan akrual.
 *
 * Test case: TC-ACC-043, 046, 047, 048, 049, 051, 056, 057, 058, 096, 097, 098.
 * Rujukan: QA/ACCOUNTING_TEST_CASES.md dan QA/ACCOUNTING_BUGS.md.
 */
class AccountingInvariantSettlementTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }

    private function settlement(): SettlementJournalService
    {
        return app(SettlementJournalService::class);
    }

    private function accrual(): AccrualJournalService
    {
        return app(AccrualJournalService::class);
    }

    private function tutupPeriode(int $tahun = 2026, int $bulan = 3): PeriodeTutup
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

    /**
     * Akun pengguna dummy — diperlukan oleh tabel yang ber-FK ke akun_pengguna.
     *
     * Di-insert lewat query builder karena kolom `id` tidak ada di
     * $fillable AkunPengguna (Eloquent akan membuat UUID sendiri).
     */
    private function buatAkunPengguna(): void
    {
        $role = Role::firstOrCreate(
            ['nama_role' => 'Uji Invariant'],
            ['id' => (string) Str::uuid(), 'is_default' => false]
        );

        DB::table('akun_pengguna')->insert([
            'id' => self::USER_ID,
            'role_id' => $role->id,
            'nama' => 'Uji Invariant',
            'username' => 'uji.invariant',
            'email' => 'uji.invariant@example.com',
            'password_hash' => bcrypt('password'),
            'status_akun' => 'Aktif',
            'failed_login_attempts' => 0,
            'lembaga_id' => session('lembaga_id'),
            'created_at' => now(),
        ]);
    }

    /**
     * Pembayaran honor yang sudah disetujui.
     */
    private function buatPembayaranHonor(LedgerEntry $entry, float $nominal): PembayaranHonor
    {
        $pembayaran = PembayaranHonor::create([
            'id' => (string) Str::uuid(),
            'nomor_pembayaran' => 'BYR/2026/03/'.Str::upper(Str::random(4)),
            'tanggal_pembayaran' => '2026-03-15',
            'metode' => PembayaranHonor::METODE_TRANSFER,
            'bank_pengirim' => 'BCA',
            'nomor_rekening_tujuan' => '1234567890',
            'atas_nama' => 'Lembaga Uji Invariant',
            'total_nominal' => $nominal,
            'status' => PembayaranHonor::STATUS_DISETUJUI,
            'dibuat_oleh' => self::USER_ID,
            'disetujui_oleh' => self::USER_ID,
            'tanggal_disetujui' => '2026-03-15 10:00:00',
        ]);

        PembayaranHonorDetail::create([
            'id' => (string) Str::uuid(),
            'pembayaran_honor_id' => $pembayaran->id,
            'ledger_entry_id' => $entry->id,
            'nominal_dibayar' => $nominal,
        ]);

        return $pembayaran;
    }

    // ─── TC-ACC-043: jurnal akrual pendapatan ──────────────────────────────

    public function test_tc_acc_043_invoice_terbit_membuat_jurnal_akrual_pendapatan(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        $jurnal = $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);

        $this->assertNotNull($jurnal, 'Jurnal akrual pendapatan harus terbentuk.');
        $this->assertSame('2026-03-10', $jurnal->tanggal->toDateString());

        $baris = $jurnal->details()->get();

        $piutang = $baris->firstWhere('coa_id', $this->coa('1105')->id);
        $pendapatan = $baris->firstWhere('coa_id', $this->coa('4101')->id);

        $this->assertNotNull($piutang);
        $this->assertNotNull($pendapatan);
        $this->assertEqualsWithDelta(5_000_000.0, (float) $piutang->debit, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $piutang->kredit, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $pendapatan->debit, 0.01);
        $this->assertEqualsWithDelta(5_000_000.0, (float) $pendapatan->kredit, 0.01);
    }

    // ─── TC-ACC-046, 047, 048: jurnal bank masuk ───────────────────────────

    public function test_tc_acc_046_jurnal_bank_masuk_bernomor_tanggal_verifikasi_bukti(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');
        $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');

        $hasil = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

        $this->assertCount(1, $hasil['created'], (string) json_encode($hasil['errors']));
        $jurnal = $hasil['created'][0];

        $this->assertSame('2026-03-20', $jurnal->tanggal->toDateString());

        $baris = $jurnal->details()->get();
        $bank = $baris->firstWhere('coa_id', $this->coa('1102')->id);
        $piutang = $baris->firstWhere('coa_id', $this->coa('1105')->id);

        $this->assertNotNull($bank);
        $this->assertNotNull($piutang);
        $this->assertEqualsWithDelta(5_000_000.0, (float) $bank->debit, 0.01);
        $this->assertEqualsWithDelta(5_000_000.0, (float) $piutang->kredit, 0.01);
    }

    public function test_tc_acc_047_jurnal_bank_masuk_berulang_tidak_menghasilkan_jurnal_duplikat(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');
        $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');

        for ($i = 0; $i < 5; $i++) {
            $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);
        }

        $this->assertSame(
            1,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Lima kali klik "Buat Jurnal Bank Masuk" harus menghasilkan satu jurnal.'
        );
    }

    public function test_tc_acc_048_database_menolak_jurnal_duplikat_untuk_ref_yang_sama(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');
        $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');

        $hasil = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);
        $jurnal = $hasil['created'][0];

        $indexes = Schema::getIndexes('jurnal_umum');
        $unikRef = collect($indexes)->contains(
            fn ($index) => $index['unique'] === true
                && $index['columns'] === ['ref_type', 'ref_id']
        );

        $this->assertTrue(
            $unikRef,
            'Database harus punya unique index pada (ref_type, ref_id) agar dua request paralel tidak membuat jurnal ganda.'
        );

        $this->expectException(QueryException::class);

        DB::table('jurnal_umum')->insert([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/2026/03/9999',
            'tanggal' => '2026-03-20',
            'kategori_id' => null,
            'keterangan' => 'Duplikat yang harus ditolak',
            'ref_type' => $jurnal->ref_type,
            'ref_id' => $jurnal->ref_id,
            'total_debit' => 5000000,
            'total_kredit' => 5000000,
            'path_lampiran' => null,
            'dibuat_oleh' => null,
            'lembaga_id' => session('lembaga_id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ─── TC-ACC-049: subledger piutang vs GL 1105 ──────────────────────────

    public function test_tc_acc_049_subledger_piutang_menandai_piutang_sudah_lunas(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);
        $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');
        $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

        $invoice->update(['status' => Invoice::STATUS_LUNAS]);
        app(LedgerService::class)->catatPiutangLunas($invoice->fresh());

        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            0.01,
            'Saldo GL piutang usaha harus nol setelah invoice lunas.'
        );

        $entry = LedgerEntry::where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_PIUTANG_LUNAS)
            ->first();

        $this->assertNotNull($entry, 'Entri subledger piutang_lunas harus ada.');
        $this->assertSame(
            LedgerEntry::STATUS_LUNAS,
            $entry->status_pembayaran,
            'Entri piutang_lunas harus berstatus lunas — kalau tidak, subledger piutang terlihat masih menunggak.'
        );
    }

    // ─── TC-ACC-051: invoice superseded setelah dibayar ────────────────────

    public function test_tc_acc_051_invoice_superseded_setelah_dibayar_tidak_membuat_saldo_piutang_negatif(): void
    {
        $lembaga = $this->makeLembaga();
        $this->makeStandardCoa();
        $kewajiban = $this->makeKewajibanKreditPelanggan($lembaga);

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);
        $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');
        $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            0.01,
            'Sebelum supersede, piutang usaha harus nol.'
        );

        $hasilSupersede = app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'PKS direvisi');

        $this->assertNotNull(
            $hasilSupersede['customer_credit_mutation'] ?? null,
            'Pembatalan invoice yang sudah dibayar harus menghasilkan mutasi kewajiban kredit pelanggan.'
        );

        $this->assertGreaterThanOrEqual(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            'Saldo piutang usaha tidak boleh menjadi negatif setelah invoice superseded.'
        );

        // Kas tidak boleh disentuh oleh pembatalan — uang pelanggan sudah
        // masuk dan tetap masuk.
        $this->assertEqualsWithDelta(
            5_000_000.0,
            $this->glNetto($this->coa('1102')->id),
            0.01,
            'Pembatalan invoice tidak boleh mengubah saldo kas.'
        );

        // Pendapatan yang pernah diakui harus kembali nol.
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('4101')->id),
            0.01,
            'Pendapatan invoice yang dibatalkan tidak boleh tetap recognized.'
        );

        // Dana pelanggan dipindahkan ke akun kewajiban — bukan dipotong
        // paksa dari piutang.
        $this->assertEqualsWithDelta(
            5_000_000.0,
            $this->glSaldoNormal($kewajiban->id),
            0.01,
            'Kewajiban kredit pelanggan harus sebesar kas yang benar-benar diterima.'
        );

        // Subledger customer credit harus cocok dengan jurnal kewajibannya.
        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->first();

        $this->assertNotNull(
            $mutasi,
            'Harus ada mutasi kewajiban kredit pelanggan untuk invoice yang dibayar lalu dibatalkan.'
        );
        $this->assertEqualsWithDelta(5_000_000.0, (float) $mutasi->nominal, 0.01);
        $this->assertSame('terima', $mutasi->tipe);
        $this->assertSame('tambah', $mutasi->arah);

        $header = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('faskes_id', $siklus->faskes_id)
            ->first();

        $this->assertNotNull($header, 'Harus ada header saldo kewajiban kredit pelanggan.');
        $this->assertEqualsWithDelta(5_000_000.0, (float) $header->saldo, 0.01);
        $this->assertEqualsWithDelta(
            0.0,
            $this->glNetto($this->coa('1105')->id),
            0.01,
            'Pembalikan pendapatan harus sesuai kas yang diterima, sehingga piutang kembali nol.'
        );
    }

    // ─── TC-ACC-056, 057, 058: jalur honor ─────────────────────────────────

    public function test_tc_acc_056_honor_terakru_membuat_jurnal_beban(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        // Akun aktor wajib ada: sejak M-16, `hutang_pajak.dibuat_oleh`
        // punya FK ke `akun_pengguna`.
        $this->buatAkunPengguna();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        $jurnal = $this->accrual()->recordBebanHonor($entry, self::USER_ID);

        $this->assertNotNull($jurnal, 'Jurnal akrual beban honor harus terbentuk.');
        $baris = $jurnal->details()->get();

        $beban = $baris->firstWhere('coa_id', $this->coa('5101')->id);
        $utangHonor = $baris->firstWhere('coa_id', $this->coa('2107')->id);
        $utangPph = $baris->firstWhere('coa_id', $this->coa('2102')->id);

        $this->assertNotNull($beban);
        $this->assertNotNull($utangHonor);
        $this->assertNotNull($utangPph);
        $this->assertEqualsWithDelta(1_000_000.0, (float) $beban->debit, 0.01);
        $this->assertEqualsWithDelta(950_000.0, (float) $utangHonor->kredit, 0.01);
        $this->assertEqualsWithDelta(50_000.0, (float) $utangPph->kredit, 0.01);
    }

    public function test_tc_acc_057_settlement_honor_membuat_jurnal_bank_keluar_sebesar_neto(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $this->buatAkunPengguna();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        $this->accrual()->recordBebanHonor($entry, self::USER_ID);

        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);

        $jurnal = $this->settlement()->recordApHonorSettlement($pembayaran, null, self::USER_ID);

        $this->assertNotNull($jurnal, 'Jurnal bank keluar honor harus terbentuk.');
        $baris = $jurnal->details()->get();

        $utangHonor = $baris->firstWhere('coa_id', $this->coa('2107')->id);
        $bank = $baris->firstWhere('coa_id', $this->coa('1102')->id);

        $this->assertNotNull($utangHonor);
        $this->assertNotNull($bank);
        $this->assertEqualsWithDelta(950_000.0, (float) $utangHonor->debit, 0.01);
        $this->assertEqualsWithDelta(950_000.0, (float) $bank->kredit, 0.01);
    }

    /**
     * TC-ACC-058 — pembatalan pembayaran honor mengembalikan konsistensi
     * buku besar.
     *
     * Batch C.4: skenario yang diuji adalah pembatalan REQUEST pembayaran
     * (entitlement honor tetap sah). Pembatalan tidak menyentuh akrual:
     * beban honor, utang honor, dan kewajiban PPh 21 tetap tercatat, dan
     * tidak ada pergerakan kas. Skenario "pembayaran sudah punya jurnal
     * settlement" ditutup (fail-closed) dan diuji terpisah.
     *
     * Dibanding versi lama, test ini sekarang memeriksa akun beban (5101)
     * dan pajak (2102) juga, bukan hanya utang honor —yrus ACC-06 yang
     * Initially lolos karena akun beban dan pajak tidak pernah diperiksa.
     */
    public function test_tc_acc_058_pembatalan_pembayaran_honor_mengembalikan_konsistensi_buku_besar(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $this->buatAkunPengguna();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        $this->accrual()->recordBebanHonor($entry, self::USER_ID);

        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);

        $hasil = app(ApHonorService::class)
            ->cancelPayment($pembayaran->id, self::USER_ID, 'Uji TC-ACC-058');

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        // Honour sudah kembali "belum_dibayar" → utang honor harus sesuai
        // dengan nilai neto ledger entry yang belum dibayar.
        $entry->refresh();
        $this->assertSame(LedgerEntry::STATUS_BELUM_DIBAYAR, $entry->status_pembayaran);

        $this->assertEqualsWithDelta(
            950_000.0,
            $this->glSaldoNormal($this->coa('2107')->id),
            0.01,
            'Saldo utang honor harus kembali sesuai ledger entry yang belum dibayar.'
        );

        // Entitlement masih sah → beban honor TIDAK boleh dibalik oleh
        // pembatalan request pembayaran.
        $this->assertEqualsWithDelta(
            1_000_000.0,
            $this->glSaldoNormal($this->coa('5101')->id),
            0.01,
            'Beban honor harus tetap tercatat karena entitlement honor masih sah.'
        );

        // Kewajiban PPh 21 juga tetap tercatat, dan subledger-nya utuh.
        $this->assertEqualsWithDelta(
            50_000.0,
            $this->glSaldoNormal($this->coa('2102')->id),
            0.01,
            'Kewajiban PPh 21 harus tetap tercatat karena entitlement honor masih sah.'
        );

        $this->assertSame(
            1,
            HutangPajak::withoutGlobalScope('lembaga')
                ->where('ledger_entry_id', $entry->id)
                ->count(),
            'Subledger kewajiban PPh 21 tidak boleh hilang saat request pembayaran dibatalkan.'
        );

        // Tidak ada pergerakan kas dan tidak ada pembalikan akrual.
        $this->assertEqualsWithDelta(
            0.0,
            $this->glSaldoNormal($this->coa('1102')->id),
            0.01,
            'Pembatalan request pembayaran tidak boleh menyentuh kas/bank.'
        );

        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->where('ref_id', $entry->id)
                ->count(),
            'Pembatalan request pembayaran tidak boleh membalik jurnal akrual honor.'
        );

        // Setiap jurnal yang tersimpan harus seimbang (header = jumlah detail).
        foreach (JurnalUmum::withoutGlobalScope('lembaga')->get() as $jurnal) {
            $baris = $jurnal->details()->get();
            $this->assertEqualsWithDelta(
                (float) $baris->sum('debit'),
                (float) $jurnal->total_debit,
                0.0,
                'Jurnal '.$jurnal->nomor.' harus seimbang.'
            );
            $this->assertEqualsWithDelta(
                (float) $baris->sum('kredit'),
                (float) $jurnal->total_kredit,
                0.0,
                'Jurnal '.$jurnal->nomor.' harus seimbang.'
            );
        }
    }

    // ─── TC-ACC-096, 097, 098: periode tertutup ────────────────────────────

    public function test_tc_acc_096_jurnal_manual_di_periode_tertutup_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $this->tutupPeriode();

        $result = $this->accounting()->createJurnal([
            'details' => [
                ['coa_id' => $this->coa('1101')->id, 'debit' => 100_000, 'kredit' => 0],
                ['coa_id' => $this->coa('4101')->id, 'debit' => 0, 'kredit' => 100_000],
            ],
            'tanggal' => '2026-03-10',
            'keterangan' => 'Uji TC-ACC-096',
            'userId' => self::USER_ID,
        ]);

        $this->assertFalse($result['success'], 'Jurnal pada periode tertutup harus ditolak.');
        $this->assertStringContainsString('sudah ditutup', (string) $result['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_tc_acc_097_settlement_di_periode_tertutup_ditolak_dan_tidak_memposting(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $this->tutupPeriode();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');
        $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');

        $hasil = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

        $this->assertEmpty($hasil['created'], 'Settlement pada periode tertutup tidak boleh diposting.');
        $this->assertNotEmpty($hasil['errors'], 'Penolakan harus dilaporkan sebagai error.');
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_tc_acc_098_jurnal_akrual_di_periode_tertutup_ditolak_dengan_pesan_yang_jelas(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $this->tutupPeriode();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        try {
            $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);
            $this->fail('Jurnal akrual pada periode tertutup harus ditolak.');
        } catch (PeriodeTutupException $e) {
            $this->assertStringContainsString('sudah ditutup', $e->getMessage());
        }

        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_tc_acc_098_kegagalan_jurnal_akrual_dilaporkan_kepemanggil(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');

        // Jurnal akrual formed saat periode masih terbuka.
        $this->accrual()->recordPendapatanInvoice($invoice, self::USER_ID);

        // Periode berjalan ditutup — jurnal pembalik (bertanggal now())
        // tidak boleh dibuat lagi.
        $this->tutupPeriode((int) now()->year, (int) now()->month);

        $hasil = app(LedgerService::class)->tandaiInvoiceSuperseded($invoice, 'Uji TC-ACC-098');

        $adaJurnalPembalik = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_REVERSAL)
            ->exists();

        $this->assertTrue(
            $adaJurnalPembalik,
            'Jurnal pembalik pendapatan harus terbentuk; jika gagal, pemanggil wajib diberi tahu '
            .'— bukan hanya dicatat di log. Rujukan: QA/ACCOUNTING_BUGS.md ACC-11.'
        );
        $this->assertIsArray($hasil);
    }
}
