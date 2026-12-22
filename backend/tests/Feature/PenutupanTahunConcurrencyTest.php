<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Services\Keuangan\PenutupanTahunService;
use App\Services\Keuangan\PeriodeTutupService;
use Tests\Concurrency\ConcurrencyTestHarness;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\AktorUji;
use Tests\TestCase;

/**
 * Batch FR — konkurensi penutupan tahunan.
 *
 * Dua balapan dijalankan sebagai **proses PHP terpisah** lewat
 * `ConcurrencyTestHarness`:
 *
 *   1. **close vs close** — dua proses menutup tahun buku yang sama.
 *      Yang boleh tersisa: tepat satu jurnal penutup, dan kedua proses
 *      harus melihat jurnal yang sama.
 *   2. **close vs post** — satu proses menutup tahun buku, satu proses
 *      memposting jurnal ke bulan penutup. Keduanya berebut kunci periode
 *      yang sama, jadi keduanya tidak boleh "berhasil" bersamaan.
 *
 * Test ini **tidak** memakai `RefreshDatabase`: fixture harus sudah
 * ter-commit supaya proses worker bisa melihatnya. Pembersihannya
 * dilakukan manual lewat harness.
 */
class PenutupanTahunConcurrencyTest extends TestCase
{
    use AccountingFixtures {
        makeLembaga as makeLembagaFixture;
    }
    use ConcurrencyTestHarness {
        bersihkanFixture as bersihkanFixtureHarness;
    }

    private const USER_ID = AktorUji::ID;

    private const TAHUN = 2025;

    private const PERIODE_AWAL = '2025-11-01';

    private const PERIODE_AKHIR = '2025-12-31';

    /**
     * Tanggal penutupan lebih awal dari akhir periode, supaya ada ruang
     * untuk jurnal yang bertanggal setelah penutupan — kasus yang harus
     * ditolak, bukan diterima diam-diam.
     */
    private const TANGGAL_TUTUP = '2025-12-15';

    private const TANGGAL_POST = '2025-12-20';

    private string $coaModal = '';

    protected function evidencePrefix(): string
    {
        return 'FR';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanHarnessKonkurensi();

        $this->makeLembagaFixture();
        $this->makeAkunPengguna(self::USER_ID);
        $this->makeStandardCoa();

        $this->coaModal = $this->makeCoa('3102', 'Laba Ditahan', Coa::JENIS_MODAL, Coa::KELOMPOK_KREDIT)->id;

        // Pendapatan 6.000.000, beban 4.000.000 → hasil 2.000.000.
        $this->buatJurnal('2025-11-10', [['1101', 6_000_000, 0], ['4101', 0, 6_000_000]]);
        $this->buatJurnal('2025-11-12', [['5101', 4_000_000, 0], ['1101', 0, 4_000_000]]);

        // November ditutup supaya blokir "bulan sebelumnya belum ditutup"
        // tidak menutupi hasil balapan.
        app(PeriodeTutupService::class)->tutup(
            self::TAHUN,
            11,
            self::USER_ID,
            'Tutup bulanan November untuk uji konkurensi FR.'
        );
    }

    protected function tearDown(): void
    {
        $this->bubbleHarnessKonkurensi();

        parent::tearDown();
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
            'keterangan' => 'Uji',
        ], $baris);

        $hasil = $this->accounting()->createJurnal([
            'details' => $details,
            'tanggal' => $tanggal,
            'keterangan' => 'Uji konkurensi FR',
            'userId' => self::USER_ID,
        ]);

        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
    }

    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }

    /**
     * Baris hasil worker untuk satu skenario.
     *
     * @param  array<int, array<string, mixed>>  $hasil
     * @return array<int, array<string, mixed>>
     */
    private function barisSkenario(array $hasil, string $skenario): array
    {
        return array_values(array_filter(
            $hasil,
            fn (array $b) => (string) ($b['skenario'] ?? '') === $skenario
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadTutup(): array
    {
        return $this->payloadSkenario('tutup_tahun', self::USER_ID, [
            'tahun' => self::TAHUN,
            'periode_awal' => self::PERIODE_AWAL,
            'periode_akhir' => self::PERIODE_AKHIR,
            'tanggal' => self::TANGGAL_TUTUP,
            'pemetaan_ekuitas' => [$this->coaModal => 2_000_000],
        ]);
    }

    public function test_penutupan_tahun_hanya_membuat_satu_jurnal_pada_balapan_dua_proses(): void
    {
        $hasil = $this->jalankan([
            [
                'jumlah' => 2,
                'worker' => 'tests/Concurrency/worker_fr.php',
                'payload' => $this->payloadTutup(),
            ],
        ]);

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', PenutupanTahunService::REF_JURNAL_PENUTUP)
            ->get();

        $this->assertCount(
            1,
            $jurnal,
            'Dua proses yang menutup tahun buku sama hanya boleh menyisakan satu jurnal penutup.'
        );

        // Kedua proses harus berhasil (satu bisa idempoten) dan melihat
        // jurnal yang sama.
        $rincian = collect($hasil)->pluck('hasil.rincian');

        $this->assertCount(
            2,
            $rincian->filter(fn ($r) => (bool) ($r['berhasil'] ?? false)),
            'Kedua proses harus berhasil menutup tahun buku: '.$this->ringkas($hasil)
        );

        $jurnalIds = $rincian->pluck('jurnal_id')->filter()->unique();

        $this->assertCount(1, $jurnalIds, 'Kedua proses harus melihat jurnal penutup yang sama.');
        $this->assertSame(
            $jurnal->first()->id,
            $jurnalIds->first(),
            'Jurnal yang dikembalikan worker harus jurnal penutup yang benar-benar tersimpan.'
        );
    }

    public function test_posting_jurnal_ke_bulan_penutup_tidak_boleh_berhasil_bersamaan_dengan_penutupan(): void
    {
        // Jurnal ini hanya menyentuh akun real (kas dan kewajiban), jadi
        // hasil tahun buku tidak berubah dan satu-satunya alasan penolakan
        // adalah bentrok waktu: jurnal bertanggal setelah tanggal
        // penutupan.
        $payloadPost = $this->payloadSkenario('post_jurnal', self::USER_ID, [
            'tanggal' => self::TANGGAL_POST,
            'details' => [
                ['coa_id' => $this->coa('1101')->id, 'debit' => 500_000, 'kredit' => 0, 'keterangan' => 'Uji'],
                ['coa_id' => $this->coa('2107')->id, 'debit' => 0, 'kredit' => 500_000, 'keterangan' => 'Uji'],
            ],
        ]);

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_fr.php',
                'payload' => $this->payloadTutup(),
            ],
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_fr.php',
                'payload' => $payloadPost,
            ],
        ]);

        $tutup = $this->barisSkenario($hasil, 'tutup_tahun');
        $post = $this->barisSkenario($hasil, 'post_jurnal');

        $this->assertNotEmpty($tutup, 'Skenario tutup_tahun harus dijalankan.');
        $this->assertNotEmpty($post, 'Skenario post_jurnal harus dijalankan.');

        $tutupBerhasil = (bool) ($tutup[0]['hasil']['rincian']['berhasil'] ?? false);
        $postBerhasil = (bool) ($post[0]['hasil']['rincian']['berhasil'] ?? false);

        // Penutupan dan posting berebut kunci periode yang sama. Keduanya
        // tidak boleh berhasil bersamaan: kalau jurnal masuk lebih dulu,
        // penutupan harus gagal karena ada mutasi setelah tanggal
        // penutupan; kalau penutupan lebih dulu, posting ke periode
        // terkunci harus ditolak.
        $this->assertFalse(
            $tutupBerhasil && $postBerhasil,
            'Penutupan dan posting ke bulan penutup tidak boleh berhasil bersamaan. '.$this->ringkas($hasil)
        );

        $jurnalPenutup = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', PenutupanTahunService::REF_JURNAL_PENUTUP)
            ->count();

        $this->assertLessThanOrEqual(1, $jurnalPenutup, 'Penutupan tidak boleh menghasilkan dua jurnal penutup.');

        $jurnalPost = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('keterangan', 'Jurnal uji konkurensi FR')
            ->count();

        if ($postBerhasil) {
            // Posting menang balapan: jurnalnya tercatat, dan penutupan
            // yang menyusul harus menolak karena ada jurnal bertanggal
            // setelah tanggal penutupan.
            $this->assertSame(1, $jurnalPost);
            $this->assertSame(0, $jurnalPenutup, 'Penutupan harus ditolak kalau ada jurnal setelah tanggal penutupan.');
            $this->assertStringContainsString(
                'setelah tanggal penutupan',
                implode(' ', (array) ($tutup[0]['hasil']['rincian']['blocker'] ?? [])),
                'Penutupan harus menyebut alasan penolakannya.'
            );

            return;
        }

        // Penutupan menang balapan: jurnal yang ditolak tidak boleh ada,
        // dan jurnal penutup harus terbentuk.
        $this->assertTrue($tutupBerhasil, 'Penutupan harus berhasil saat posting ditolak.');
        $this->assertSame(1, $jurnalPenutup);
        $this->assertSame(0, $jurnalPost, 'Jurnal yang ditolak tidak boleh tersisa di database.');

        $this->assertStringContainsString(
            'ditutup',
            strtolower((string) ($post[0]['hasil']['rincian']['pesan'] ?? '')),
            'Penolakan posting ke periode tertutup harus menjelaskan alasannya.'
        );
    }
}
