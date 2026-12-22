<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Models\Penugasan;
use App\Models\SiklusAkreditasi;
use App\Models\TenagaAhli;
use App\Services\Keuangan\AccountingService;
use App\Services\Keuangan\AkunKasService;
use App\Services\Keuangan\BuktiPotongService;
use App\Services\Keuangan\HonorEntitlementService;
use App\Services\Keuangan\PenutupanTahunService;
use App\Services\Keuangan\PeriodeTutupService;
use App\Services\Keuangan\SettlementJournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\AktorUji;
use Tests\TestCase;

/**
 * Batch AF — Critical Accounting Finalization.
 *
 * Test ini menutup celah integritas yang tidak punya coverage sama
 * sebelumnya. Setiap test proving-kan satuinvariant:
 *
 *   - AF-06.1  tahun buku yang sudah ditutup tahunan tidak boleh bisa
 *              dibuka kembali lewat endpoint buka-kembali bulanan.
 *   - AF-06.2  klasifikasi akun COA yang sudah punya riwayat jurnal tidak
 *              boleh diubah diam-diam (jenis/kelompok/kode).
 *   - AF-02.3  klasifikasi kas/bank mengikuti penunjuk eksplisit lembaga;
 *              konvensi kode warisan hanya dilaporkan, bukan disamarkan.
 *   - AF-05.1  bukti potong (BP21) dan pembatalan entitlement memakai
 *              bukti kas keluar, bukan sekadar flag persetujuan.
 *   - AF-02.1  arah kalender tahun buku 1 Januari – 31 Desember dipakai
 *              sebagai default, dan penyimpangan dari kalender penuh
 *              diumumkan.
 *   - AF-02.2  akun ekuitas tujuan yang sudah memuat hasil tahun buku
 *              ditolak — menutupnya lagi akan menghitung laba dua kali.
 *   - AF-02.4  aktor penutup harus anggota lembaga dan tidak boleh
 *              dipalsukan.
 */
class BatchAfAccountingFinalizationTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const TAHUN = 2025;

    private const AKTOR = AktorUji::ID;

    // ═══════════════════════════════════════════════════════════════════
    // AF-06.1 — Penutupan tahunan tidak boleh ditembus dari reopen bulanan
    // ═══════════════════════════════════════════════════════════════════

    public function test_tahun_buku_yang_sudah_ditutup_tahunan_tidak_bisa_dibuka_kembali(): void
    {
        $this->makeLembaga('Lembaga AF Reopen');
        $this->makeStandardCoa();
        $this->makeCoa('3102', 'Laba Ditahan', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);

        $this->buatJurnal('2025-11-10', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2025-11-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);

        $tutupNovember = app(PeriodeTutupService::class)->tutup(self::TAHUN, 11, self::AKTOR, 'Tutup bulanan November.');
        $this->assertTrue($tutupNovember['success'], (string) ($tutupNovember['error'] ?? ''));

        $tutupTahun = app(PenutupanTahunService::class)->tutupTahun([
            'tahun' => self::TAHUN,
            'periode_awal' => '2025-11-01',
            'periode_akhir' => '2025-12-31',
            'tanggal' => '2025-12-31',
            'userId' => self::AKTOR,
            'pemetaan_ekuitas' => [$this->coa('3102')->id => 2_000_000],
        ]);

        $this->assertTrue($tutupTahun['success'], json_encode($tutupTahun['blocker'] ?? [], JSON_UNESCAPED_UNICODE));

        // Buka kembali bulan penutup: harus ditolak.
        $buka = app(PeriodeTutupService::class)->bukaKembali(self::TAHUN, 12, self::AKTOR, 'Coba buka kembali.');

        $this->assertFalse($buka['success'], 'Tahun buku yang sudah ditutup tahunan tidak boleh bisa dibuka kembali.');
        $this->assertStringContainsString('sudah ditutup', (string) $buka['error']);

        // Bulan lain di tahun yang sama juga tidak boleh bisa dibuka.
        $bukaNovember = app(PeriodeTutupService::class)->bukaKembali(self::TAHUN, 11, self::AKTOR, 'Coba buka November.');
        $this->assertFalse($bukaNovember['success'], 'Bulan lain di tahun buku tertutup juga tidak boleh dibuka.');
    }

    public function test_tahun_buku_tanpa_hasil_yang_sudah_ditutup_tahunan_tidak_bisa_dibuka_kembali(): void
    {
        $this->makeLembaga('Lembaga AF Reopen Tanpa Hasil');
        $this->makeStandardCoa();

        $tutupTahun = app(PenutupanTahunService::class)->tutupTahun([
            'tahun' => self::TAHUN,
            'periode_awal' => '2025-12-01',
            'periode_akhir' => '2025-12-31',
            'tanggal' => '2025-12-31',
            'userId' => self::AKTOR,
        ]);

        $this->assertTrue($tutupTahun['success'], json_encode($tutupTahun['blocker'] ?? [], JSON_UNESCAPED_UNICODE));
        $this->assertTrue((bool) ($tutupTahun['tanpa_jurnal'] ?? false), 'Tahun tanpa hasil tidak boleh menghasilkan jurnal isi nol.');

        $buka = app(PeriodeTutupService::class)->bukaKembali(self::TAHUN, 12, self::AKTOR, 'Coba buka kembali.');

        $this->assertFalse($buka['success'], 'Tahun tanpa hasil yang sudah ditutup tahunan juga tidak boleh dibuka kembali.');
        $this->assertStringContainsString('sudah ditutup', (string) $buka['error']);
    }

    // ═══════════════════════════════════════════════════════════════════
    // AF-04 — Jurnal di dalam tahun buku yang sudah ditutup tahunan
    // ═══════════════════════════════════════════════════════════════════

    public function test_jurnal_bertanggal_di_tahun_buku_yang_sudah_ditutup_tahunan_ditolak(): void
    {
        $this->makeLembaga('Lembaga AF Posting Finale');
        $this->makeStandardCoa();
        $this->makeCoa('3102', 'Laba Ditahan', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);

        $this->buatJurnal('2025-11-10', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2025-11-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);

        $tutupNovember = app(PeriodeTutupService::class)->tutup(self::TAHUN, 11, self::AKTOR, 'Tutup bulanan November.');
        $this->assertTrue($tutupNovember['success'], (string) ($tutupNovember['error'] ?? ''));

        $tutupTahun = app(PenutupanTahunService::class)->tutupTahun([
            'tahun' => self::TAHUN,
            'periode_awal' => '2025-11-01',
            'periode_akhir' => '2025-12-31',
            'tanggal' => '2025-12-31',
            'userId' => self::AKTOR,
            'pemetaan_ekuitas' => [$this->coa('3102')->id => 2_000_000],
        ]);

        $this->assertTrue($tutupTahun['success'], json_encode($tutupTahun['blocker'] ?? [], JSON_UNESCAPED_UNICODE));

        // Juni 2025 tidak terkunci bulanan — tapi tahun bukunya sudah
        // ditutup tahunan, jadi jurnal tanggal itu tidak boleh masuk.
        $hasil = app(AccountingService::class)->createJurnal([
            'details' => [
                ['coa_id' => $this->coa('1101')->id, 'debit' => 1_000_000, 'kredit' => 0, 'keterangan' => 'Uji AF'],
                ['coa_id' => $this->coa('4101')->id, 'debit' => 0, 'kredit' => 1_000_000, 'keterangan' => 'Uji AF'],
            ],
            'tanggal' => '2025-06-15',
            'keterangan' => 'Jurnal mundur ke tahun buku tertutup',
            'userId' => self::AKTOR,
        ]);

        $this->assertFalse($hasil['success'], 'Jurnal pada tahun buku yang sudah ditutup tahunan tidak boleh dicatat.');
        $this->assertStringContainsString('sudah ditutup', (string) ($hasil['error'] ?? ''));
    }

    // ═══════════════════════════════════════════════════════════════════
    // AF-06.2 — Klasifikasi COA berhistori tidak boleh ditulis ulang
    // ═══════════════════════════════════════════════════════════════════

    public function test_klasifikasi_akun_coa_yang_sudah_pakai_di_jurnal_tidak_bisa_diubah(): void
    {
        $this->makeLembaga('Lembaga AF COA');
        $this->makeStandardCoa();

        $kas = $this->coa('1101');
        $this->buatJurnal('2026-03-10', [['1101', 1_000_000, 0], ['4101', 0, 1_000_000]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sudah dipakai di jurnal umum');

        app(AccountingService::class)->updateCoa($kas->id, [
            'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR,
            'kelompok' => Coa::KELOMPOK_KREDIT,
        ]);
    }

    public function test_kode_akun_coa_yang_sudah_pakai_di_jurnal_tidak_bisa_diubah(): void
    {
        $this->makeLembaga('Lembaga AF COA Kode');
        $this->makeStandardCoa();

        $kas = $this->coa('1101');
        $this->buatJurnal('2026-03-10', [['1101', 1_000_000, 0], ['4101', 0, 1_000_000]]);

        $this->expectException(RuntimeException::class);

        app(AccountingService::class)->updateCoa($kas->id, ['kode' => '1199']);
    }

    public function test_klasifikasi_akun_coa_tanpa_riwayat_jurnal_tetap_bisa_diubah(): void
    {
        $this->makeLembaga('Lembaga AF COA Kosong');
        $this->makeStandardCoa();

        $kas = $this->coa('1105');

        $hasil = app(AccountingService::class)->updateCoa($kas->id, [
            'nama' => 'Piutang Usaha (dikelompokkan ulang)',
        ]);

        $this->assertNotNull($hasil, 'Akun tanpa riwayat jurnal harus tetap bisa diubah.');
        $this->assertSame('Piutang Usaha (dikelompokkan ulang)', (string) $hasil->nama);
    }

    // ═══════════════════════════════════════════════════════════════════
    // AF-02.3 — Klasifikasi kas/bank eksplisit per lembaga
    // ═══════════════════════════════════════════════════════════════════

    public function test_klasifikasi_kas_bank_mengikuti_penunjuk_eksplisit_lembaga(): void
    {
        $lembaga = $this->makeLembaga('Lembaga AF Kas');
        $this->makeStandardCoa();

        $bankEksplisit = $this->makeCoa('1199', 'Bank_OPERASI', Coa::JENIS_AKTIVA_LANCAR, Coa::KELOMPOK_DEBIT);
        $lembaga->forceFill(['default_bank_coa_id' => $bankEksplisit->id])->save();

        $sumber = app(AkunKasService::class)->sumberKlasifikasi($lembaga->id);

        $this->assertContains($bankEksplisit->id, $sumber['akun_eksplisit'], 'Akun yang ditunjuk lembaga harus jadi sumber eksplisit.');
        $this->assertSame(AkunKasService::SUMBER_KODE_WARISAN, $sumber['sumber'], 'Konvensi kode warisan masih menyumbang akun, jadi sumbernya harus disclosed.');
    }

    public function test_akun_kas_dengan_jenis_bukan_aktiva_lancar_ditolak_sebagai_kas(): void
    {
        $lembaga = $this->makeLembaga('Lembaga AF Kas Salah Jenis');
        $this->makeStandardCoa();

        // Akun "Bank" tapi jenisnya kewajiban — bukan aset likuid.
        $salah = $this->makeCoa('1198', 'Bank Lama', Coa::JENIS_KEWAJIBAN_LANCAR, Coa::KELOMPOK_KREDIT);
        $lembaga->forceFill(['default_bank_coa_id' => $salah->id])->save();

        $sumber = app(AkunKasService::class)->sumberKlasifikasi($lembaga->id);

        $this->assertNotContains($salah->id, $sumber['akun_eksplisit'], 'Akun kewajiban tidak boleh diklasifikasikan sebagai kas.');
        $this->assertCount(1, $sumber['akun_ditolak'], 'Akun yang ditolak harus dilaporkan beserta alasannya.');
        $this->assertStringContainsString('aktiva lancar', $sumber['akun_ditolak'][0]['alasan']);
    }

    public function test_akun_kas_milik_lembaga_lain_tidak_dipakai_sebagai_kas(): void
    {
        $lembaga = $this->makeLembaga('Lembaga AF Kas Milik Sendiri');
        $this->makeStandardCoa();

        // Akun kas milik lembaga lain, ditunjuk oleh lembaga aktif.
        $lembagaLain = $this->makeLembagaLain('Lembaga AF Lain');
        $milikLain = Coa::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'kode' => '1197',
            'nama' => 'Bank Lembaga Lain',
            'jenis' => Coa::JENIS_AKTIVA_LANCAR,
            'kelompok' => Coa::KELOMPOK_DEBIT,
            'is_aktif' => true,
            'urutan' => 0,
            'lembaga_id' => $lembagaLain->id,
        ]);

        $lembaga->forceFill(['default_bank_coa_id' => $milikLain->id])->save();

        $sumber = app(AkunKasService::class)->sumberKlasifikasi($lembaga->id);

        $this->assertNotContains($milikLain->id, $sumber['akun_eksplisit'], 'Akun milik lembaga lain tidak boleh jadi kas lembaga ini.');
        $this->assertStringContainsString('lembaga lain', $sumber['akun_ditolak'][0]['alasan']);
    }

    public function test_tanpa_konteks_lembaga_klasifikasi_kas_kosong(): void
    {
        app(AkunKasService::class);
        session()->forget('lembaga_id');

        $sumber = app(AkunKasService::class)->sumberKlasifikasi(null);

        $this->assertSame(AkunKasService::SUMBER_TAK_ADA, $sumber['sumber']);
        $this->assertSame([], $sumber['akun_eksplisit']);
        $this->assertCount(0, app(AkunKasService::class)->akunKasBank(null), 'Tanpa konteks lembaga tidak boleh ada akun kas yang dikembalikan.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // AF-05.1 — Bukti potong hanya untuk honor yang kasnya benar-benar keluar
    // ═══════════════════════════════════════════════════════════════════

    public function test_bukti_potong_tidak_mencakup_honor_yang_disetujui_tanpa_jurnal_settlement(): void
    {
        $siklus = $this->siklusUntukHonor();
        $entry = $this->entryHonor($siklus);

        // Pembayaran disetujui, tapi jurnal settlement (Bank Keluar) belum ada.
        $pembayaran = $this->buatPembayaranHonor($entry, PembayaranHonor::STATUS_DISETUJUI);

        $rekap = app(BuktiPotongService::class)->rekapPerTenagaAhli(now()->year, now()->month);

        $this->assertCount(0, $rekap, 'Honor yang pembayarannya belum keluar di bank tidak boleh masuk bukti potong.');

        // Control: begitu ada jurnal settlement, honor itu masuk bukti potong.
        $this->buatJurnalSettlement($pembayaran);

        $rekap = app(BuktiPotongService::class)->rekapPerTenagaAhli(now()->year, now()->month);

        $this->assertCount(1, $rekap, 'Honor dengan bukti kas keluar harus masuk bukti potong.');
    }

    public function test_bukti_potong_mencakup_honor_lunas_tanpa_request_pembayaran(): void
    {
        $siklus = $this->siklusUntukHonor();
        $this->entryHonor($siklus);

        $rekap = app(BuktiPotongService::class)->rekapPerTenagaAhli(now()->year, now()->month);

        $this->assertCount(1, $rekap, 'Entry honor tanpa request pembayaran tidak bisa dibantah, jadi tetap ikut seperti sebelumnya.');
    }

    public function test_pembatalan_entitlement_ditolak_bila_sudah_ada_jurnal_settlement(): void
    {
        $siklus = $this->siklusUntukHonor();
        $entry = $this->entryHonor($siklus, LedgerEntry::STATUS_BELUM_DIBAYAR);

        $pembayaran = $this->buatPembayaranHonor($entry, PembayaranHonor::STATUS_DISETUJUI);
        $this->buatJurnalSettlement($pembayaran);

        $hasil = app(HonorEntitlementService::class)->cancelEntitlement($entry, self::AKTOR, 'Uji pembatalan.');

        $this->assertFalse($hasil['success'], 'Entitlement dengan bukti kas keluar tidak boleh bisa dibatalkan.');
        $this->assertStringContainsString('sudah dibayar', (string) ($hasil['error'] ?? ''));
    }

    // ═══════════════════════════════════════════════════════════════════
    // AF-02.1 — Arah kalender tahun buku 1 Januari – 31 Desember
    // ═══════════════════════════════════════════════════════════════════

    public function test_pratinjau_penutupan_memakai_arah_kalender_bila_periode_tidak_ditentukan(): void
    {
        $this->makeLembaga('Lembaga AF Kalender');
        $this->makeStandardCoa();

        $pratinjau = app(PenutupanTahunService::class)->pratinjau([
            'tahun' => self::TAHUN,
            'userId' => self::AKTOR,
        ]);

        $this->assertSame('2025-01-01', $pratinjau['periode_awal']);
        $this->assertSame('2025-12-31', $pratinjau['periode_akhir']);
        $this->assertSame('2025-12-31', $pratinjau['tanggal']);
    }

    public function test_pratinjau_penutupan_memperingatkan_periode_yang_bukan_kalender_penuh(): void
    {
        $this->makeLembaga('Lembaga AF Kalender Sebagian');
        $this->makeStandardCoa();

        $pratinjau = app(PenutupanTahunService::class)->pratinjau([
            'tahun' => self::TAHUN,
            'periode_awal' => '2025-11-01',
            'periode_akhir' => '2025-12-31',
            'tanggal' => '2025-12-31',
            'userId' => self::AKTOR,
        ]);

        $peringatan = implode(' ', $pratinjau['peringatan']);

        $this->assertStringContainsString('tahun buku kalender penuh', $peringatan, 'Periode yang bukan kalender penuh harus diumumkan.');
    }

    public function test_pratinjau_penutupan_memperingatkan_riwayat_tutup_luar_kalender(): void
    {
        $this->makeLembaga('Lembaga AF Riwayat');
        $this->makeStandardCoa();

        // Tahun buku 2024 ditutup pada 30 Juni — di luar arah kalender.
        $tutup = app(PenutupanTahunService::class)->tutupTahun([
            'tahun' => 2024,
            'periode_awal' => '2024-06-01',
            'periode_akhir' => '2024-06-30',
            'tanggal' => '2024-06-30',
            'userId' => self::AKTOR,
        ]);

        $this->assertTrue($tutup['success'], json_encode($tutup['blocker'] ?? [], JSON_UNESCAPED_UNICODE));

        $pratinjau = app(PenutupanTahunService::class)->pratinjau([
            'tahun' => self::TAHUN,
            'userId' => self::AKTOR,
        ]);

        $peringatan = implode(' ', $pratinjau['peringatan']);

        $this->assertStringContainsString('2024', $peringatan, 'Riwayat tutup di luar kalender harus disclosed, bukan diubah.');
        $this->assertStringContainsString('2024-06-30', $peringatan);
    }

    // ═══════════════════════════════════════════════════════════════════
    // AF-02.2 — Akun ekuitas tujuan tidak boleh sudah memuat hasil tahun
    // ═══════════════════════════════════════════════════════════════════

    public function test_penutupan_ditolak_bila_akun_ekuitas_tujuan_sudah_memuat_hasil_tahun(): void
    {
        $this->makeLembaga('Lembaga AF Ganda');
        $this->makeStandardCoa();
        $labaDitahan = $this->makeCoa('3102', 'Laba Ditahan', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);

        $this->buatJurnal('2025-11-10', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2025-11-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);

        // Hasil tahun sudah dipindahkan manual ke akun modal.
        $this->buatJurnal('2025-11-20', [['1101', 2_000_000, 0], ['3102', 0, 2_000_000]]);

        $pratinjau = app(PenutupanTahunService::class)->pratinjau([
            'tahun' => self::TAHUN,
            'periode_awal' => '2025-11-01',
            'periode_akhir' => '2025-12-31',
            'tanggal' => '2025-12-31',
            'userId' => self::AKTOR,
            'pemetaan_ekuitas' => [$labaDitahan->id => 2_000_000],
        ]);

        $blocker = implode(' ', $pratinjau['blocker']);

        $this->assertFalse($pratinjau['siap'], 'Penutupan harus ditolak bila hasilnya sudah tercatat di akun modal.');
        $this->assertStringContainsString('dua kali', $blocker);
    }

    public function test_penutupan_dengan_akun_ekuitas_tujuan_bersih_tidak_diblokir_oleh_cek_ganda(): void
    {
        $this->makeLembaga('Lembaga AF Ganda Bersih');
        $this->makeStandardCoa();
        $labaDitahan = $this->makeCoa('3102', 'Laba Ditahan', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);

        $this->buatJurnal('2025-11-10', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2025-11-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);

        $pratinjau = app(PenutupanTahunService::class)->pratinjau([
            'tahun' => self::TAHUN,
            'periode_awal' => '2025-11-01',
            'periode_akhir' => '2025-12-31',
            'tanggal' => '2025-12-31',
            'userId' => self::AKTOR,
            'pemetaan_ekuitas' => [$labaDitahan->id => 2_000_000],
        ]);

        $blocker = implode(' ', $pratinjau['blocker']);

        $this->assertStringNotContainsString('dua kali', $blocker, 'Akun ekuitas tujuan yang bersih tidak boleh diblokir oleh cek ganda.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // AF-02.4 — Aktor penutup: anggota lembaga, tidak boleh dipalsukan
    // ═══════════════════════════════════════════════════════════════════

    public function test_penutupan_ditolak_bila_aktor_bukan_anggota_lembaga(): void
    {
        $this->makeLembaga('Lembaga AF Aktor');
        $this->makeStandardCoa();

        $asing = $this->makeAkunPenggunaLain('00000000-0000-0000-0000-00000000af01');

        $pratinjau = app(PenutupanTahunService::class)->pratinjau([
            'tahun' => self::TAHUN,
            'userId' => $asing,
        ]);

        $blocker = implode(' ', $pratinjau['blocker']);

        $this->assertStringContainsString('bukan anggota lembaga aktif', $blocker);
    }

    public function test_penutupan_ditolak_bila_aktor_berbeda_dari_pengguna_yang_masuk(): void
    {
        $this->makeLembaga('Lembaga AF Aktor Palsu');
        $this->makeStandardCoa();

        $aktorLain = $this->makeAktorAnggotaLembaga('00000000-0000-0000-0000-00000000af02');
        $this->actingAs(AkunPengguna::withoutGlobalScope('lembaga')->find(self::AKTOR), 'sanctum');

        $pratinjau = app(PenutupanTahunService::class)->pratinjau([
            'tahun' => self::TAHUN,
            'userId' => $aktorLain,
        ]);

        $blocker = implode(' ', $pratinjau['blocker']);

        $this->assertStringContainsString('harus sama dengan pengguna yang sedang masuk', $blocker);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    private function coa(string $kode): Coa
    {
        return Coa::withoutGlobalScope('lembaga')->where('kode', $kode)->firstOrFail();
    }

    /**
     * @param  array<int, array{0: string, 1: float, 2: float}>  $baris
     */
    private function buatJurnal(string $tanggal, array $baris): void
    {
        $details = array_map(fn (array $b) => [
            'coa_id' => $this->coa($b[0])->id,
            'debit' => $b[1],
            'kredit' => $b[2],
            'keterangan' => 'Uji AF',
        ], $baris);

        $hasil = app(AccountingService::class)->createJurnal([
            'details' => $details,
            'tanggal' => $tanggal,
            'keterangan' => 'Jurnal uji Batch AF',
            'userId' => self::AKTOR,
        ]);

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
    }

    private function siklusUntukHonor(): SiklusAkreditasi
    {
        $this->makeLembaga('Lembaga AF Honor');
        $this->makeStandardCoa();

        return $this->makeSiklus($this->makeFaskes());
    }

    private function entryHonor(SiklusAkreditasi $siklus, string $status = LedgerEntry::STATUS_LUNAS): LedgerEntry
    {
        $tenagaAhli = TenagaAhli::create([
            'id' => (string) Str::uuid(),
            'nomor_induk_surveior' => 'NIS-AF-'.Str::upper(Str::random(4)),
            'nama' => 'Surveior AF',
            'peran' => 'surveior',
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
        ]);

        $entry = LedgerEntry::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'penerima_tenaga_ahli_id' => $tenagaAhli->id,
            'tipe' => LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
            'status_pembayaran' => $status,
            'nominal_bruto' => 2_500_000,
            'potongan_ppn' => 0,
            'potongan_pph' => 62_500,
            'nominal_neto' => 2_437_500,
            'detail' => ['penerima_nama' => 'Surveior AF'],
            'created_at' => now(),
        ]);

        // Penugasan sebagai jejak audit entry honor (dipakai alur honor).
        Penugasan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tenaga_ahli_id' => $tenagaAhli->id,
            'jenis' => 'survei',
            'status' => 'selesai',
        ]);

        return $entry;
    }

    private function buatPembayaranHonor(LedgerEntry $entry, string $status): PembayaranHonor
    {
        $pembayaran = PembayaranHonor::create([
            'id' => (string) Str::uuid(),
            'nomor_pembayaran' => 'BYR/AF/'.Str::upper(Str::random(6)),
            'tanggal_pembayaran' => now()->toDateString(),
            'metode' => PembayaranHonor::METODE_TRANSFER,
            'total_nominal' => (float) $entry->nominal_neto,
            'status' => $status,
            'dibuat_oleh' => self::AKTOR,
            'disetujui_oleh' => self::AKTOR,
            'tanggal_disetujui' => now(),
        ]);

        PembayaranHonorDetail::create([
            'id' => (string) Str::uuid(),
            'pembayaran_honor_id' => $pembayaran->id,
            'ledger_entry_id' => $entry->id,
            'nominal_dibayar' => (float) $entry->nominal_neto,
        ]);

        return $pembayaran;
    }

    private function buatJurnalSettlement(PembayaranHonor $pembayaran): void
    {
        JurnalUmum::withoutGlobalScope('lembaga')->create([
            'id' => (string) Str::uuid(),
            'nomor' => 'JU/AF/'.Str::upper(Str::random(6)),
            'tanggal' => now()->toDateString(),
            'keterangan' => 'Jurnal settlement uji Batch AF',
            'ref_type' => SettlementJournalService::REF_AP_HONOR_SETTLEMENT,
            'ref_id' => $pembayaran->id,
            'total_debit' => 2_437_500,
            'total_kredit' => 2_437_500,
            'dibuat_oleh' => self::AKTOR,
            'lembaga_id' => session('lembaga_id'),
        ]);
    }

    /**
     * Akun pengguna yang **bukan** anggota lembaga aktif.
     */
    private function makeAkunPenggunaLain(string $id): string
    {
        $lembagaLain = $this->makeLembagaLain('Lembaga AF Aktor Asing');

        $lain = AkunPengguna::unguarded(fn (): AkunPengguna => AkunPengguna::create([
            'id' => $id,
            'email' => 'aktor-asing-'.substr(str_replace('-', '', $id), -6).'@test.local',
            'username' => 'aktor-asing-'.substr(str_replace('-', '', $id), -6),
            'password_hash' => bcrypt('password'),
            'role_id' => AkunPengguna::withoutGlobalScope('lembaga')->find(self::AKTOR)?->role_id,
            'nama' => 'Aktor Asing',
            'status_akun' => 'Aktif',
            'lembaga_id' => $lembagaLain->id,
        ]));

        return (string) $lain->id;
    }

    /**
     * Akun pengguna anggota lembaga aktif — dipakai untuk membuktikan
     * bahwa pemanggil tidak boleh menunjuk pelaku selain dirinya.
     */
    private function makeAktorAnggotaLembaga(string $id): string
    {
        $aktor = AkunPengguna::unguarded(fn (): AkunPengguna => AkunPengguna::create([
            'id' => $id,
            'email' => 'aktor-anggota-'.substr(str_replace('-', '', $id), -6).'@test.local',
            'username' => 'aktor-anggota-'.substr(str_replace('-', '', $id), -6),
            'password_hash' => bcrypt('password'),
            'role_id' => AkunPengguna::withoutGlobalScope('lembaga')->find(self::AKTOR)?->role_id,
            'nama' => 'Aktor Anggota',
            'status_akun' => 'Aktif',
            'lembaga_id' => session('lembaga_id'),
        ]));

        $aktor->lembagas()->syncWithoutDetaching([session('lembaga_id')]);

        return (string) $aktor->id;
    }

    /**
     * Lembaga lain — tidak mengubah session, jadi lembaga yang aktif
     * tetap yang sekarang.
     */
    private function makeLembagaLain(string $nama): Lembaga
    {
        return Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => $nama,
        ]);
    }
}
