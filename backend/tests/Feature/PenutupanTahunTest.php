<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\Lembaga;
use App\Services\Keuangan\AccountingService;
use App\Services\Keuangan\LaporanKeuanganService;
use App\Services\Keuangan\NeracaService;
use App\Services\Keuangan\PenutupanTahunService;
use App\Services\Keuangan\PeriodeBukuService;
use App\Services\Keuangan\PeriodeTutupService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Penutupan buku tahunan (C.5) — invariant ACC-19.
 *
 * Yang diuji di sini:
 *
 *   - Saldo akun nominal dipindahkan ke akun modal **yang dipetakan
 *     pemanggil**; tidak ada pemetaan bawaan dan tidak ada akun COA yang
 *     dibuat otomatis.
 *   - Jurnal penutup seimbang secara konstruksi, tidak mengubah jurnal
 *     asal, dan tidak menyentuh kas.
 *   - Pemutaran ulang (replay) mengembalikan jurnal yang sama; payload
 *     berbeda ditolak (fail-closed).
 *   - Kegagalan di tengah operasi menggulung jurnal **dan** penguncian
 *     periode — tidak ada keadaan keuangan separuh.
 *   - Tahun tanpa hasil tidak menghasilkan jurnal isi nol.
 *   - Bulanan dan tahunan tetap dua operasi berbeda: penutupan bulanan
 *     mengunci periode tanpa membuat jurnal.
 *
 * Rujukan: QA/PROMPT_BATCH_FR.md FR-04/FR-05, QA/ACCOUNTING_BUGS.md ACC-19.
 */
class PenutupanTahunTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;

    private const AKTOR = '00000000-0000-0000-0000-000000000001';

    /** Tahun buku uji — tahun lampau, supaya bukan periode berjalan. */
    private const TAHUN = 2025;

    private const PERIODE_AWAL = '2025-11-01';

    private const PERIODE_AKHIR = '2025-12-31';

    private const TANGGAL_TUTUP = '2025-12-31';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeLembaga();
        $this->makeAkunPengguna(self::AKTOR);
        $this->makeStandardCoa();

        // Akun ekuitas uji. Perannya di sini fixture-spesifik: pemetaan
        // ekuitas yang sebenarnya adalah keputusan akuntansi dan tidak
        // boleh diasumsikan aplikasi.
        $this->makeCoa('3101', 'Modal Saham', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);
        $this->makeCoa('3102', 'Laba Ditahan', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT);
    }

    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }

    private function layanan(): PenutupanTahunService
    {
        return app(PenutupanTahunService::class);
    }

    private function periode(): PeriodeTutupService
    {
        return app(PeriodeTutupService::class);
    }

    /**
     * @param  array<int, array{0: string, 1: float, 2: float}>  $baris
     */
    private function buatJurnal(string $tanggal, array $baris, string $keterangan = 'Uji penutupan'): void
    {
        $details = array_map(fn (array $b) => [
            'coa_id' => $this->coa($b[0])->id,
            'debit' => $b[1],
            'kredit' => $b[2],
            'keterangan' => 'Uji',
        ], $baris);

        $hasil = $this->accounting()->createJurnal([
            'details' => $details,
            'tanggal' => $tanggal,
            'keterangan' => $keterangan,
            'userId' => self::AKTOR,
        ]);

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
    }

    /**
     * Data standar: pendapatan 6.000.000, beban 4.000.000 → hasil 2.000.000.
     */
    private function buatDataTahun(): void
    {
        $this->buatJurnal('2025-11-10', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2025-11-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);
    }

    /**
     * Menutup November agar bulan sebelumnya tidak menjadi blocker.
     */
    private function tutupNovember(): void
    {
        $hasil = $this->periode()->tutup(self::TAHUN, 11, self::AKTOR, 'Tutup bulanan November.');

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function parameter(array $tambahan = []): array
    {
        return array_merge([
            'tahun' => self::TAHUN,
            'periode_awal' => self::PERIODE_AWAL,
            'periode_akhir' => self::PERIODE_AKHIR,
            'tanggal' => self::TANGGAL_TUTUP,
            'userId' => self::AKTOR,
            'pemetaan_ekuitas' => [$this->coa('3102')->id => 2_000_000],
        ], $tambahan);
    }

    private function jurnalPenutup(): ?JurnalUmum
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', PenutupanTahunService::REF_JURNAL_PENUTUP)
            ->first();
    }

    private function lineJurnal(JurnalUmum $jurnal, string $kode): ?array
    {
        $detail = $jurnal->details->first(
            fn ($d) => $d->coa_id === $this->coa($kode)->id
        );

        return $detail ? ['debit' => (float) $detail->debit, 'kredit' => (float) $detail->kredit] : null;
    }

    // ═══════════════════════════════════════════════════════════════════

    public function test_penutupan_tahun_memindahkan_saldo_nominal_ke_akun_modal_yang_dipetakan(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $hasil = $this->layanan()->tutupTahun($this->parameter());

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $jurnal = $this->jurnalPenutup();

        $this->assertNotNull($jurnal, 'Jurnal penutup harus tercatat.');
        $this->assertSame(self::TANGGAL_TUTUP, Carbon::parse($jurnal->tanggal)->toDateString());
        $this->assertSame(PenutupanTahunService::REF_JURNAL_PENUTUP, $jurnal->ref_type);
        $this->assertTrue(
            Str::isUuid((string) $jurnal->ref_id),
            'Identitas jurnal harus UUID yang stabil per lembaga dan tahun buku.'
        );
        // Pendapatan ditutup dengan debit, beban dengan kredit.
        $this->assertSame(['debit' => 6_000_000.0, 'kredit' => 0.0], $this->lineJurnal($jurnal, '4101'));
        $this->assertSame(['debit' => 0.0, 'kredit' => 4_000_000.0], $this->lineJurnal($jurnal, '5101'));

        // Sisi ekuitas persis sebesar hasil tahun — tanpa pembulatan dan
        // tanpa-account penyeimbang fiktif.
        $this->assertSame(['debit' => 0.0, 'kredit' => 2_000_000.0], $this->lineJurnal($jurnal, '3102'));

        // Jurnal seimbang dan tidak menyentuh kas.
        $this->assertTrue($jurnal->isBalanced());
        $this->assertEqualsWithDelta($jurnal->total_debit, $jurnal->total_kredit, 0.01);
        $this->assertNull($this->lineJurnal($jurnal, '1101'), 'Jurnal penutup tidak boleh menyentuh kas.');

        // Bulan penutup terkunci.
        $this->assertContains(12, $this->periode()->bulanTertutup(self::TAHUN, [], session('lembaga_id')));
    }

    public function test_penutupan_tahun_tidak_mengubah_jurnal_asal(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $sebelum = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', null)
            ->orderBy('tanggal')
            ->get(['id', 'total_debit', 'total_kredit'])
            ->toArray();

        $hasil = $this->layanan()->tutupTahun($this->parameter());

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $sesudah = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', null)
            ->orderBy('tanggal')
            ->get(['id', 'total_debit', 'total_kredit'])
            ->toArray();

        $this->assertSame($sebelum, $sesudah, 'Jurnal asal tidak boleh dimutasi oleh penutupan.');
    }

    public function test_penutupan_tahun_menolak_tanpa_pemetaan_ekuitas(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $hasil = $this->layanan()->tutupTahun($this->parameter(['pemetaan_ekuitas' => null]));

        $this->assertFalse($hasil['success']);
        $this->assertNotEmpty($hasil['blocker']);
        $this->assertStringContainsString(
            'Pemetaan akun ekuitas',
            implode(' ', $hasil['blocker']),
            'Aplikasi tidak boleh memakai pemetaan bawaan.'
        );
        $this->assertNull($this->jurnalPenutup(), 'Tidak boleh ada jurnal penutup saat pemetaan tidak sah.');
    }

    public function test_penutupan_tahun_menolak_pemetaan_ke_akun_bukan_modal(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $hasil = $this->layanan()->tutupTahun($this->parameter([
            'pemetaan_ekuitas' => [$this->coa('4101')->id => 2_000_000],
        ]));

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString(
            'bukan akun modal',
            implode(' ', $hasil['blocker'])
        );
        $this->assertNull($this->jurnalPenutup());
    }

    public function test_penutupan_tahun_menolak_pemetaan_dengan_total_yang_tidak_sama_dengan_hasil(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $hasil = $this->layanan()->tutupTahun($this->parameter([
            'pemetaan_ekuitas' => [$this->coa('3102')->id => 1_500_000],
        ]));

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString(
            'harus sama dengan besar hasil tahun buku',
            implode(' ', $hasil['blocker'])
        );
        $this->assertNull($this->jurnalPenutup());
    }

    public function test_penutupan_tahun_menolak_akun_ekuitas_lembaga_lain(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $lembagaLain = Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => 'Lembaga Lain Uji Penutupan',
        ]);

        $coaLain = Coa::create([
            'id' => (string) Str::uuid(),
            'kode' => '3102',
            'nama' => 'Laba Ditahan',
            'jenis' => Coa::JENIS_MODAL,
            'kelompok' => Coa::KELOMPOK_KREDIT,
            'is_aktif' => true,
            'urutan' => 0,
            'lembaga_id' => $lembagaLain->id,
        ]);

        $hasil = $this->layanan()->tutupTahun($this->parameter([
            'pemetaan_ekuitas' => [$coaLain->id => 2_000_000],
        ]));

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString(
            'bukan milik lembaga aktif',
            implode(' ', $hasil['blocker'])
        );
        $this->assertNull($this->jurnalPenutup());
    }

    public function test_penutupan_tahun_hanya_membuat_satu_jurnal_pada_pemutaran_ulang(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $pertama = $this->layanan()->tutupTahun($this->parameter());

        $this->assertTrue($pertama['success'], (string) ($pertama['error'] ?? ''));

        $kedua = $this->layanan()->tutupTahun($this->parameter());

        $this->assertTrue($kedua['success']);
        $this->assertTrue($kedua['idempotent'], 'Pemutaran ulang harus dikenali sebagai idempoten.');
        $this->assertSame(
            $pertama['jurnal']->id,
            $kedua['jurnal']->id,
            'Pemutaran ulang harus mengembalikan jurnal yang sama.'
        );

        $this->assertSame(
            1,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', PenutupanTahunService::REF_JURNAL_PENUTUP)
                ->count(),
            'Harus ada tepat satu jurnal penutup.'
        );
    }

    public function test_penutupan_tahun_menolak_payload_berbeda_saat_jurnal_sudah_ada(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $pertama = $this->layanan()->tutupTahun($this->parameter());

        $this->assertTrue($pertama['success'], (string) ($pertama['error'] ?? ''));

        $kedua = $this->layanan()->tutupTahun($this->parameter([
            'pemetaan_ekuitas' => [$this->coa('3102')->id => 2_000_000, $this->coa('3101')->id => 1_000_000],
        ]));

        $this->assertFalse($kedua['success'], 'Payload berbeda harus ditolak, bukan menimpa jurnal yang ada.');
        $this->assertStringContainsString('sudah ditutup', (string) ($kedua['error'] ?? ''));
    }

    public function test_penutupan_tahun_menggulung_jurnal_dan_penguncian_periode_saat_gagal(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $this->app->instance(PenutupanTahunService::class, new class(app(AccountingService::class), app(PeriodeTutupService::class), app(PeriodeBukuService::class)) extends PenutupanTahunService
        {
            protected function setelahJurnalTercatat(): void
            {
                throw new RuntimeException('Kegagalan buatan setelah jurnal tercatat.');
            }
        });

        $hasil = $this->layanan()->tutupTahun($this->parameter());

        $this->assertFalse($hasil['success']);
        $this->assertNull(
            $this->jurnalPenutup(),
            'Jurnal penutup harus ikut tergulung saat operasi gagal.'
        );
        $this->assertNotContains(
            12,
            $this->periode()->bulanTertutup(self::TAHUN, [], session('lembaga_id')),
            'Periode tidak boleh terkunci kalau operasi gagal.'
        );
    }

    public function test_tahun_tanpa_hasil_tidak_membuat_jurnal_nol(): void
    {
        $this->tutupNovember();

        $hasil = $this->layanan()->tutupTahun($this->parameter());

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
        $this->assertTrue($hasil['tanpa_jurnal'] ?? false);
        $this->assertNull($this->jurnalPenutup(), 'Tahun tanpa hasil tidak boleh menghasilkan jurnal isi nol.');
        $this->assertContains(
            12,
            $this->periode()->bulanTertutup(self::TAHUN, [], session('lembaga_id')),
            'Periode tetap dikunci walaupun tidak ada jurnal.'
        );
    }

    public function test_penutupan_tahun_menolak_bulan_sebelumnya_yang_belum_ditutup(): void
    {
        $this->buatDataTahun();

        $hasil = $this->layanan()->tutupTahun($this->parameter());

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString(
            'belum ditutup',
            implode(' ', $hasil['blocker'])
        );
        $this->assertNull($this->jurnalPenutup());
    }

    public function test_penutupan_tahun_menolak_jurnal_setelah_tanggal_penutupan(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        // Jurnal masih di dalam periode, tetapi setelah tanggal penutupan.
        $this->buatJurnal('2025-12-20', [['1101', 1_000_000, 0], ['4101', 0, 1_000_000]]);

        $hasil = $this->layanan()->tutupTahun($this->parameter([
            'tanggal' => '2025-12-15',
            'pemetaan_ekuitas' => [$this->coa('3102')->id => 3_000_000],
        ]));

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString(
            'setelah tanggal penutupan',
            implode(' ', $hasil['blocker'])
        );
        $this->assertNull($this->jurnalPenutup());
    }

    public function test_penutupan_tahun_menolak_tanggal_penutupan_di_masa_depan(): void
    {
        $hasil = $this->layanan()->tutupTahun($this->parameter([
            'tanggal' => now()->addMonth()->toDateString(),
            'periode_akhir' => now()->addMonth()->toDateString(),
        ]));

        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString(
            'masa depan',
            implode(' ', $hasil['blocker'])
        );
    }

    public function test_pratinjau_tidak_menulis_apa_pun(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $pratinjau = $this->layanan()->pratinjau($this->parameter());

        $this->assertTrue($pratinjau['siap']);
        $this->assertSame('2000000.00', $pratinjau['hasil_tahun']['laba_rugi_tahun']);
        $this->assertNull($this->jurnalPenutup(), 'Pratinjau tidak boleh menulis jurnal.');
        $this->assertNotContains(
            12,
            $this->periode()->bulanTertutup(self::TAHUN, [], session('lembaga_id')),
            'Pratinjau tidak boleh mengunci periode.'
        );
    }

    public function test_penutupan_tahun_tidak_mengubah_laba_rugi_tahun_yang_sudah_dilaporkan(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $laporan = app(LaporanKeuanganService::class);

        $sebelum = $laporan->labaRugi(['tahun' => self::TAHUN]);
        $labaSebelum = (float) ($sebelum['laba_rugi_periode'] ?? 0);

        $hasil = $this->layanan()->tutupTahun($this->parameter());

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $sesudah = $laporan->labaRugi(['tahun' => self::TAHUN]);

        $this->assertEqualsWithDelta(
            $labaSebelum,
            (float) ($sesudah['laba_rugi_periode'] ?? 0),
            0.01,
            'Laporan laba rugi tahun yang sudah ditutup tidak boleh berubah retroaktif.'
        );
        $this->assertEqualsWithDelta(2_000_000, $labaSebelum, 0.01);
    }

    public function test_neraca_sebelum_dan_setelah_penutupan_menunjukkan_ekuitas_yang_sama(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $neraca = app(NeracaService::class);

        $sebelum = $neraca->neraca(['tanggal' => self::TANGGAL_TUTUP]);

        $hasil = $this->layanan()->tutupTahun($this->parameter());

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        $sesudah = $neraca->neraca(['tanggal' => self::TANGGAL_TUTUP]);

        $this->assertEqualsWithDelta(
            (float) $sebelum['total_ekuitas'],
            (float) $sesudah['total_ekuitas'],
            0.01,
            'Pemindahan internal ke ekuitas tidak boleh mengubah total ekuitas.'
        );
        $this->assertEqualsWithDelta(
            (float) $sebelum['total_aset'],
            (float) $sesudah['total_aset'],
            0.01,
            'Penutupan tidak boleh mengubah aset.'
        );
        $this->assertEqualsWithDelta(0, (float) $sesudah['selisih'], 0.01);
        $this->assertTrue($sesudah['lengkap']);
    }

    public function test_neraca_tahun_berikutnya_membawa_saldo_dan_ekuitas_hasil_tahun_sebelumnya(): void
    {
        $this->buatDataTahun();
        $this->tutupNovember();

        $hasil = $this->layanan()->tutupTahun($this->parameter());
        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));

        // Awal tahun buku berikutnya: saldo nyata dibawa, akun nominal sudah
        // nol, dan hasil tahun sebelumnya ada di akun ekuitas.
        $neraca = app(NeracaService::class)->neraca(['tanggal' => '2026-06-30']);

        $this->assertEqualsWithDelta(2_000_000, (float) $neraca['total_aset'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $neraca['total_kewajiban'], 0.01);
        $this->assertEqualsWithDelta(2_000_000, (float) $neraca['total_ekuitas'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $neraca['selisih'], 0.01);
        $this->assertTrue($neraca['lengkap']);

        // Tidak ada duplikasi: hasil tahun sebelumnya muncul satu kali,
        // di akun modal — bukan lagi di akun nominal.
        $this->assertEqualsWithDelta(
            2_000_000,
            (float) $neraca['ekuitas']['modal'],
            0.01,
            'Hasil tahun sebelumnya harus ada di akun ekuitas tujuan pemetaan.',
        );
        $this->assertEqualsWithDelta(0, (float) $neraca['ekuitas']['laba_rugi_berjalan'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $neraca['ekuitas']['hasil_sebelum_tahun_berjalan'], 0.01);
    }

    public function test_penutupan_bulanan_tidak_membuat_jurnal_penutup(): void
    {
        $this->buatDataTahun();

        $hasil = $this->periode()->tutup(self::TAHUN, 11, self::AKTOR, 'Tutup bulanan.');

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
        $this->assertNull(
            $this->jurnalPenutup(),
            'Penutupan bulanan hanya mengunci periode; jurnal dibuat saat penutupan tahunan.'
        );
        $this->assertContains(11, $this->periode()->bulanTertutup(self::TAHUN, [], session('lembaga_id')));
    }
}
