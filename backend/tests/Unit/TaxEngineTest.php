<?php

namespace Tests\Unit;

use App\Exceptions\TaxEngineException;
use App\Exceptions\TaxRuleActivationException;
use App\Exceptions\TaxRuleNotActiveException;
use App\Exceptions\TaxRuleNotFoundException;
use App\Exceptions\TaxRuleOverlapException;
use App\Services\Keuangan\InMemoryTaxRuleRepository;
use App\Services\Keuangan\TaxAngka;
use App\Services\Keuangan\TaxBracket;
use App\Services\Keuangan\TaxCalculationRequest;
use App\Services\Keuangan\TaxConfigurationService;
use App\Services\Keuangan\TaxEngine;
use App\Services\Keuangan\TaxRule;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Batch C.3B-05 — mesin pajak terpadu dan konfigurasi.
 *
 * Seluruh tarif, bracket, dan tanggal dalam test ini **sintetis**.
 * Angka di sini sengaja dibuat bulat agar mudah dihitung tangan, dan
 * tidak pernah dimaksudkan sebagai tarif pajak yang berlaku — test ini
 * hanya membuktikan determinisme, presisi, dan sifat fail-closed mesin,
 * bukan kebenaran hukum pajak apa pun.
 */
class TaxEngineTest extends TestCase
{
    private const TENANT = 'lembaga-uji';

    // ─────────────────────────────────────────────────────────────────────
    public function test_menghitung_pajak_marginal_dengan_braket_sintetis(): void
    {
        $rule = $this->aturan([
            ['60000000.00', '5'],
            [null, '35'],
        ]);

        $hasil = (new TaxEngine)->hitung($this->permintaan('1000000.00'), $rule);

        // DPP = 50% x 1.000.000 = 500.000; bracket pertama 5%.
        $this->assertSame('500000.00', $hasil->dpp);
        $this->assertSame('25000.00', $hasil->jumlahPajak);
        $this->assertSame('IDR', $hasil->mataUang);
        $this->assertSame($rule->id, $hasil->ruleId);
        $this->assertSame(1, $hasil->versiRule);
        $this->assertSame('synthetic-evidence-1', $hasil->evidenceReference);
    }

    public function test_bracket_marginal_hanya_mengena_pada_potongan_dpp_yang_masuk_bracket(): void
    {
        $rule = $this->aturan([
            ['60000000.00', '5'],
            ['250000000.00', '15'],
            [null, '25'],
        ]);

        // DPP = 50% x 200.000.000 = 100.000.000 -> melewati bracket pertama.
        $hasil = (new TaxEngine)->hitung($this->permintaan('200000000.00'), $rule);

        // 60.000.000 x 5% = 3.000.000 ; 40.000.000 x 15% = 6.000.000
        $this->assertSame('100000000.00', $hasil->dpp);
        $this->assertSame('9000000.00', $hasil->jumlahPajak);
        $this->assertCount(2, $hasil->bracketTerpakai);
        $this->assertSame('60000000.00', $hasil->bracketTerpakai[0]['batas_atas']);
        $this->assertSame('40000000.00', $hasil->bracketTerpakai[1]['basis_bracket']);
    }

    public function test_dasar_pajak_menentukan_dpp_bukan_besar_pajak(): void
    {
        $rule = $this->aturan([[null, '10']], dasarPersen: '25');

        $hasil = (new TaxEngine)->hitung($this->permintaan('800000.00'), $rule);

        $this->assertSame('200000.00', $hasil->dpp);
        $this->assertSame('20000.00', $hasil->jumlahPajak);
    }

    public function test_tarif_efektif_hanya_informasional_dan_tidak_menghitung_ulang(): void
    {
        $rule = $this->aturan([[null, '5']]);

        $hasil = (new TaxEngine)->hitung($this->permintaan('1000000.00'), $rule);

        $this->assertSame('2.5000000', $hasil->tarifEfektifPersen);
        $this->assertSame(
            'informational_over_nilai_dasar',
            $hasil->metadataAudit['semantik_tarif_efektif'],
        );
        // Nilai pajak tidak boleh sama dengan hasil perkalian tarif efektif.
        $this->assertNotSame('25000.00', $hasil->tarifEfektifPersen);
    }

    public function test_jejak_pembulatan_mencatat_nilai_mentah_dan_akhir(): void
    {
        $rule = $this->aturan([[null, '5']]);

        $hasil = (new TaxEngine)->hitung($this->permintaan('1000000.00'), $rule);

        $langkah = [];

        foreach ($hasil->jejakPembulatan as $item) {
            $langkah[$item['langkah']] = $item;
        }

        $this->assertSame('500000.000000000000', $langkah['dasar_kena_pajak']['nilai_mentah']);
        $this->assertSame('500000.00', $langkah['dasar_kena_pajak']['nilai_akhir']);
        $this->assertSame('25000.000000000000', $langkah['pembulatan_akhir']['nilai_mentah']);
        $this->assertSame('25000.00', $langkah['pembulatan_akhir']['nilai_akhir']);
    }

    public function test_pembulatan_per_komponen_berbeda_dari_pembulatan_total(): void
    {
        // Tiga komponen masing-masing 0.0049, 0.0049, dan 0.0098 mentah.
        // Dibulatkan sendiri lalu dijumlahkan menjadi 0.01; dijumlahkan
        // dulu lalu dibulatkan menjadi 0.02.
        $braket = [['0.49', '1'], ['0.98', '1'], [null, '1']];

        $total = (new TaxEngine)->hitung(
            $this->permintaan('1.96'),
            $this->aturan($braket, lingkup: TaxRule::LINGKUP_PEMBULATAN_TOTAL, dasarPersen: '100'),
        );

        $perKomponen = (new TaxEngine)->hitung(
            $this->permintaan('1.96'),
            $this->aturan($braket, lingkup: TaxRule::LINGKUP_PEMBULATAN_PER_KOMPONEN, dasarPersen: '100'),
        );

        $this->assertSame('0.02', $total->jumlahPajak);
        $this->assertSame('0.01', $perKomponen->jumlahPajak);
    }

    // ── Gerbang fail-closed ─────────────────────────────────────────────

    public function test_menolak_nilai_dasar_berupa_float(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->permintaan(1000.0);
    }

    public function test_menolak_nilai_dasar_negatif(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->permintaan('-1.00');
    }

    public function test_menolak_nilai_dasar_lebih_dari_batas_kolom(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->permintaan('100000000000000000000.00');
    }

    public function test_menolak_aturan_yang_belum_aktif(): void
    {
        foreach ([TaxRule::STATUS_DRAFT, TaxRule::STATUS_VERIFIED, TaxRule::STATUS_RETIRED] as $status) {
            $rule = $this->aturan([[null, '5']], status: $status);

            try {
                (new TaxEngine)->hitung($this->permintaan('1000000.00'), $rule);
                $this->fail('Aturan berstatus '.$status.' seharusnya ditolak.');
            } catch (TaxRuleNotActiveException $e) {
                $this->assertStringContainsString($status, $e->getMessage());
            }
        }
    }

    public function test_menolak_tenant_atau_kategori_yang_tidak_cocok(): void
    {
        $rule = $this->aturan([[null, '5']]);

        $this->expectException(TaxEngineException::class);

        (new TaxEngine)->hitung(
            new TaxCalculationRequest(
                'tenant-lain',
                'evt-1',
                'pph21',
                'bukan_pegawai',
                '1000000.00',
                '2026-03-10',
                '2026-03-10T10:00:00+07:00',
            ),
            $rule,
        );
    }

    public function test_menolak_versi_kebijakan_yang_tidak_cocok(): void
    {
        $rule = $this->aturan([[null, '5']]);

        $this->expectException(TaxEngineException::class);

        (new TaxEngine)->hitung($this->permintaan('1000000.00', versiKebijakan: 2), $rule);
    }

    // ── Konfigurasi: resolusi, siklus hidup, tanpa fallback global ─────

    public function test_resolve_memakai_tanggal_ekonomi_bukan_waktu_sekarang(): void
    {
        $layanan = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        $layanan->daftarkan($this->aturan(
            [['60000000.00', '5'], [null, '35']],
            id: 'rule-2026-a',
            berlakuSejak: '2026-01-01',
            berlakuSampai: '2026-06-30',
        ));
        $layanan->daftarkan($this->aturan(
            [['60000000.00', '10'], [null, '35']],
            id: 'rule-2026-b',
            berlakuSejak: '2026-07-01',
            berlakuSampai: null,
        ));

        $this->assertSame('rule-2026-a', $layanan->resolve(self::TENANT, 'pph21', 'bukan_pegawai', '2026-03-10')->id);
        $this->assertSame('rule-2026-b', $layanan->resolve(self::TENANT, 'pph21', 'bukan_pegawai', '2026-08-10')->id);
    }

    public function test_tidak_ada_fallback_global_saat_aturan_tidak_ada(): void
    {
        $layanan = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        $this->expectException(TaxRuleNotFoundException::class);

        $layanan->resolve(self::TENANT, 'pph21', 'bukan_pegawai', '2026-03-10');
    }

    public function test_aturan_terverifikasi_tanpa_aktivasi_tidak_dapat_dihitung(): void
    {
        $layanan = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        $layanan->daftarkan($this->aturan(
            [['60000000.00', '5'], [null, '35']],
            status: TaxRule::STATUS_VERIFIED,
        ));

        $this->expectException(TaxRuleNotFoundException::class);

        $layanan->hitung($this->permintaan('1000000.00'));
    }

    public function test_aktivasi_menolak_tanpa_bukti_dan_tanpa_otorisasi(): void
    {
        $layanan = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        $draft = $this->aturan([[null, '5']], status: TaxRule::STATUS_DRAFT);

        try {
            $layanan->aktifkan($draft);
            $this->fail('Aktivasi aturan draft seharusnya ditolak.');
        } catch (TaxRuleActivationException $e) {
            $this->assertStringContainsString('verified', $e->getMessage());
        }

        $tanpaBukti = $this->aturan(
            [[null, '5']],
            status: TaxRule::STATUS_VERIFIED,
            evidenceReference: '',
            authorizedBy: '',
            authorizedAt: '',
        );

        try {
            $layanan->aktifkan($tanpaBukti);
            $this->fail('Aktivasi tanpa bukti seharusnya ditolak.');
        } catch (TaxRuleActivationException $e) {
            $this->assertStringContainsString('referensi bukti', $e->getMessage());
        }
    }

    public function test_aktivasi_berhasil_dengan_bukti_dan_otorisasi(): void
    {
        $layanan = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        $aktif = $layanan->aktifkan($this->aturan(
            [['60000000.00', '5'], [null, '35']],
            status: TaxRule::STATUS_VERIFIED,
        ));

        $this->assertSame(TaxRule::STATUS_ACTIVE, $aktif->status);

        $hasil = $layanan->hitung($this->permintaan('1000000.00'));

        $this->assertSame('25000.00', $hasil->jumlahPajak);
        $this->assertSame('active', $hasil->statusRule);
    }

    public function test_versi_aturan_yang_tumpang_tindih_ditolak(): void
    {
        $layanan = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        $layanan->daftarkan($this->aturan(
            [[null, '5']],
            id: 'rule-1',
            berlakuSejak: '2026-01-01',
            berlakuSampai: '2026-12-31',
        ));

        $this->expectException(TaxRuleOverlapException::class);

        $layanan->daftarkan($this->aturan(
            [[null, '10']],
            id: 'rule-2',
            berlakuSejak: '2026-06-01',
            berlakuSampai: '2027-05-31',
        ));
    }

    public function test_aturan_ditarik_tidak_lagi_berlaku_pada_tanggal_nanti(): void
    {
        $layanan = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        $rule = $layanan->aktifkan($this->aturan(
            [['60000000.00', '5'], [null, '35']],
            id: 'rule-1',
            status: TaxRule::STATUS_VERIFIED,
            berlakuSejak: '2026-01-01',
            berlakuSampai: '2026-12-31',
        ));

        $layanan->tarik($rule);

        $this->expectException(TaxRuleNotFoundException::class);

        $layanan->resolve(self::TENANT, 'pph21', 'bukan_pegawai', '2026-06-01');
    }

    public function test_perubahan_konfigurasi_tidak_mengubah_hasil_tanggal_lampau(): void
    {
        $layanan = new TaxConfigurationService(new InMemoryTaxRuleRepository);

        $layanan->daftarkan($this->aturan(
            [['60000000.00', '5'], [null, '35']],
            id: 'rule-2026-a',
            berlakuSejak: '2026-01-01',
            berlakuSampai: '2026-06-30',
        ));
        $layanan->daftarkan($this->aturan(
            [['60000000.00', '10'], [null, '35']],
            id: 'rule-2026-b',
            berlakuSejak: '2026-07-01',
            berlakuSampai: null,
        ));

        $lama = $layanan->hitung($this->permintaan('1000000.00', tanggal: '2026-03-10'));

        // Aturan untuk periode yang sama tidak pernah ditulis ulang;
        // hasil masa lalu tetap memakai versi yang berlaku saat itu.
        $this->assertSame('25000.00', $lama->jumlahPajak);
        $this->assertSame('rule-2026-a', $lama->ruleId);
    }

    public function test_braket_tidak_berurut_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TaxBracket::dariDaftar([['100.00', '5'], ['50.00', '15']]);
    }

    public function test_pembulatan_setengah_ke_atas_dan_ke_bawah(): void
    {
        $this->assertSame('0.01', TaxAngka::bulat('0.005', 2, TaxAngka::MOD_HALF_UP));
        $this->assertSame('0.00', TaxAngka::bulat('0.0049', 2, TaxAngka::MOD_HALF_UP));
        $this->assertSame('0.00', TaxAngka::bulat('0.005', 2, TaxAngka::MOD_DOWN));
        $this->assertSame('0.01', TaxAngka::bulat('0.005', 2, TaxAngka::MOD_UP));
    }

    // ── Pembantu ────────────────────────────────────────────────────────

    /**
     * @param  array<int, array{0: ?string, 1: string}>  $braket
     */
    private function aturan(
        array $braket,
        string $id = 'rule-uji-1',
        string $status = TaxRule::STATUS_ACTIVE,
        string $berlakuSejak = '2026-01-01',
        ?string $berlakuSampai = null,
        string $dasarPersen = '50',
        string $lingkup = TaxRule::LINGKUP_PEMBULATAN_TOTAL,
        ?string $evidenceReference = 'synthetic-evidence-1',
        ?string $authorizedBy = 'synthetic-reviewer',
        ?string $authorizedAt = '2026-01-01T09:00:00+07:00',
    ): TaxRule {
        return new TaxRule(
            id: $id,
            tenantId: self::TENANT,
            jenisPajak: 'pph21',
            kategoriPajak: 'bukan_pegawai',
            versi: 1,
            status: $status,
            berlakuSejak: $berlakuSejak,
            berlakuSAMPAI: $berlakuSampai,
            brackets: TaxBracket::dariDaftar($braket),
            dasarPersen: $dasarPersen,
            modePembulatan: TaxAngka::MOD_HALF_UP,
            skalaPembulatan: TaxAngka::SCALA_UANG,
            lingkupPembulatan: $lingkup,
            mataUang: 'IDR',
            evidenceReference: $evidenceReference,
            authorizedBy: $authorizedBy,
            authorizedAt: $authorizedAt,
            catatan: 'Tarif sintetis untuk keperluan uji mesin; bukan tarif pajak yang berlaku.',
        );
    }

    private function permintaan(
        mixed $nilaiDasar,
        ?int $versiKebijakan = null,
        string $tanggal = '2026-03-10',
    ): TaxCalculationRequest {
        return new TaxCalculationRequest(
            tenantId: self::TENANT,
            eventId: 'evt-uji-1',
            jenisPajak: 'pph21',
            kategoriPajak: 'bukan_pegawai',
            nilaiDasar: $nilaiDasar,
            tanggalEkonomi: $tanggal,
            dihitungPada: $tanggal.'T10:00:00+07:00',
            versiKebijakan: $versiKebijakan,
        );
    }
}
