<?php

namespace Tests\Feature;

use App\Exceptions\TaxRuleActivationException;
use App\Exceptions\TaxRuleNotFoundException;
use App\Models\Coa;
use App\Models\HutangPajak;
use App\Models\LedgerEntry;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\InMemoryTaxRuleRepository;
use App\Services\Keuangan\TaxAngka;
use App\Services\Keuangan\TaxBracket;
use App\Services\Keuangan\TaxCalculationRequest;
use App\Services\Keuangan\TaxConfigurationService;
use App\Services\Keuangan\TaxRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\AktorUji;
use Tests\TestCase;

/**
 * Batch C.3B — C3B-06: gerbang bukti (evidence gate).
 *
 * Gerbang bukti Batch C.3B belum terpenuhi: tidak satu pun aturan pajak
 * punya bukti yang sudah diverifikasi dan diotorisasi. Karena itu **tidak
 * ada** perhitungan pajak baru yang boleh diaktifkan.
 *
 * Yang dibuktikan di sini:
 *
 * - Resolusi aturan gagal tertutup (fail-closed) untuk semua jenis dan
 *   kategori pajak — tidak ada tarif bawaan yang diam-diam dipakai.
 * - Aturan baru tidak bisa diaktifkan tanpa bukti dan otorisasi.
 * - Jalur legacy PPh 21 (yang sudah teruji dan dipakai produksi) **tetap
 *   menghitung** dan tidak dialihkan ke mesin baru.
 * - Buku besar dan subledger memakai angka pajak yang sama persis untuk
 *   satu event ekonomi yang sama.
 *
 * Yang **tidak** dibuktikan (dan memang belum boleh dikerjakan): rumus
 * PPN factur, klasifikasi PPN honor, pembukuan PPN di subledger, serta
 * reversal/adjustment pajak. Semua itu butuh bukti kebijakan yang belum
 * ada — lihat `QA/TAX_EVIDENCE_GATE_IMPLEMENTATION_REPORT.md`.
 */
class TaxEvidenceGateTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const USER_ID = AktorUji::ID;

    private const TENANT = '00000000-0000-4000-8000-00000000c3b1';

    // ─── Gerbang bukti pada mesin baru ───────────────────────────────────

    public function test_resolusi_aturan_gagal_tertutup_bila_tidak_ada_aturan_untuk_tenant(): void
    {
        $konfigurasi = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        $this->expectException(TaxRuleNotFoundException::class);
        $this->expectExceptionMessageMatches('/Tidak ada aturan pajak/i');

        $konfigurasi->resolve(self::TENANT, 'pph21', 'bukan_pegawai', '2026-03-05');
    }

    public function test_tidak_ada_aturan_pajak_aktif_yang_tersimpan(): void
    {
        $repository = new InMemoryTaxRuleRepository;

        $this->assertSame([], $repository->untuk(self::TENANT, 'pph21', 'bukan_pegawai'));
        $this->assertSame([], $repository->untuk(self::TENANT, 'ppn', 'factur'));
        $this->assertSame([], $repository->untuk(self::TENANT, 'ppn', 'honor'));
    }

    public function test_kategori_ppn_factur_dan_honor_gagal_tertutup_tanpa_aturan_terverifikasi(): void
    {
        $konfigurasi = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        foreach (['factur', 'honor'] as $kategori) {
            try {
                $konfigurasi->hitung(new TaxCalculationRequest(
                    tenantId: self::TENANT,
                    eventId: 'event-'.$kategori,
                    jenisPajak: 'ppn',
                    kategoriPajak: $kategori,
                    nilaiDasar: '1000000.00',
                    tanggalEkonomi: '2026-03-05',
                    dihitungPada: '2026-03-05 09:00:00',
                ));
                $this->fail('Perhitungan PPN kategori "'.$kategori.'" seharusnya gagal tertutup.');
            } catch (TaxRuleNotFoundException $e) {
                $this->assertStringContainsString('ppn', $e->getMessage());
                $this->assertStringContainsString($kategori, $e->getMessage());
            }
        }
    }

    public function test_aturan_baru_tidak_bisa_diaktifkan_tanpa_bukti_dan_otorisasi(): void
    {
        $repository = new InMemoryTaxRuleRepository;
        $konfigurasi = new TaxConfigurationService($repository);

        $draft = $this->aturanUji('rule-uji-1', TaxRule::STATUS_DRAFT);

        $konfigurasi->daftarkan($draft);

        // Status draft tidak bisa dipakai menghitung.
        try {
            $konfigurasi->hitung(new TaxCalculationRequest(
                tenantId: self::TENANT,
                eventId: 'event-draft',
                jenisPajak: 'ppn',
                kategoriPajak: 'factur',
                nilaiDasar: '1000000.00',
                tanggalEkonomi: '2026-03-05',
                dihitungPada: '2026-03-05 09:00:00',
            ));
            $this->fail('Aturan berstatus draft seharusnya tidak bisa dipakai menghitung.');
        } catch (TaxRuleNotFoundException $e) {
            $this->assertStringContainsString('tidak berstatus aktif', $e->getMessage());
        }

        // Aktivasi dari status draft ditolak.
        try {
            $konfigurasi->aktifkan($draft);
            $this->fail('Aturan berstatus draft tidak boleh diaktifkan.');
        } catch (TaxRuleActivationException $e) {
            $this->assertStringContainsString('verified', $e->getMessage());
        }

        // Aturan draft yang tetap di repository tidak berubah statusnya.
        $tersimpan = $repository->untuk(self::TENANT, 'ppn', 'factur');
        $this->assertCount(1, $tersimpan);
        $this->assertSame(TaxRule::STATUS_DRAFT, $tersimpan[0]->status);
    }

    public function test_aturan_verifikasi_tanpa_otorisasi_tidak_bisa_diaktifkan(): void
    {
        $konfigurasi = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        $verified = $this->aturanUji('rule-uji-2', TaxRule::STATUS_VERIFIED);

        $this->expectException(TaxRuleActivationException::class);
        $this->expectExceptionMessageMatches('/referensi bukti/i');

        $konfigurasi->aktifkan($verified);
    }

    public function test_aturan_verifikasi_dengan_bukti_tanpa_otorisasi_tidak_bisa_diaktifkan(): void
    {
        $konfigurasi = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        // Bukti ada, otorisasi belum.
        $verified = $this->aturanUji(
            'rule-uji-3',
            TaxRule::STATUS_VERIFIED,
            evidence: 'bukti-uji',
        );

        try {
            $konfigurasi->aktifkan($verified);
            $this->fail('Aturan tanpa otorisasi tidak boleh diaktifkan.');
        } catch (TaxRuleActivationException $e) {
            $this->assertStringContainsString('otorisasi', $e->getMessage());
        }
    }

    // ─── Jalur legacy tetap hidup ────────────────────────────────────────

    public function test_jalur_legacy_pph21_tetap_menghitung_dan_tidak_dialihkan(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        $jurnal = app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $this->assertNotNull($jurnal, 'Jurnal akrual beban honor harus tetap terbentuk.');

        // Kredit Utang PPh 21 di buku besar. Jurnal akrual punya beberapa
        // baris kredit, jadi yang diambil hanya kredit ke akun 2102.
        $kreditPph = (float) $jurnal->details()
            ->where('coa_id', $this->coa('2102')->id)
            ->where('kredit', '>', 0)
            ->get()
            ->sum('kredit');

        $this->assertEqualsWithDelta(50_000.0, $kreditPph, 0.01);

        // Subledger kewajiban memakai angka yang sama persis.
        $hutang = HutangPajak::withoutGlobalScope('lembaga')
            ->where('ledger_entry_id', $entry->id)
            ->first();

        $this->assertNotNull($hutang, 'Kewajiban PPh 21 harus ada di subledger.');
        $this->assertEqualsWithDelta(50_000.0, (float) $hutang->jumlah_pajak, 0.01);
        $this->assertSame(
            HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI,
            $hutang->jenis_pajak,
            'Jenis pajak legacy harus tetap PPh 21 bukan pegawai.'
        );
    }

    public function test_buku_besar_dan_subledger_memakai_nomor_pajak_yang_sama_persis(): void
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_234_567, 61_728);

        $jurnal = app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $kreditPph = $jurnal->details()
            ->where('coa_id', $this->coa('2102')->id)
            ->where('kredit', '>', 0)
            ->get()
            ->sum('kredit');

        $hutang = HutangPajak::withoutGlobalScope('lembaga')
            ->where('ledger_entry_id', $entry->id)
            ->firstOrFail();

        $this->assertSame(
            bcsub((string) $kreditPph, '0', 2),
            bcsub((string) $hutang->jumlah_pajak, '0', 2),
            'Nominal pajak di buku besar dan subledger harus identik, bukan hanya mendekati.'
        );
    }

    // ─── Helper ───────────────────────────────────────────────────────────

    /**
     * Akun berdasarkan kode pada lemma aktif.
     */
    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }

    /**
     * Aturan pajak sintetis untuk uji gerbang. Nilainya **tidak** berasal
     * dari kebijakan pajak apa pun — purpose-nya hanya membuktikan bahwa
     * aturan tanpa bukti/otorisasi tidak bisa dipakai atau diaktifkan.
     */
    private function aturanUji(
        string $id,
        string $status,
        ?string $evidence = null,
        ?string $authorizedBy = null,
    ): TaxRule {
        return new TaxRule(
            id: $id,
            tenantId: self::TENANT,
            jenisPajak: 'ppn',
            kategoriPajak: 'factur',
            versi: 1,
            status: $status,
            berlakuSejak: '2026-01-01',
            berlakuSAMPAI: null,
            brackets: TaxBracket::dariDaftar([
                ['50000000.00', '5.0000000'],
                [null, '11.0000000'],
            ]),
            dasarPersen: '100.0000000',
            modePembulatan: TaxAngka::MOD_HALF_UP,
            skalaPembulatan: 2,
            lingkupPembulatan: TaxRule::LINGKUP_PEMBULATAN_TOTAL,
            mataUang: 'IDR',
            evidenceReference: $evidence,
            authorizedBy: $authorizedBy,
            authorizedAt: $authorizedBy === null ? null : '2026-03-01 10:00:00',
        );
    }
}
