<?php

namespace Tests\Feature;

use App\Exceptions\TanggalTransaksiBankException;
use App\Models\AuditTrail;
use App\Models\BuktiPembayaran;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Models\PeriodeTutup;
use App\Models\Role;
use App\Services\Keuangan\PeriodeTutupService;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Keuangan\TanggalTransaksiBankService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch C.2B — C2B-07: tanggal transaksi bank terverifikasi & periode
 * akuntansi (ADR-15).
 *
 * Yang diuji:
 *
 *   - Tanggal akuntansi jurnal settlement = **tanggal transaksi bank yang
 *     terverifikasi**, bukan tanggal hari ini, tanggal unggah bukti, atau
 *     stempel waktu verifikasi.
 *   - Tanggal tanpa provenance, tanggal di masa depan, dan bukti yang
 *     bertentangan **ditolak** (fail-closed).
 *   - Periode tertutup **tidak** dibuka kembali otomatis, dan peristiwa
 *     pada periode tertutup **tidak** dipindahkan ke periode terbuka.
 *   - Pembatalan settlement mengikuti periode settlement asalnya.
 *   - Pemeriksaan kesiapan tutup buku memakai tanggal akuntansi, bukan
 *     stempel verifikasi.
 *
 * @group batch-c2b
 */
class VerifiedBankDateAndPeriodTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = '00000000-0000-0000-0000-000000000001';

    private function settlement(): SettlementJournalService
    {
        return app(SettlementJournalService::class);
    }

    private function tanggalBank(): TanggalTransaksiBankService
    {
        return app(TanggalTransaksiBankService::class);
    }

    /**
     * Akun pengguna dummy — diperlukan oleh tabel yang ber-FK ke
     * akun_pengguna.
     */
    private function buatAkunPengguna(): void
    {
        if (DB::table('akun_pengguna')->where('id', self::USER_ID)->exists()) {
            return;
        }

        $role = Role::firstOrCreate(
            ['nama_role' => 'Uji Tanggal Bank'],
            ['id' => (string) Str::uuid(), 'is_default' => false]
        );

        DB::table('akun_pengguna')->insert([
            'id' => self::USER_ID,
            'role_id' => $role->id,
            'nama' => 'Uji Tanggal Bank',
            'username' => 'uji.tanggal.bank',
            'email' => 'uji.tanggal.bank@example.com',
            'password_hash' => bcrypt('password'),
            'status_akun' => 'Aktif',
            'failed_login_attempts' => 0,
            'lembaga_id' => session('lembaga_id'),
            'created_at' => now(),
        ]);
    }

    /**
     * Tutup periode secara langsung.
     *
     * Idempotent: baris periode bisa sudah ada (dibuat otomatis sebagai
     * target kunci saat jurnal dicatat), jadi statusnya di-set alih-alih
     * insert baru.
     */
    private function tutupPeriode(int $tahun, int $bulan): PeriodeTutup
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
        $rec->catatan = 'Uji periode tertutup';
        $rec->ditutup_oleh = self::USER_ID;
        $rec->ditutup_pada = now();
        $rec->save();

        return $rec;
    }

    /**
     * Catat tanggal transaksi bank yang terverifikasi untuk satu bukti.
     */
    private function catatTanggalBank(BuktiPembayaran $bukti, string $tanggal, string $sumber = TanggalTransaksiBankService::SUMBER_REKONSILIASI_BANK): void
    {
        $this->tanggalBank()->catat(
            lembagaId: (string) session('lembaga_id'),
            aktorId: self::USER_ID,
            targetType: TanggalTransaksiBankService::TARGET_BUKTI,
            targetId: (string) $bukti->id,
            tanggal: Carbon::parse($tanggal),
            sumber: $sumber,
        );
    }

    /**
     * Invoice + bukti pembayaran diterima, dengan COA standar.
     *
     * @return array{0: Invoice, 1: BuktiPembayaran}
     */
    private function siapkanInvoiceDenganBukti(string $tanggalVerifikasi = '2026-03-20'): array
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $invoice = $this->makeInvoice($siklus, 5_000_000, '2026-03-10');
        $bukti = $this->makeBukti($invoice, 5_000_000, BuktiPembayaran::STATUS_DITERIMA, $tanggalVerifikasi);

        return [$invoice, $bukti];
    }

    // ═══════════════════════════════════════════════════════════════════
    // Tanggal transaksi bank sebagai dasar tanggal akuntansi
    // ═══════════════════════════════════════════════════════════════════

    public function test_jurnal_settlement_memakai_tanggal_transaksi_bank_yang_diverifikasi(): void
    {
        [$invoice, $bukti] = $this->siapkanInvoiceDenganBukti('2026-03-20');

        // Dana masuk tanggal 12; bukti baru diverifikasi tanggal 20.
        $this->catatTanggalBank($bukti, '2026-03-12');

        $hasil = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

        $this->assertCount(1, $hasil['created'], (string) json_encode($hasil['errors']));
        $this->assertSame(
            '2026-03-12',
            $hasil['created'][0]->tanggal->toDateString(),
            'Tanggal akuntansi harus tanggal transaksi bank, bukan stempel verifikasi bukti.'
        );
    }

    public function test_sumber_tanggal_tercatat_pada_jejak_audit_settlement(): void
    {
        [$invoice, $bukti] = $this->siapkanInvoiceDenganBukti();
        $this->catatTanggalBank($bukti, '2026-03-12');

        $hasil = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);
        $this->assertCount(1, $hasil['created'], (string) json_encode($hasil['errors']));

        $jejak = AuditTrail::where('aksi', 'settlement.jurnal_created')
            ->where('target_id', $hasil['created'][0]->id)
            ->first();

        $this->assertNotNull($jejak, 'Jejak audit jurnal settlement harus ada.');
        $this->assertSame(
            TanggalTransaksiBankService::SUMBER_REKONSILIASI_BANK,
            $jejak->data_sesudah['sumber_tanggal'] ?? null,
            'Jejak audit harus menyebut dasar tanggal yang dipakai.'
        );
    }

    public function test_settlement_tanpa_bukti_tanggal_bank_memakai_stempel_verifikasi(): void
    {
        [$invoice] = $this->siapkanInvoiceDenganBukti('2026-03-20');

        $hasil = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

        $this->assertCount(1, $hasil['created'], (string) json_encode($hasil['errors']));
        $this->assertSame(
            '2026-03-20',
            $hasil['created'][0]->tanggal->toDateString(),
            'Tanpa tanggal transaksi bank, jalur lama (stempel verifikasi) tetap berlaku.'
        );

        $jejak = AuditTrail::where('aksi', 'settlement.jurnal_created')
            ->where('target_id', $hasil['created'][0]->id)
            ->first();

        $this->assertSame(
            TanggalTransaksiBankService::SUMBER_STEMPEL_VERIFIKASI,
            $jejak->data_sesudah['sumber_tanggal'] ?? null,
            'Fallback harus ditandai eksplisit — bukan disamarkan sebagai tanggal transaksi bank.'
        );
    }

    public function test_tanggal_transaksi_bank_melewati_batas_bulan_dan_tahun(): void
    {
        [$invoice, $bukti] = $this->siapkanInvoiceDenganBukti('2026-02-02');

        // Transisi tahun: transaksi 31 Desember, baru diverifikasi 2 Januari.
        $this->catatTanggalBank($bukti, '2025-12-31');

        $hasil = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

        $this->assertCount(1, $hasil['created'], (string) json_encode($hasil['errors']));
        $this->assertSame(
            '2025-12-31',
            $hasil['created'][0]->tanggal->toDateString(),
            'Kas masuk harus masuk periode tanggal transaksinya, bukan periode verifikasi.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Fail-closed
    // ═══════════════════════════════════════════════════════════════════

    public function test_tanggal_transaksi_bank_di_masa_depan_ditolak(): void
    {
        [, $bukti] = $this->siapkanInvoiceDenganBukti();

        $this->expectException(TanggalTransaksiBankException::class);

        $this->catatTanggalBank($bukti, now()->addDay()->toDateString());
    }

    public function test_bukti_tanggal_transaksi_bank_yang_bertentangan_ditolak(): void
    {
        [, $bukti] = $this->siapkanInvoiceDenganBukti();

        $this->catatTanggalBank($bukti, '2026-03-12');

        $this->expectException(TanggalTransaksiBankException::class);

        $this->catatTanggalBank($bukti, '2026-03-14', TanggalTransaksiBankService::SUMBER_GATEWAY);
    }

    public function test_settlement_ditolak_saat_bukti_tanggal_bank_bertentangan(): void
    {
        [$invoice, $bukti] = $this->siapkanInvoiceDenganBukti();

        $this->catatTanggalBank($bukti, '2026-03-12');

        // Bukti kedua yang bertentangan — dicatat langsung ke ledger bukti
        // supaya resolusi tanggal gagal tertutup.
        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => self::USER_ID,
            'aksi' => TanggalTransaksiBankService::AKSI_TERVERIFIKASI,
            'target_type' => TanggalTransaksiBankService::TARGET_BUKTI,
            'target_id' => $bukti->id,
            'data_sebelum' => null,
            'data_sesudah' => [
                'tanggal' => '2026-03-14',
                'sumber' => TanggalTransaksiBankService::SUMBER_GATEWAY,
            ],
            'ip_address' => null,
            'user_agent' => 'test',
            'lembaga_id' => session('lembaga_id'),
            'created_at' => now(),
        ]);

        $hasil = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

        $this->assertCount(0, $hasil['created'], 'Jurnal tidak boleh dibuat dengan bukti tanggal yang bertentangan.');
        $this->assertNotEmpty($hasil['errors']);
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Tidak boleh ada jurnal sama sekali ketika tanggalnya bertentangan.'
        );
    }

    public function test_tanggal_transaksi_bank_yang_sama_bersifat_idempoten(): void
    {
        [$invoice, $bukti] = $this->siapkanInvoiceDenganBukti();

        $this->catatTanggalBank($bukti, '2026-03-12');
        $this->catatTanggalBank($bukti, '2026-03-12', TanggalTransaksiBankService::SUMBER_GATEWAY);

        $jumlah = AuditTrail::where('aksi', TanggalTransaksiBankService::AKSI_TERVERIFIKASI)
            ->where('target_id', $bukti->id)
            ->count();

        $this->assertSame(1, $jumlah, 'Bukti tanggal yang sama tidak boleh menggandakan jejak.');

        $hasil = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);
        $this->assertCount(1, $hasil['created'], (string) json_encode($hasil['errors']));
    }

    // ═══════════════════════════════════════════════════════════════════
    // Periode akuntansi
    // ═══════════════════════════════════════════════════════════════════

    public function test_settlement_ditolak_bila_periode_tanggal_transaksi_sudah_tertutup(): void
    {
        [$invoice, $bukti] = $this->siapkanInvoiceDenganBukti('2026-03-20');

        $this->tutupPeriode(2026, 3);
        $this->catatTanggalBank($bukti, '2026-03-12');

        $hasil = $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

        $this->assertCount(0, $hasil['created'], 'Periode tertutup harus menolak pencatatan.');
        $this->assertNotEmpty($hasil['errors']);
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'Peristiwa pada periode tertutup tidak boleh dipindahkan ke periode terbuka.'
        );
    }

    public function test_periode_tertutup_tidak_dibuka_kembali_otomatis_saat_pencatatan_ditolak(): void
    {
        [$invoice, $bukti] = $this->siapkanInvoiceDenganBukti('2026-03-20');

        $this->tutupPeriode(2026, 3);
        $this->catatTanggalBank($bukti, '2026-03-12');

        $this->settlement()->recordArBankMasuk($invoice, null, self::USER_ID);

        $periode = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', session('lembaga_id'))
            ->where('tahun', 2026)
            ->where('bulan', 3)
            ->first();

        $this->assertNotNull($periode);
        $this->assertSame(
            PeriodeTutup::STATUS_TERTUTUP,
            $periode->status,
            'Penolatan pencatatan tidak boleh membuka kembali periode tertutup.'
        );
    }

    public function test_pemeriksaan_kesiapan_tutup_buku_memakai_tanggal_transaksi_bank(): void
    {
        [$invoice, $bukti] = $this->siapkanInvoiceDenganBukti('2026-02-02');

        // Transaksi bank 31 Januari, verifikasi 2 Februari — kas masuknya
        // milik periode Januari.
        $this->catatTanggalBank($bukti, '2026-01-31');

        $cekJanuari = app(PeriodeTutupService::class)->cek(2026, 1);
        $cekFebruari = app(PeriodeTutupService::class)->cek(2026, 2);

        $blokirJanuari = collect($cekJanuari['blocker'])->implode(' ');
        $blokirFebruari = collect($cekFebruari['blocker'])->implode(' ');

        $this->assertStringContainsString(
            'belum memiliki jurnal settlement',
            $blokirJanuari,
            'Settlement tanpa jurnal harus-reported pada periode tanggal transaksinya.'
        );
        $this->assertStringNotContainsString(
            'belum memiliki jurnal settlement',
            $blokirFebruari,
            'Settlement tidak boleh dihitung pada periode stempel verifikasinya.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Pembatalan settlement
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Batch C.4: pembatalan pelunasan honor DITUTUP.
     *
     * Jalur lama membalik jurnal settlement dengan membuat Dr Kas/Bank —
     * itu membukukan uang masuk ke rekening tanpa bukti dana yang benar-benar
     * masuk. Jalur itu ditutup: pembatalan request pembayaran yang sudah
     * punya jurnal settlement ditolak, dan tidak ada jurnal apa pun yang
     * dibuat.
     */
    public function test_pembatalan_pelunasan_honor_ditutup_tidak_membuat_jurnal_pembalik(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $this->buatAkunPengguna();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);

        $asli = $this->settlement()->recordApHonorSettlement($pembayaran, null, self::USER_ID);
        $this->assertNotNull($asli);
        $this->assertSame('2026-03-15', $asli->tanggal->toDateString());

        $ditolak = false;

        try {
            $this->settlement()->reverseApHonorSettlement($pembayaran, null, self::USER_ID);
        } catch (\RuntimeException $e) {
            $ditolak = true;
            $this->assertStringContainsString('tidak dapat dilakukan', $e->getMessage());
        }

        $this->assertTrue($ditolak, 'Pembatalan pelunasan honor harus ditolak.');

        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', SettlementJournalService::REF_AP_HONOR_REVERSAL)
                ->count(),
            'Tidak boleh ada jurnal pembalik settlement honor.'
        );

        // Jurnal settlement asli tetap utuh — tidak diedit, tidak dihapus.
        $asli->refresh();
        $this->assertEqualsWithDelta(950_000.0, (float) $asli->total_debit, 0.01);
        $this->assertEqualsWithDelta(950_000.0, (float) $asli->total_kredit, 0.01);
    }

    /**
     * Batch C.4: pembatalan pelunasan honor ditolak pada periode tertutup
     * maupun terbuka alike — jalurnya sudah ditutup, dan tidak ada jurnal
     * pembalik yang boleh dibuat di periode mana pun.
     */
    public function test_pembatalan_pelunasan_honor_ditolak_dan_tidak_membuat_jurnal_di_periode_tertutup(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();
        $this->buatAkunPengguna();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);

        $asli = $this->settlement()->recordApHonorSettlement($pembayaran, null, self::USER_ID);
        $this->assertNotNull($asli);

        $this->tutupPeriode(2026, 3);
        $this->tutupPeriode((int) now()->year, (int) now()->month);

        $ditolak = false;

        try {
            $this->settlement()->reverseApHonorSettlement($pembayaran, null, self::USER_ID);
            $this->fail('Pembatalan harus ditolak.');
        } catch (\RuntimeException $e) {
            $ditolak = true;
        }

        $this->assertTrue($ditolak, 'Pembatalan pelunasan honor harus ditolak.');

        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', SettlementJournalService::REF_AP_HONOR_REVERSAL)
                ->count(),
            'Tidak boleh ada jurnal pembalik saat periode tertutup.'
        );

        // Jurnal settlement asli tetap tercatat utuh.
        $this->assertSame(
            1,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', SettlementJournalService::REF_AP_HONOR_SETTLEMENT)
                ->where('ref_id', $pembayaran->id)
                ->count()
        );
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
}
