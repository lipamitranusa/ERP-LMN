<?php

namespace Tests\Feature;

use App\Exceptions\PeriodeTutupException;
use App\Exceptions\RefundException;
use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\MenuAction;
use App\Models\PeriodeTutup;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Services\Keuangan\AccountingService;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Refund\RefundApprovalService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch C.6A — integritas keuangan teknis & regression hardening.
 *
 * Cakupan:
 *   C6A-01 (ACC-08)  validasi COA pada jalur settlement.
 *   C6A-02 (ACC-16)  resolusi akun kas/bank settlement per-lembaga.
 *   C6A-03 (ACC-28)  penghapusan jurnal pada periode tertutup.
 *   C6A-04 (ACC-27)  validasi nominal auto-jurnal.
 *   C6A-05 (ACC-29)  visibilitas saldo negatif di buku besar.
 *   C6A-06 (ACC-37)  klasifikasi akun kas/bank berbasis identifier.
 *   C6A-07 (ACC-20)  proteksi duplikasi refund.
 *
 * Rujukan: QA/PROMPT_BATCH_C6A.md, QA/ACCOUNTING_BUGS.md.
 */
class RemediationBatchC6ARegressionTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = '00000000-0000-0000-0000-000000000002';

    private const TANGGAL = '2026-03-20';

    private function accounting(): AccountingService
    {
        return app(AccountingService::class);
    }

    private function settlement(): SettlementJournalService
    {
        return app(SettlementJournalService::class);
    }

    /**
     * COA milik lembaga lain — aktif, tapi tidak boleh dipakai.
     */
    private function coaLembagaLain(string $kode = '112', string $nama = 'Kas Tenant Lain'): Coa
    {
        $lain = Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => 'Lembaga '.Str::upper(Str::random(4)),
        ]);

        return Coa::create([
            'id' => (string) Str::uuid(),
            'kode' => $kode,
            'nama' => $nama,
            'jenis' => Coa::JENIS_AKTIVA_LANCAR,
            'kelompok' => Coa::KELOMPOK_DEBIT,
            'is_aktif' => true,
            'urutan' => 0,
            'lembaga_id' => $lain->id,
        ]);
    }

    /**
     * COA master bersama (lembaga_id NULL) — boleh dipakai semua tenant.
     */
    private function coaMasterBersama(string $kode = '112', string $nama = 'Kas Master'): string
    {
        $id = (string) Str::uuid();

        DB::table('coa')->insert([
            'id' => $id,
            'kode' => $kode,
            'nama' => $nama,
            'jenis' => Coa::JENIS_AKTIVA_LANCAR,
            'kelompok' => Coa::KELOMPOK_DEBIT,
            'kategori_id' => null,
            'is_aktif' => true,
            'urutan' => 0,
            'deskripsi' => null,
            'lembaga_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function tutupPeriode(int $tahun = 2026, int $bulan = 3): PeriodeTutup
    {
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
        $rec->catatan = 'Uji Batch C.6A';
        $rec->ditutup_oleh = self::USER_ID;
        $rec->ditutup_pada = '2026-04-01 10:00:00';
        $rec->save();

        return $rec;
    }

    /**
     * Nilai counter penomoran jurnal untuk partisi tenant + bulan uji.
     */
    private function counterNomor(): int
    {
        return (int) DB::table('jurnal_nomor_urut')
            ->where('lembaga_id', session('lembaga_id'))
            ->where('tahun', 2026)
            ->where('bulan', 3)
            ->max('nomor_urut');
    }

    private function buatJurnalManual(
        string $tanggal = self::TANGGAL,
        array $baris = [],
    ): JurnalUmum {
        $hasil = $this->accounting()->createJurnal([
            'tanggal' => $tanggal,
            'keterangan' => 'Jurnal manual uji C.6A',
            'userId' => self::USER_ID,
            'lembaga_id' => session('lembaga_id'),
            'details' => $baris ?: [
                ['coa_id' => $this->coa('112')->id, 'debit' => 100_000, 'kredit' => 0],
                ['coa_id' => $this->coa('601')->id, 'debit' => 0, 'kredit' => 100_000],
            ],
        ]);

        $this->assertTrue($hasil['success'], $hasil['error'] ?? 'Gagal membuat jurnal manual.');
        $this->assertInstanceOf(JurnalUmum::class, $hasil['jurnal']);

        return $hasil['jurnal'];
    }

    private function coa(string $kode): Coa
    {
        return Coa::withoutGlobalScope('lembaga')
            ->where('kode', $kode)
            ->where('lembaga_id', session('lembaga_id'))
            ->firstOrFail();
    }

    // ═══════════════════════════════════════════════════════════════════════
    // C6A-01 (ACC-08) — validasi COA jalur settlement
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c6a_01_settlement_menerima_coa_aktif_milik_lembaga_yang_sama(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $jurnal = $this->settlement()->createBalancedJurnal(
            tanggal: now()->parse(self::TANGGAL),
            kategoriJenis: 'bkm',
            keterangan: 'Uji C.6A-01 — COA milik sendiri',
            refType: 'uji_c6a_01_sehat',
            refId: '0000c6a0-0000-4000-8000-000000000001',
            lembagaId: session('lembaga_id'),
            userId: self::USER_ID,
            details: [
                ['coa_id' => $this->coa('111')->id, 'debit' => 500_000, 'kredit' => 0],
                ['coa_id' => $this->coa('113')->id, 'debit' => 0, 'kredit' => 500_000],
            ],
        );

        $this->assertSame(500_000.0, (float) $jurnal->total_debit);
        $this->assertSame(1, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_c6a_01_settlement_menolak_coa_lembaga_lain_tanpa_memposting(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $coaLain = $this->coaLembagaLain();

        $counterSebelum = $this->counterNomor();

        try {
            $this->settlement()->createBalancedJurnal(
                tanggal: now()->parse(self::TANGGAL),
                kategoriJenis: 'bkm',
                keterangan: 'Uji C.6A-01 — COA tenant lain',
                refType: 'uji_c6a_01_cross_tenant',
                refId: '0000c6a0-0000-4000-8000-000000000002',
                lembagaId: session('lembaga_id'),
                userId: self::USER_ID,
                details: [
                    ['coa_id' => $coaLain->id, 'debit' => 500_000, 'kredit' => 0],
                    ['coa_id' => $this->coa('113')->id, 'debit' => 0, 'kredit' => 500_000],
                ],
            );
            $this->fail('COA tenant lain harus ditolak.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('bukan milik lembaga aktif', $e->getMessage());
        }

        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count(), 'Jurnal lintas tenant tidak boleh terbit.');
        $this->assertSame(0, JurnalUmumDetail::withoutGlobalScope('lembaga')->count(), 'Detail jurnal yatim tidak boleh tersisa.');
        $this->assertSame($counterSebelum, $this->counterNomor(), 'Counter nomor jurnal tidak boleh berubah untuk transaksi yang ditolak.');
    }

    public function test_c6a_01_settlement_menolak_coa_tidak_aktif_tanpa_memposting(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $nonAktif = $this->makeCoa('1199', 'Akun Non Aktif');
        $nonAktif->is_aktif = false;
        $nonAktif->save();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('tidak aktif');

        try {
            $this->settlement()->createBalancedJurnal(
                tanggal: now()->parse(self::TANGGAL),
                kategoriJenis: 'bkm',
                keterangan: 'Uji C.6A-01 — COA non aktif',
                refType: 'uji_c6a_01_non_aktif',
                refId: '0000c6a0-0000-4000-8000-000000000003',
                lembagaId: session('lembaga_id'),
                userId: self::USER_ID,
                details: [
                    ['coa_id' => $nonAktif->id, 'debit' => 500_000, 'kredit' => 0],
                    ['coa_id' => $this->coa('113')->id, 'debit' => 0, 'kredit' => 500_000],
                ],
            );
        } finally {
            $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
        }
    }

    public function test_c6a_01_settlement_menolak_coa_yang_tidak_ada_tanpa_memposting(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('tidak ditemukan');

        try {
            $this->settlement()->createBalancedJurnal(
                tanggal: now()->parse(self::TANGGAL),
                kategoriJenis: 'bkm',
                keterangan: 'Uji C.6A-01 — COA hilang',
                refType: 'uji_c6a_01_hilang',
                refId: '0000c6a0-0000-4000-8000-000000000004',
                lembagaId: session('lembaga_id'),
                userId: self::USER_ID,
                details: [
                    ['coa_id' => (string) Str::uuid(), 'debit' => 500_000, 'kredit' => 0],
                    ['coa_id' => $this->coa('113')->id, 'debit' => 0, 'kredit' => 500_000],
                ],
            );
        } finally {
            $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
        }
    }

    public function test_c6a_01_cabang_coa_master_bersama_tidak_dapat_dicapai_karena_lembaga_id_not_null(): void
    {
        // Kontrak "COA master bersama (lembaga_id NULL)" yang disebut pada
        // SettlementJournalService::milikLembaga() tidak dapat diuji lewat
        // data: kolom `coa.lembaga_id` NOT NULL, jadi akun tanpa lembaga
        // tidak pernah ada. Cabang NULL pada kode adalah defensif. Test ini
        // mengunci realitas skema supaya tidak ada yang mengasumsikan
        // adanya COA bersama lintas tenant.
        $this->expectException(QueryException::class);

        $this->coaMasterBersama('111', 'Bank Master Bersama');
    }

    public function test_c6a_01_status_pembayaran_tidak_berubah_saat_posting_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000);
        $bukti = $this->makeBukti($invoice, 5_000_000);

        $statusBuktiSebelum = $bukti->status_verifikasi;
        $statusInvoiceSebelum = $invoice->status;

        $coaLain = $this->coaLembagaLain();

        $hasil = $this->settlement()->recordArBankMasuk(
            invoice: $invoice,
            bankCoaId: $coaLain->id,
            userId: self::USER_ID,
        );

        $this->assertSame([], $hasil['created'], 'Jurnal tidak boleh terbit dengan akun kas milik tenant lain.');
        $this->assertNotEmpty($hasil['errors'], 'Penolakan harus dilaporkan ke pemanggil.');
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
        $this->assertSame($statusBuktiSebelum, $bukti->fresh()->status_verifikasi);
        $this->assertSame($statusInvoiceSebelum, $invoice->fresh()->status);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // C6A-02 (ACC-16) — resolusi akun kas/bank settlement
    // ═══════════════════════════════════════════════════════════════════════

    private function invoiceSederhana(): array
    {
        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000);
        $bukti = $this->makeBukti($invoice, 5_000_000);

        return [$invoice, $bukti];
    }

    public function test_c6a_02_override_eksplisit_yang_valid_dipakai(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        [$invoice, $bukti] = $this->invoiceSederhana();

        $jurnal = $this->settlement()->recordArSettlement($bukti, $this->coa('111')->id, self::USER_ID);

        $this->assertNotNull($jurnal);
        $barisBank = JurnalUmumDetail::withoutGlobalScope('lembaga')
            ->where('jurnal_umum_id', $jurnal->id)
            ->where('coa_id', $this->coa('111')->id)
            ->first();

        $this->assertNotNull($barisBank, 'Akun kas yang dipilih eksplisit harus dipakai.');
        $this->assertSame(5_000_000.0, (float) $barisBank->debit);
    }

    public function test_c6a_02_default_bank_coa_lembaga_dipakai_saat_tidak_ada_override(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        [$invoice, $bukti] = $this->invoiceSederhana();

        $bank = $this->coa('111');
        Lembaga::withoutGlobalScope('lembaga')
            ->whereKey(session('lembaga_id'))
            ->update(['default_bank_coa_id' => $bank->id]);

        $jurnal = $this->settlement()->recordArSettlement($bukti, null, self::USER_ID);

        $this->assertNotNull($jurnal);
        $this->assertDatabaseHas('jurnal_umum_detail', [
            'jurnal_umum_id' => $jurnal->id,
            'coa_id' => $bank->id,
        ]);
    }

    public function test_c6a_02_override_akun_lembaga_lain_ditolak_tanpa_diganti_diam_diam(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        [$invoice, $bukti] = $this->invoiceSederhana();
        $coaLain = $this->coaLembagaLain('111', 'Bank Tenant Lain');

        $hasil = $this->settlement()->recordArBankMasuk(
            invoice: $invoice,
            bankCoaId: $coaLain->id,
            userId: self::USER_ID,
        );

        $this->assertSame([], $hasil['created'], 'Akun kas milik tenant lain tidak boleh dipakai.');
        $this->assertNotEmpty($hasil['errors']);
        $this->assertStringContainsString('tidak dapat dipakai', $hasil['errors'][0]['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count(), 'Akun kas lain tidak boleh diam-diam dipakai.');
    }

    public function test_c6a_02_override_akun_non_aktif_ditolak_tanpa_diganti_diam_diam(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        [$invoice, $bukti] = $this->invoiceSederhana();
        $nonAktif = $this->makeCoa('122', 'Bank Non Aktif');
        $nonAktif->is_aktif = false;
        $nonAktif->save();

        $hasil = $this->settlement()->recordArBankMasuk(
            invoice: $invoice,
            bankCoaId: $nonAktif->id,
            userId: self::USER_ID,
        );

        $this->assertSame([], $hasil['created']);
        $this->assertNotEmpty($hasil['errors']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_c6a_02_tanpa_akun_kas_tersedia_tidak_ada_jurnal_maupun_sisa_keuangan(): void
    {
        $this->makeLembaga();
        [$invoice, $bukti] = $this->invoiceSederhana();

        // Tidak ada COA 1101/1102, tidak ada default bank, tidak ada master bersama.
        $jurnal = $this->settlement()->recordArSettlement($bukti, null, self::USER_ID);

        $this->assertNull($jurnal, 'Tanpa akun kas/bank tidak boleh ada jurnal.');
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
        $this->assertSame(0, JurnalUmumDetail::withoutGlobalScope('lembaga')->count());
        $this->assertSame(0.0, $this->glNetto((string) Str::uuid()), 'Tidak boleh ada sisa keuangan.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // C6A-03 (ACC-28) — penghapusan jurnal pada periode tertutup
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c6a_03_penghapusan_jurnal_di_periode_tertutup_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $jurnal = $this->buatJurnalManual();
        $this->tutupPeriode(2026, 3);

        $counterSebelum = $this->counterNomor();

        try {
            $this->accounting()->deleteJurnal($jurnal->id, self::USER_ID);
            $this->fail('Jurnal pada periode tertutup tidak boleh dihapus.');
        } catch (PeriodeTutupException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $this->assertDatabaseHas('jurnal_umum', ['id' => $jurnal->id]);
        $this->assertSame(
            2,
            JurnalUmumDetail::withoutGlobalScope('lembaga')->where('jurnal_umum_id', $jurnal->id)->count(),
            'Detail jurnal harus utuh setelah penolakan.',
        );
        $this->assertSame($counterSebelum, $this->counterNomor(), 'Counter nomor jurnal tidak boleh berubah.');
    }

    public function test_c6a_03_penghapusan_jurnal_lintas_tenant_ditolak(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $jurnal = $this->buatJurnalManual();

        $lain = Lembaga::create(['id' => (string) Str::uuid(), 'nama' => 'Lembaga Tenant Lain']);
        session(['lembaga_id' => $lain->id]);

        $this->assertFalse(
            $this->accounting()->deleteJurnal($jurnal->id, self::USER_ID),
            'Jurnal tenant lain tidak boleh dihapus.',
        );

        $this->assertDatabaseHas('jurnal_umum', ['id' => $jurnal->id]);
    }

    public function test_c6a_03_jurnal_sistem_tidak_boleh_dihapus_lewat_jalur_la_in(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        [$invoice, $bukti] = $this->invoiceSederhana();

        $jurnal = $this->settlement()->recordArSettlement($bukti, null, self::USER_ID);
        $this->assertNotNull($jurnal);

        $this->expectException(\RuntimeException::class);

        $this->accounting()->deleteJurnal($jurnal->id, self::USER_ID);
    }

    public function test_c6a_03_penghapusan_berhasil_menulis_jejak_audit(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $jurnal = $this->buatJurnalManual();

        $this->assertTrue($this->accounting()->deleteJurnal($jurnal->id, self::USER_ID));

        $this->assertDatabaseMissing('jurnal_umum', ['id' => $jurnal->id]);
        $this->assertDatabaseHas('audit_trail', [
            'aksi' => 'jurnal_umum.deleted',
            'target_id' => $jurnal->id,
        ]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // C6A-04 (ACC-27) — validasi nominal auto-jurnal
    // ═══════════════════════════════════════════════════════════════════════

    private function autoJurnal(array $details): array
    {
        return $this->accounting()->autoGenerateJurnal([
            'jenis' => 'bkm',
            'tanggal' => self::TANGGAL,
            'akun_kas_bank' => $this->coa('112')->id,
            'keterangan' => 'Uji C.6A-04',
            'userId' => self::USER_ID,
            'lembaga_id' => session('lembaga_id'),
            'details' => $details,
        ]);
    }

    public function test_c6a_04_auto_jurnal_multi_row_ditolak_bila_nominal_negatif(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->autoJurnal([
            ['coa_id' => $this->coa('601')->id, 'nominal' => 100_000],
            ['coa_id' => $this->coa('601')->id, 'nominal' => -50_000],
        ]);

        $this->assertFalse($hasil['success'], 'Nominal negatif harus ditolak, bukan dilewati.');
        $this->assertStringContainsString('harus lebih dari nol', (string) $hasil['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_c6a_04_auto_jurnal_multi_row_ditolak_bila_nominal_nol(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->autoJurnal([
            ['coa_id' => $this->coa('601')->id, 'nominal' => 0],
        ]);

        $this->assertFalse($hasil['success']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_c6a_04_auto_jurnal_ditolak_bila_nominal_bukan_angka(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->autoJurnal([
            ['coa_id' => $this->coa('601')->id, 'nominal' => 'abc'],
        ]);

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString('bukan angka yang valid', (string) $hasil['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_c6a_04_auto_jurnal_ditolak_bila_nominal_melebihi_rentang_float(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->autoJurnal([
            ['coa_id' => $this->coa('601')->id, 'nominal' => '1e999'],
        ]);

        $this->assertFalse($hasil['success'], 'Nilai di luar rentang float harus ditolak, bukan membuat galat 500.');
        $this->assertStringContainsString('bukan angka yang valid', (string) $hasil['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_c6a_04_auto_jurnal_ditolak_bila_akun_rincian_tenant_lain(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $coaLain = $this->coaLembagaLain('601', 'Pendapatan Tenant Lain');

        $hasil = $this->autoJurnal([
            ['coa_id' => $coaLain->id, 'nominal' => 100_000],
        ]);

        $this->assertFalse($hasil['success']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_c6a_04_auto_jurnal_multi_row_berhasil_dan_header_sesuai_jumlah_detail(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->autoJurnal([
            ['coa_id' => $this->coa('601')->id, 'nominal' => 100_000],
            ['coa_id' => $this->coa('601')->id, 'nominal' => 250_000.50],
        ]);

        $this->assertTrue($hasil['success'], $hasil['error'] ?? 'Auto-jurnal multi-row harus berhasil.');
        $jurnal = $hasil['jurnal'];

        $this->assertSame(350_000.50, (float) $jurnal->total_debit);
        $this->assertSame(350_000.50, (float) $jurnal->total_kredit);

        $jumlahDetail = (float) JurnalUmumDetail::withoutGlobalScope('lembaga')
            ->where('jurnal_umum_id', $jurnal->id)
            ->sum('debit');

        $this->assertEqualsWithDelta((float) $jurnal->total_debit, $jumlahDetail, 0.0);
    }

    public function test_c6a_04_jurnal_manual_menolak_nominal_bukan_angka_tanpa_galat_500(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->accounting()->createJurnal([
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji C.6A-04 — nominal tidak valid',
            'userId' => self::USER_ID,
            'lembaga_id' => session('lembaga_id'),
            'details' => [
                ['coa_id' => $this->coa('112')->id, 'debit' => 'abc', 'kredit' => 0],
                ['coa_id' => $this->coa('601')->id, 'debit' => 0, 'kredit' => 100_000],
            ],
        ]);

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString('tidak valid', (string) $hasil['error']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_c6a_04_jurnal_manual_menolak_nominal_di_rentang_tidak_berhingga(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->accounting()->createJurnal([
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji C.6A-04 — nominal tak berhingga',
            'userId' => self::USER_ID,
            'lembaga_id' => session('lembaga_id'),
            'details' => [
                ['coa_id' => $this->coa('112')->id, 'debit' => '1e999', 'kredit' => 0],
                ['coa_id' => $this->coa('601')->id, 'debit' => 0, 'kredit' => 100_000],
            ],
        ]);

        $this->assertFalse($hasil['success'], 'Nominal tak berhingga harus ditolak, bukan melempar galat 500.');
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_c6a_04_jurnal_manual_menolak_baris_debit_dan_kredit_bernilai_positif(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $hasil = $this->accounting()->createJurnal([
            'tanggal' => self::TANGGAL,
            'keterangan' => 'Uji C.6A-04 — baris ganda',
            'userId' => self::USER_ID,
            'lembaga_id' => session('lembaga_id'),
            'details' => [
                ['coa_id' => $this->coa('112')->id, 'debit' => 100_000, 'kredit' => 100_000],
                ['coa_id' => $this->coa('601')->id, 'debit' => 0, 'kredit' => 100_000],
            ],
        ]);

        $this->assertFalse($hasil['success']);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    // ═══════════════════════════════════════════════════════════════════════
    // C6A-05 (ACC-29) — visibilitas saldo negatif
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c6a_05_buku_besar_menampilkan_saldo_negatif_tanpa_di_clamp(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        // Akun kredit-normal (pendapatan) didebit → saldo berada di sisi
        // berlawanan dengan sisi normalnya.
        $this->buatJurnalManual(self::TANGGAL, [
            ['coa_id' => $this->coa('601')->id, 'debit' => 1_000_000, 'kredit' => 0],
            ['coa_id' => $this->coa('112')->id, 'debit' => 0, 'kredit' => 1_000_000],
        ]);

        $daftar = $this->accounting()->bukuBesar(['tahun' => 2026, 'bulan' => 3]);
        $pendapatan = collect($daftar)->firstWhere('kode', '601');

        $this->assertNotNull($pendapatan);
        $this->assertSame(-1_000_000.0, (float) $pendapatan['saldo_akhir'], 'Saldo akhir harus bertanda.');
        $this->assertSame(-1_000_000.0, (float) $pendapatan['saldo_normal']['nilai'], 'Saldo normal tidak boleh di-clamp ke nol.');
        $this->assertSame(1_000_000.0, (float) $pendapatan['saldo_normal']['nilai_absoluta']);
        $this->assertSame('kredit', $pendapatan['saldo_normal']['tipe'], 'Sisi normal akun tidak berubah.');
        $this->assertSame('debit', $pendapatan['saldo_normal']['sisi_aktual']);
        $this->assertTrue($pendapatan['saldo_normal']['berlawanan_dengan_sisi_normal']);
    }

    public function test_c6a_05_buku_besar_menandai_saldo_normal_tidak_berlawanan(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $this->buatJurnalManual(self::TANGGAL, [
            ['coa_id' => $this->coa('112')->id, 'debit' => 750_000, 'kredit' => 0],
            ['coa_id' => $this->coa('601')->id, 'debit' => 0, 'kredit' => 750_000],
        ]);

        $daftar = $this->accounting()->bukuBesar(['tahun' => 2026, 'bulan' => 3]);
        $pendapatan = collect($daftar)->firstWhere('kode', '601');
        $kas = collect($daftar)->firstWhere('kode', '112');

        $this->assertSame(750_000.0, (float) $pendapatan['saldo_normal']['nilai']);
        $this->assertFalse($pendapatan['saldo_normal']['berlawanan_dengan_sisi_normal']);
        $this->assertSame(750_000.0, (float) $kas['saldo_normal']['nilai']);
        $this->assertFalse($kas['saldo_normal']['berlawanan_dengan_sisi_normal']);
    }

    public function test_c6a_05_detail_buku_besar_menampilkan_saldo_bertanda(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $this->buatJurnalManual(self::TANGGAL, [
            ['coa_id' => $this->coa('601')->id, 'debit' => 400_000, 'kredit' => 0],
            ['coa_id' => $this->coa('112')->id, 'debit' => 0, 'kredit' => 400_000],
        ]);

        $detail = $this->accounting()->bukuBesarDetail($this->coa('601')->id, ['tahun' => 2026, 'bulan' => 3]);

        $this->assertNotNull($detail);
        $this->assertSame(-400_000.0, (float) $detail['saldo_akhir']);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // C6A-06 (ACC-37) — klasifikasi akun kas/bank berbasis identifier
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c6a_06_akun_kas_dan_bank_teridentifikasi_lewat_kode(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $ids = $this->accounting()->akunKasBank()->pluck('kode')->all();

        $this->assertContains('112', $ids);
        $this->assertContains('111', $ids);
    }

    public function test_c6a_06_akun_kas_yang_berganti_nama_tetap_teridentifikasi(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $kas = $this->coa('112');
        $kas->nama = 'Petty Cash';
        $kas->save();

        $ids = $this->accounting()->akunKasBank()->pluck('id')->all();

        $this->assertContains($kas->id, $ids, 'Klasifikasi kas/bank berbasis kode tidak boleh hilang saat nama diganti.');
    }

    public function test_c6a_06_akun_non_kas_bernama_kas_tidak_terhitung_sebagai_kas(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $kasbon = $this->makeCoa('203', 'Kasbon Piutang');

        $ids = $this->accounting()->akunKasBank()->pluck('id')->all();

        $this->assertNotContains($kasbon->id, $ids, 'Akun non-kas tidak boleh terhitung sebagai kas hanya karena namanya.');
    }

    public function test_c6a_06_akun_kas_tenant_lain_tidak_terhitung(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $coaLain = $this->coaLembagaLain('111', 'Bank Tenant Lain');

        $ids = $this->accounting()->akunKasBank()->pluck('id')->all();

        $this->assertNotContains($coaLain->id, $ids);
    }

    public function test_c6a_06_akun_kas_non_aktif_tetap_dihitung_karena_saldonya_masih_ada(): void
    {
        $this->makeLembaga();
        // Master baru hanya punya dua kode kas/bank (111 & 112) — akun
        // non-aktif dibuat tanpa master standar supaya kodenya tidak bentrok.
        $bank = $this->makeCoa('111', 'Bank BRI');
        $bank->is_aktif = false;
        $bank->save();

        $ids = $this->accounting()->akunKasBank()->pluck('id')->all();

        $this->assertContains($bank->id, $ids, 'Saldo akun non-aktif masih ada di buku besar.');
    }

    public function test_c6a_06_default_bank_coa_lembaga_terhitung_sebagai_kas(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $kustom = $this->makeCoa('1110', 'RekeningOperasional');

        Lembaga::withoutGlobalScope('lembaga')
            ->whereKey(session('lembaga_id'))
            ->update(['default_bank_coa_id' => $kustom->id]);

        $ids = $this->accounting()->akunKasBank()->pluck('id')->all();

        $this->assertContains($kustom->id, $ids, 'Akun bank default lemma harus dihitung sebagai kas.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // C6A-07 (ACC-20) — proteksi duplikasi refund
    // ═══════════════════════════════════════════════════════════════════════

    public function test_c6a_07_refund_hanya_bisa_dieksekusi_satu_kali(): void
    {
        $this->makeLembaga();
        $this->buatAkunPengguna();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000);

        $refund = RefundRequest::create([
            'id' => (string) Str::uuid(),
            'invoice_id' => $invoice->id,
            'requested_by' => self::USER_ID,
            'approved_by' => self::USER_ID,
            'alasan' => 'Uji C.6A-07 — refund ganda',
            'nominal' => 1_000_000,
            'status' => RefundRequest::STATUS_APPROVED,
            'tanggal_approved' => now(),
        ]);

        $svc = app(RefundApprovalService::class);

        // Relasi invoice dimuat eksplisit — lazy loading dimatikan di
        // lingkungan non-produksi.
        $refund->load('invoice');

        // Salinan basi: berstatus "approved" di memori, dipakai untuk
        // menyimulasikan dua eksekusi yang lolos pemeriksaan status di luar
        // transaksi.
        $basi = clone $refund;

        // Batch C.2B: eksekusi butuh aktor yang memegang izin "Setujui"
        // pada modul "Kontrak & Invoicing", dan aktor itu harus berbeda dari
        // pemohon (pemisahan tugas ditegakkan di lapisan servis).
        $eksektor = $this->buatEksektorRefund();

        $svc->execute($eksektor, $refund);

        $this->assertSame(1, LedgerEntry::withoutGlobalScope('lembaga')
            ->where('tipe', LedgerEntry::TIPE_REFUND)
            ->count());

        // Eksekusi kedua dengan model basi — lolos pemeriksaan status di luar
        // transaksi, tetapi harus tertahan pemeriksaan ulang di dalam
        // transaksi dengan baris terkunci.
        $kedua = null;
        $penolakan = null;
        try {
            $kedua = $svc->execute($eksektor, $basi);
        } catch (RefundException $e) {
            $penolakan = $e->getMessage();
        }

        $this->assertNull($kedua, 'Eksekusi refund kedua tidak boleh berhasil.');
        $this->assertNotNull($penolakan, 'Eksekusi refund kedua harus ditolak.');
        $this->assertStringContainsString('approved', (string) $penolakan);
        $this->assertSame(1, LedgerEntry::withoutGlobalScope('lembaga')
            ->where('tipe', LedgerEntry::TIPE_REFUND)
            ->count(), 'Refund ganda tidak boleh membuat ledger entry kedua.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // C6A-04 (lanjutan) — jalur HTTP endpoint auto-jurnal & jurnal manual
    // ═══════════════════════════════════════════════════════════════════════

    private function actingAsKeuangan(): static
    {
        $user = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();

        // Session lemma disetel eksplisit agar lookup COA pada payload
        // yang disiapkan sebelum request tetap ter-scope tenant yang benar.
        session(['lembaga_id' => $user->lembaga_id]);

        return $this->actingAs($user, 'sanctum');
    }

    private function coaSeeded(string $kode): string
    {
        return Coa::withoutGlobalScope('lembaga')
            ->where('kode', $kode)
            ->where('lembaga_id', session('lembaga_id'))
            ->firstOrFail()
            ->id;
    }

    public function test_c6a_04_endpoint_auto_jurnal_menolak_nominal_negatif(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAsKeuangan();

        $res = $this->actingAsKeuangan()->postJson('/api/keuangan/accounting/auto-jurnal', [
            'jenis' => 'bkm',
            'tanggal' => now()->toDateString(),
            'akun_kas_bank' => $this->coaSeeded('112'),
            'keterangan' => 'Uji C.6A-04 endpoint',
            'details' => [
                ['coa_id' => $this->coaSeeded('601'), 'nominal' => 100000],
                ['coa_id' => $this->coaSeeded('601'), 'nominal' => -50000],
            ],
        ]);

        $res->assertStatus(422);
        $this->assertNotEmpty($res->json('message'));
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    public function test_c6a_04_endpoint_auto_jurnal_menerima_rincian_valid(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAsKeuangan();

        $res = $this->actingAsKeuangan()->postJson('/api/keuangan/accounting/auto-jurnal', [
            'jenis' => 'bkm',
            'tanggal' => now()->toDateString(),
            'akun_kas_bank' => $this->coaSeeded('112'),
            'keterangan' => 'Uji C.6A-04 endpoint sah',
            'details' => [
                ['coa_id' => $this->coaSeeded('601'), 'nominal' => 100000],
                ['coa_id' => $this->coaSeeded('601'), 'nominal' => 250000],
            ],
        ]);

        $res->assertStatus(201);
        $this->assertSame(350000.0, (float) $res->json('data.total_debit'));
        $this->assertSame(350000.0, (float) $res->json('data.total_kredit'));
    }

    public function test_c6a_04_endpoint_jurnal_manual_menolak_nominal_bukan_angka(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAsKeuangan();

        $res = $this->actingAsKeuangan()->postJson('/api/keuangan/accounting/jurnal', [
            'tanggal' => now()->toDateString(),
            'keterangan' => 'Uji C.6A-04 endpoint jurnal manual',
            'details' => [
                ['coa_id' => $this->coaSeeded('112'), 'debit' => 'abc', 'kredit' => 0],
                ['coa_id' => $this->coaSeeded('601'), 'debit' => 0, 'kredit' => 100000],
            ],
        ]);

        $res->assertStatus(422);
        $this->assertSame(0, JurnalUmum::withoutGlobalScope('lembaga')->count());
    }

    /**
     * Akun pengguna dummy — diperlukan oleh tabel yang ber-FK ke akun_pengguna.
     */
    private function buatAkunPengguna(): void
    {
        $role = Role::firstOrCreate(
            ['nama_role' => 'Uji C6A'],
            ['id' => (string) Str::uuid(), 'is_default' => false]
        );

        DB::table('akun_pengguna')->insert([
            'id' => self::USER_ID,
            'role_id' => $role->id,
            'nama' => 'Uji C.6A',
            'username' => 'uji.c6a',
            'email' => 'uji.c6a@example.com',
            'password_hash' => bcrypt('password'),
            'status_akun' => 'Aktif',
            'failed_login_attempts' => 0,
            'lembaga_id' => session('lembaga_id'),
            'created_at' => now(),
        ]);
    }

    /**
     * Akun eksektor refund — memegang izin "Setujui" pada modul
     * "Kontrak & Invoicing", dan berbeda dari pemohon refund.
     *
     * Batch C.2B menambah pemisahan tugas di lapisan servis: pemohon tidak
     * boleh sendiri yang mengeksekusi permintaannya.
     */
    private function buatEksektorRefund(): AkunPengguna
    {
        $menuAction = MenuAction::firstOrCreate(
            ['modul' => RefundApprovalService::MODUL, 'action' => RefundApprovalService::AKSI_EKSEKUSI],
            ['id' => (string) Str::uuid()]
        );

        $role = Role::firstOrCreate(
            ['nama_role' => 'Uji C6A Eksektor'],
            ['id' => (string) Str::uuid(), 'is_default' => false]
        );

        DB::table('role_privileges')->insert([
            'id' => (string) Str::uuid(),
            'role_id' => $role->id,
            'menu_action_id' => $menuAction->id,
            'diizinkan' => true,
        ]);

        $id = '00000000-0000-0000-0000-000000000003';

        DB::table('akun_pengguna')->insert([
            'id' => $id,
            'role_id' => $role->id,
            'nama' => 'Uji C.6A Eksektor',
            'username' => 'uji.c6a.eksektor',
            'email' => 'uji.c6a.eksektor@example.com',
            'password_hash' => bcrypt('password'),
            'status_akun' => 'Aktif',
            'failed_login_attempts' => 0,
            'lembaga_id' => session('lembaga_id'),
            'created_at' => now(),
        ]);

        return AkunPengguna::withoutGlobalScope('lembaga')->findOrFail($id);
    }
}
