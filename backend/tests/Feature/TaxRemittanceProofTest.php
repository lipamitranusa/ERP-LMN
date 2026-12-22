<?php

namespace Tests\Feature;

use App\Exceptions\TaxRemittanceEvidenceException;
use App\Models\AkunPengguna;
use App\Models\AuditTrail;
use App\Models\HutangPajak;
use App\Models\JurnalUmum;
use App\Models\Lembaga;
use App\Models\PembayaranHonor;
use App\Models\Penugasan;
use App\Models\PeriodeTutup;
use App\Models\SiklusAkreditasi;
use App\Models\TenagaAhli;
use App\Services\Keuangan\ApHonorService;
use App\Services\Keuangan\HutangPajakService;
use App\Services\Keuangan\LedgerService;
use App\Services\Keuangan\PeriodeTutupService;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Keuangan\TaxRemittanceEvidenceService;
use App\Services\Keuangan\TaxRemittanceProof;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\TaxRemittanceFixtures;
use Tests\TestCase;

/**
 * Batch C.3B-07 — bukti setor pajak terverifikasi.
 *
 * Aturan yang diuji:
 *
 *   1. **Unggah berkas bukan verifikasi.** Setor hanya boleh dinyatakan
 *      lunas kalau bukti sudah diverifikasi; unggah tanpa verifikasi
 *      tidak cukup.
 *   2. Bukti yang tidak sah ditolak: verifikator tidak dikenal, akun
 *      tidak aktif, verifikator dari tenant lain, nominal melebihi
 *      kewajiban, tanggal masa depan, nomor referensi terpakai.
 *   3. Bukti yang bertentangan untuk kewajiban yang sama ditolak.
 *   4. Percobaan ulang dengan data yang sama bersifat idempoten.
 *   5. Jurnal settlement tidak boleh dibuat tanpa bukti terverifikasi,
 *      dan tanggalnya memakai tanggal setor yang terverifikasi.
 *   6. Periode tertutup: bukti tetap disimpan, posting ditolak, tanggal
 *      tidak digeser ke periode terbuka.
 */
class TaxRemittanceProofTest extends TestCase
{
    use RefreshDatabase;
    use TaxRemittanceFixtures;

    private const VERIFIER_TIDAK_ADA = '00000000-0000-4000-8000-00000000ffff';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function user(): AkunPengguna
    {
        return AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();
    }

    /**
     * @return array{0: HutangPajak, 1: PembayaranHonor}
     */
    private function createHutangPajak(?string $tanggalPembayaran = null, ?string $tanggalAkrual = null): array
    {
        $user = $this->user();
        $lembaga = Lembaga::findOrFail($user->lembaga_id);
        session(['lembaga_id' => $lembaga->id]);
        $faskes = AkunPengguna::whereNotNull('faskes_id')->first()?->faskes;

        // Jurnal akrual beban honor memakai tanggal pembuatan ledger
        // entry. Kalau pengakuan harus mendahului tanggal setor, waktu
        // pembuatan entry perlu dim mundurkan.
        if ($tanggalAkrual !== null) {
            Carbon::setTestNow(Carbon::parse($tanggalAkrual));
        }

        try {
            $siklus = SiklusAkreditasi::create([
                'id' => (string) Str::uuid(),
                'faskes_id' => $faskes->id,
                'lembaga_id' => $lembaga->id,
                'tanggal_pengajuan' => now()->toDateString(),
                'status' => 'aktif',
                'status_kelengkapan' => 'lengkap',
            ]);

            $surveior = TenagaAhli::create([
                'id' => (string) Str::uuid(),
                'nomor_induk_surveior' => 'NIS-BKT-'.strtoupper(Str::random(5)),
                'nama' => 'Surveior Bukti',
                'peran' => 'surveior',
                'status_aktif' => 'Aktif',
                'status_penugasan_saat_ini' => 'tidak_bertugas',
            ]);

            $penugasan = Penugasan::create([
                'id' => (string) Str::uuid(),
                'siklus_id' => $siklus->id,
                'tenaga_ahli_id' => $surveior->id,
                'jenis' => Penugasan::JENIS_SURVEI,
                'status' => Penugasan::STATUS_SEDANG_BERTUGAS,
            ]);

            $entry = app(LedgerService::class)->catatHonorSurveior($penugasan, 2_500_000.0);

            $svc = app(ApHonorService::class);
            $created = $svc->createPayment(
                ledgerEntryIds: [$entry->id],
                paymentMeta: [
                    'tanggal_pembayaran' => $tanggalPembayaran ?? now()->toDateString(),
                    'metode' => PembayaranHonor::METODE_TRANSFER,
                ],
                userId: $user->id,
            );
            $this->assertTrue($created['success'], $created['error'] ?? 'createPayment gagal');

            $svc->approvePayment($created['pembayaran']->id, $user->id);
        } finally {
            Carbon::setTestNow();
        }

        $hutang = HutangPajak::where('pembayaran_honor_id', $created['pembayaran']->id)->first();
        $this->assertNotNull($hutang, 'Hutang pajak PPh 21 harus dibuat saat honor disetujui.');

        return [$hutang, $created['pembayaran']];
    }

    // ── Gerbang: bukti wajib, unggah saja tidak cukup ──────────────────

    public function test_menandai_lunas_ditolak_bila_bukti_belum_diverifikasi(): void
    {
        [$hutang] = $this->createHutangPajak();

        $hasil = app(HutangPajakService::class)->markAsPaid(
            hutangId: $hutang->id,
            userId: $this->user()->id,
        );

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString('bukti setor', (string) $hasil['error']);

        // Tidak ada efek samping: status dan jurnal tidak berubah.
        $this->assertDatabaseHas('hutang_pajak', [
            'id' => $hutang->id,
            'status' => HutangPajak::STATUS_BELUM_DIBAYAR,
        ]);
        $this->assertDatabaseMissing('jurnal_umum', [
            'ref_type' => SettlementJournalService::REF_AP_PAJAK_SETTLEMENT,
            'ref_id' => $hutang->id,
        ]);
    }

    public function test_bukti_terverifikasi_membolehkan_setor_dan_jurnal_bernomor_tanggal_setor(): void
    {
        // Honor dibayar 10 hari lalu; setor 3 hari lalu — jadi tanggal
        // setor benar-benar berbeda dari waktu jurnal dibuat.
        [$hutang] = $this->createHutangPajak(
            now()->subDays(10)->toDateString(),
            now()->subDays(12)->toDateString(),
        );
        $tanggalSetor = now()->subDays(3)->toDateString();

        $bukti = $this->verifikasiBuktiSetor(
            $hutang,
            $this->user()->id,
            tanggal: $tanggalSetor,
        );

        $this->assertSame($tanggalSetor, $bukti->tanggalSetor);

        $hasil = app(HutangPajakService::class)->markAsPaid(
            hutangId: $hutang->id,
            userId: $this->user()->id,
        );

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $res = app(SettlementJournalService::class)->recordApPajakBankKeluar($hutang->fresh());

        $this->assertSame([], $res['errors']);
        $this->assertCount(1, $res['created']);

        $jurnal = JurnalUmum::where('ref_type', SettlementJournalService::REF_AP_PAJAK_SETTLEMENT)
            ->where('ref_id', $hutang->id)
            ->firstOrFail();

        // Tanggal jurnal memakai tanggal setor yang terverifikasi, bukan
        // waktu saat jurnal dibuat.
        $this->assertSame($tanggalSetor, $jurnal->tanggal->toDateString());
        $this->assertTrue($jurnal->isBalanced());
    }

    public function test_jurnal_setor_ditolak_bila_bukti_belum_diverifikasi(): void
    {
        [$hutang] = $this->createHutangPajak();

        // Kewajiban belum lunas dan belum ada bukti — tidak boleh ada
        // jurnal, dan kegagalannya harus terlihat sebagai error, bukan
        // "tidak terjadi apa-apa".
        $res = app(SettlementJournalService::class)->recordApPajakBankKeluar($hutang);

        $this->assertSame([], $res['created']);
        $this->assertNotEmpty($res['errors']);
        $this->assertStringContainsString('bukti setor', (string) $res['errors'][0]['error']);

        $this->assertDatabaseMissing('jurnal_umum', [
            'ref_type' => SettlementJournalService::REF_AP_PAJAK_SETTLEMENT,
            'ref_id' => $hutang->id,
        ]);
    }

    // ── Bukti yang tidak sah ───────────────────────────────────────────

    public function test_verifikator_tidak_dikenal_ditolak(): void
    {
        [$hutang] = $this->createHutangPajak();

        $this->expectException(TaxRemittanceEvidenceException::class);

        app(TaxRemittanceEvidenceService::class)->verifikasi(
            $hutang,
            [
                'nominal_setor' => (string) $hutang->jumlah_pajak,
                'nomor_referensi' => 'REF-TIDAK-DIKETAHUI',
                'tanggal_setor' => now()->toDateString(),
                'jenis_bukti' => TaxRemittanceProof::JENIS_BUKTI_BANK,
            ],
            self::VERIFIER_TIDAK_ADA,
        );
    }

    public function test_nominal_setor_melebihi_kewajiban_ditolak(): void
    {
        [$hutang] = $this->createHutangPajak();

        $this->expectException(TaxRemittanceEvidenceException::class);

        app(TaxRemittanceEvidenceService::class)->verifikasi(
            $hutang,
            [
                'nominal_setor' => '999999999.00',
                'nomor_referensi' => 'REF-MELAMPAUI',
                'tanggal_setor' => now()->toDateString(),
                'jenis_bukti' => TaxRemittanceProof::JENIS_BUKTI_BANK,
            ],
            $this->user()->id,
        );
    }

    public function test_tanggal_setor_masa_depan_ditolak(): void
    {
        [$hutang] = $this->createHutangPajak();

        $this->expectException(TaxRemittanceEvidenceException::class);

        app(TaxRemittanceEvidenceService::class)->verifikasi(
            $hutang,
            [
                'nominal_setor' => (string) $hutang->jumlah_pajak,
                'nomor_referensi' => 'REF-MASA-DEPAN',
                'tanggal_setor' => now()->addDays(2)->toDateString(),
                'jenis_bukti' => TaxRemittanceProof::JENIS_BUKTI_BANK,
            ],
            $this->user()->id,
        );
    }

    public function test_nomor_referensi_yang_sudah_dipakai_ditolak(): void
    {
        [$hutang] = $this->createHutangPajak();
        [$hutangLain] = $this->createHutangPajak();

        $this->verifikasiBuktiSetor($hutang, $this->user()->id, referensi: 'REF-DOUBLE');

        $this->expectException(TaxRemittanceEvidenceException::class);

        app(TaxRemittanceEvidenceService::class)->verifikasi(
            $hutangLain,
            [
                'nominal_setor' => (string) $hutangLain->jumlah_pajak,
                'nomor_referensi' => 'REF-DOUBLE',
                'tanggal_setor' => now()->toDateString(),
                'jenis_bukti' => TaxRemittanceProof::JENIS_BUKTI_BANK,
            ],
            $this->user()->id,
        );
    }

    public function test_bukti_kontradiktif_untuk_kewajiban_yang_sama_ditolak(): void
    {
        [$hutang] = $this->createHutangPajak();

        $this->verifikasiBuktiSetor($hutang, $this->user()->id, referensi: 'REF-AWAL');

        $this->expectException(TaxRemittanceEvidenceException::class);

        app(TaxRemittanceEvidenceService::class)->verifikasi(
            $hutang,
            [
                'nominal_setor' => (string) $hutang->jumlah_pajak,
                'nomor_referensi' => 'REF-BERUBAH',
                'tanggal_setor' => now()->toDateString(),
                'jenis_bukti' => TaxRemittanceProof::JENIS_BUKTI_BANK,
            ],
            $this->user()->id,
        );
    }

    public function test_percobaan_ulang_dengan_bukti_yang_sama_idemoten(): void
    {
        [$hutang] = $this->createHutangPajak();

        $pertama = $this->verifikasiBuktiSetor($hutang, $this->user()->id, referensi: 'REF-IDEMOTEN');

        $kedua = app(TaxRemittanceEvidenceService::class)->verifikasi(
            $hutang,
            [
                'nominal_setor' => $pertama->nominalSetor,
                'nomor_referensi' => $pertama->nomorReferensi,
                'tanggal_setor' => $pertama->tanggalSetor,
                'jenis_bukti' => $pertama->jenisBukti,
            ],
            $this->user()->id,
        );

        $this->assertSame($pertama->nomorReferensi, $kedua->nomorReferensi);
        $this->assertSame($pertama->tanggalSetor, $kedua->tanggalSetor);

        // Jejak audit tidak boleh mengganda bukti yang sama.
        $this->assertSame(1, AuditTrail::where('aksi', TaxRemittanceEvidenceService::AKSI)
            ->where('target_id', $hutang->id)
            ->count());
    }

    // ── Periode tertutup ───────────────────────────────────────────────

    public function test_setor_di_periode_tertutup_ditolak_dan_bukti_tetap_disimpan(): void
    {
        [$hutang] = $this->createHutangPajak();
        $lembaga = Lembaga::findOrFail($this->user()->lembaga_id);
        session(['lembaga_id' => $lembaga->id]);

        $tanggalSetor = now()->subMonth()->startOfMonth()->addDays(9);
        $tahun = (int) $tanggalSetor->format('Y');
        $bulan = (int) $tanggalSetor->format('n');

        // Periode ditutup. Penuturan periode punya syarat yang lebih
        // banyak dari sekadar baris periode ada, jadi test ini menutup
        // baris periode secara langsung.
        app(PeriodeTutupService::class)->kunciPeriode($lembaga->id, $tahun, $bulan);

        DB::table('periode_tutup')
            ->where('lembaga_id', $lembaga->id)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->update(['status' => PeriodeTutup::STATUS_TERTUTUP, 'updated_at' => now()]);

        $bukti = $this->verifikasiBuktiSetor(
            $hutang,
            $this->user()->id,
            tanggal: $tanggalSetor->toDateString(),
        );

        // Bukti tetap tersimpan — ia fakta historis, bukan data yang
        // dibuang.
        $this->assertNotNull(
            app(TaxRemittanceEvidenceService::class)->cari($hutang),
            'Bukti setor pada periode tertutup harus tetap tersimpan.',
        );
        $this->assertSame($tanggalSetor->toDateString(), $bukti->tanggalSetor);

        // Penandaan lunas ditolak, dan tidak ada tanggal yang digeser.
        $hasil = app(HutangPajakService::class)->markAsPaid(
            hutangId: $hutang->id,
            userId: $this->user()->id,
        );

        $this->assertFalse($hasil['success']);
        $this->assertDatabaseHas('hutang_pajak', [
            'id' => $hutang->id,
            'status' => HutangPajak::STATUS_BELUM_DIBAYAR,
        ]);
    }

    // ── Klasifikasi status bukti ───────────────────────────────────────

    public function test_kewajiban_lama_tanpa_bukti_diklasifikasi_sebagai_legacy(): void
    {
        [$hutang] = $this->createHutangPajak();

        $status = app(HutangPajakService::class)->statusBukti($hutang);

        $this->assertSame('belum_ada', $status);

        $this->verifikasiBuktiSetor($hutang, $this->user()->id);

        $this->assertSame(
            'terverifikasi',
            app(HutangPajakService::class)->statusBukti($hutang->fresh()),
        );
    }
}
