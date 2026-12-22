<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\HutangPajak;
use App\Models\JurnalUmum;
use App\Models\KategoriJurnal;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\HutangPajakService;
use App\Services\Keuangan\TaxRemittanceEvidenceService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concurrency\ConcurrencyTestHarness;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\AktorUji;
use Tests\Fixtures\TaxRemittanceFixtures;
use Tests\TestCase;

/**
 * Batch C.3A — konkurensi multi-proses pada jalur pajak & akuntansi.
 *
 * Balapan yang diuji (sepuluh, sesuai daftar C3A-10):
 *
 *   1. Pengakuan event yang sama dua kali  -> satu kewajiban, satu jurnal.
 *   2. Dua kewajiban berbeda secara konkuren -> tidak hilang, tidak digabung.
 *   3. Setor yang sama dua kali             -> satu outflow kas, satu settlement.
 *   4. Dua setor berebut sisa kewajiban yang sama -> tidak ada overpayment.
 *   5. Pengakuan vs setor                   -> tidak ada pembayaran yatim.
 *   6. Penutupan periode vs posting pajak  -> hasil ter-serialisasi yang sah.
 *   7. Konflik pada kunci yang sama         -> ditolak tanpa efek samping.
 *   8. Injeksi kegagalan / rollback         -> tidak ada keadaan keuangan separuh.
 *   9. Operasi lintas tenant konkuren       -> tidak ada efek lintas tenant.
 *  10. Penomoran jurnal konkuren            -> tidak ada nomor ganda/daur ulang.
 *
 * Semua balapan dijalankan sebagai **proses PHP terpisah** lewat
 * `ConcurrencyTestHarness`: dua permintaan di dalam satu proses PHP selalu
 * diserialisasi, jadi perebutan kunci baris tidak akan pernah terjadi bila
 * diuji di dalam satu proses.
 *
 * Test ini **tidak** memakai `RefreshDatabase`: fixture harus sudah ter-commit
 * supaya proses worker bisa melihatnya. Pembersihannya dilakukan manual
 * (lihat `bersihkanFixture()`).
 */
class TaxConcurrencyTest extends TestCase
{
    use AccountingFixtures {
        makeLembaga as makeLembagaFixture;
    }
    use ConcurrencyTestHarness {
        bersihkanFixture as bersihkanFixtureHarness;
    }
    use TaxRemittanceFixtures;

    /**
     * Lemma yang dibuat selama test ini — semuanya harus dibersihkan,
     * bukan hanya lemma yang sedang aktif di session.
     *
     * @var array<int, string>
     */
    private array $lembagaUji = [];

    private const USER_ID = AktorUji::ID;

    private const TANGGAL_AKRUAL = '2026-03-05';

    protected function evidencePrefix(): string
    {
        return 'C3A';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanHarnessKonkurensi();
    }

    protected function tearDown(): void
    {
        $this->bubbleHarnessKonkurensi();

        parent::tearDown();
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 1. Pengakuan event yang sama dua kali
    // ═══════════════════════════════════════════════════════════════════════

    public function test_pengakuan_event_yang_sama_dari_dua_proses_hanya_satu_kewajiban_dan_satu_jurnal(): void
    {
        $entry = $this->fixtureHonorEntry();

        $hasil = $this->jalankan([
            [
                'jumlah' => 2,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual', self::USER_ID, [
                    'ledger_entry_id' => $entry->id,
                ]),
            ],
        ]);

        $this->assertSame(2, $this->hitungSukses($hasil), $this->ringkas($hasil));

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
            ->where('ref_id', $entry->id)
            ->get();

        $this->assertCount(1, $jurnal, 'Pengakuan yang sama tidak boleh menghasilkan dua jurnal.');

        $hutang = $this->hutangUntukLedger($entry->id);

        $this->assertCount(1, $hutang, 'Pengakuan yang sama tidak boleh menghasilkan dua kewajiban.');
        $this->assertSame('50000.00', (string) $hutang->first()->jumlah_pajak);

        // Kedua worker harus melaporkan jurnal yang sama — bukan dua jurnal
        // yang salah nomor.
        $jurnalIds = collect($hasil)->pluck('hasil.rincian.jurnal_id')->unique();

        $this->assertCount(1, $jurnalIds, 'Kedua proses harus melihat jurnal yang sama.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 2. Dua kewajiban berbeda secara konkuren
    // ═══════════════════════════════════════════════════════════════════════

    public function test_kewajiban_berbeda_yang_dibuat_bersamaan_tidak_hilang_dan_tidak_digabung(): void
    {
        $entry1 = $this->fixtureHonorEntry(1_000_000, 50_000);
        $entry2 = $this->fixtureHonorEntry(2_000_000, 90_000);

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual', self::USER_ID, [
                    'ledger_entry_id' => $entry1->id,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual', self::USER_ID, [
                    'ledger_entry_id' => $entry2->id,
                ]),
            ],
        ]);

        $this->assertSame(2, $this->hitungSukses($hasil), $this->ringkas($hasil));

        $this->assertSame(
            2,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
                ->whereIn('ref_id', [$entry1->id, $entry2->id])
                ->count(),
            'Dua event berbeda harus menghasilkan dua jurnal.'
        );

        $hutang = $this->hutangUntukLedger($entry1->id)->merge($this->hutangUntukLedger($entry2->id))
            ->sortBy('jumlah_pajak')
            ->values();

        $this->assertCount(2, $hutang, 'Dua event berbeda harus menghasilkan dua kewajiban.');
        $this->assertSame('50000.00', (string) $hutang->first()->jumlah_pajak);
        $this->assertSame('90000.00', (string) $hutang->last()->jumlah_pajak);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 3. Setor yang sama dua kali
    // ═══════════════════════════════════════════════════════════════════════

    public function test_setor_yang_sama_dari_dua_proses_hanya_satu_outflow_kas(): void
    {
        $hutang = $this->fixtureHutangTerpotong();

        $hasil = $this->jalankan([
            [
                'jumlah' => 2,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('setor', self::USER_ID, [
                    'hutang_id' => $hutang->id,
                    'bank_coa_id' => $this->coa('1102')->id,
                ]),
            ],
        ]);

        $this->assertSame(2, $this->hitungSukses($hasil), $this->ringkas($hasil));

        $settlement = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', 'settlement_ap_pajak')
            ->where('ref_id', $hutang->id)
            ->get();

        $this->assertCount(1, $settlement, 'Setor yang sama tidak boleh menghasilkan dua jurnal.');

        $kreditBank = (float) DB::table('jurnal_umum_detail')
            ->where('jurnal_umum_id', $settlement->first()->id)
            ->where('coa_id', $this->coa('1102')->id)
            ->value('kredit');

        $this->assertEqualsWithDelta(
            50_000.0,
            $kreditBank,
            0.01,
            'Kas harus keluar satu kali, bukan dua kali.'
        );

        $this->assertEqualsWithDelta(
            0.0,
            $this->glSaldoNormal($this->coa('2102')->id),
            0.01,
            'Kewajiban PPh 21 harus nol setelah satu setor.'
        );
    }

    /**
     * C.3B-08 — bukti setor yang bertentangan dari dua proses.
     *
     * Dua proses memverifikasi bukti untuk kewajiban yang sama dengan
     * data yang berbeda. Yang boleh tersisa hanya satu bukti: proses
     * kedua harus ditolak, bukan menimpa atau menambah jejak kedua.
     */
    public function test_bukti_setor_bertentangan_dari_dua_proses_hanya_satu_bukti_terverifikasi(): void
    {
        $hutang = $this->fixtureKewajibanSiapDibuktikan();

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('verifikasi_bukti', self::USER_ID, [
                    'hutang_id' => $hutang->id,
                    'nominal_setor' => '50000.00',
                    'nomor_referensi' => 'SETOR-A-'.Str::random(8),
                    'tanggal_setor' => now()->toDateString(),
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('verifikasi_bukti', self::USER_ID, [
                    'hutang_id' => $hutang->id,
                    'nominal_setor' => '40000.00',
                    'nomor_referensi' => 'SETOR-B-'.Str::random(8),
                    'tanggal_setor' => now()->toDateString(),
                ]),
            ],
        ]);

        $this->assertSame(1, $this->hitungSukses($hasil), $this->ringkas($hasil));

        $jejak = DB::table('audit_trail')
            ->where('aksi', TaxRemittanceEvidenceService::AKSI)
            ->where('target_type', 'HutangPajak')
            ->where('target_id', $hutang->id)
            ->count();

        $this->assertSame(
            1,
            (int) $jejak,
            'Hanya satu jejak bukti setor yang boleh tersisa untuk satu kewajiban.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 4. Dua setor berebut sisa kewajiban yang sama
    // ═══════════════════════════════════════════════════════════════════════

    public function test_dua_setor_yang_berebut_sisa_kewajiban_tidak_menghasilkan_overpayment(): void
    {
        // Kewajiban A: diakui di GL (akrual) — 50.000.
        $entryA = $this->fixtureHonorEntry(1_000_000, 50_000);
        $hutangA = $this->fixtureHutangTerpotong($entryA);

        // Kewajiban B: dibuat lewat jalur pembayaran saja, tanpa pengakuan
        // GL — 60.000. Keduanya lalu competing atas sisa kewajiban GL yang
        // hanya 50.000.
        $entryB = $this->fixtureHonorEntry(1_200_000, 60_000);
        $hutangB = $this->fixtureHutangTerpotong($entryB, false);

        $this->assertSame(
            50_000.0,
            $this->glSaldoNormal($this->coa('2102')->id),
            'Hanya kewajiban A yang diakui GL pada awal balapan.'
        );

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('setor', self::USER_ID, [
                    'hutang_id' => $hutangA->id,
                    'bank_coa_id' => $this->coa('1102')->id,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('setor', self::USER_ID, [
                    'hutang_id' => $hutangB->id,
                    'bank_coa_id' => $this->coa('1102')->id,
                ]),
            ],
        ]);

        $settlement = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', 'settlement_ap_pajak')
            ->where('lembaga_id', session('lembaga_id'))
            ->count();

        $this->assertSame(
            1,
            $settlement,
            'Hanya satu setor yang boleh lolos: '.$this->ringkas($hasil)
        );

        $this->assertEqualsWithDelta(
            0.0,
            $this->glSaldoNormal($this->coa('2102')->id),
            0.01,
            'Kewajiban tidak boleh menjadi negatif (overpayment).'
        );

        $kreditBank = (float) DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.ref_type', 'settlement_ap_pajak')
            ->where('jurnal_umum.lembaga_id', session('lembaga_id'))
            ->where('jurnal_umum_detail.coa_id', $this->coa('1102')->id)
            ->value('kredit');

        $this->assertEqualsWithDelta(
            50_000.0,
            $kreditBank,
            0.01,
            'Kas yang keluar tidak boleh melebihi kewajiban yang diakui GL.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 5. Pengakuan vs setor
    // ═══════════════════════════════════════════════════════════════════════

    public function test_pengakuan_dan_setor_yang_berbarengan_tidak_menghasilkan_pembayaran_yatim(): void
    {
        $entry = $this->fixtureHonorEntry();

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual', self::USER_ID, [
                    'ledger_entry_id' => $entry->id,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('setor', self::USER_ID, [
                    'hutang_id' => HutangPajakService::idObyekPajak($entry->id),
                    'bank_coa_id' => $this->coa('1102')->id,
                ]),
            ],
        ]);

        $settlement = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', 'settlement_ap_pajak')
            ->where('lembaga_id', session('lembaga_id'))
            ->get();

        // Setor hanya sah untuk kewajiban yang sudah dipotong dari honor.
        // Kewajiban akrual belum punya siklus pembayaran, jadi setor harus
        // ditolak — tidak boleh ada kas keluar untuk kewajiban yang belum
        // pernah dipotong.
        $this->assertCount(
            0,
            $settlement,
            'Setor untuk kewajiban yang belum dipotong tidak boleh jurnal: '.$this->ringkas($hasil)
        );

        $this->assertSame(
            1,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
                ->where('ref_id', $entry->id)
                ->count(),
            'Pengakuan tetap harus tercatat.'
        );

        $this->assertEqualsWithDelta(
            50_000.0,
            $this->glSaldoNormal($this->coa('2102')->id),
            0.01,
            'Kewajiban harus utuh di GL tanpa ada outflow kas.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 6. Penutupan periode vs posting pajak
    // ═══════════════════════════════════════════════════════════════════════

    public function test_penutupan_periode_dan_posting_pajak_tidak_menghasilkan_posting_ke_periode_yang_sudah_tertutup(): void
    {
        $entry = $this->fixtureHonorEntry();

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('tutup_periode', self::USER_ID, [
                    'tahun' => 2026,
                    'bulan' => 3,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual', self::USER_ID, [
                    'ledger_entry_id' => $entry->id,
                ]),
            ],
        ]);

        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
            ->where('ref_id', $entry->id)
            ->first();

        $periode = DB::table('periode_tutup')
            ->where('lembaga_id', session('lembaga_id'))
            ->where('tahun', 2026)
            ->where('bulan', 3)
            ->first();

        if ($jurnal && $periode && $periode->status === 'tertutup') {
            $this->assertTrue(
                strtotime((string) $jurnal->created_at) <= strtotime((string) $periode->ditutup_pada) + 1,
                'Jurnal tidak boleh terbit pada periode yang sudah tertutup: '.$this->ringkas($hasil)
            );
        }

        // Kalau jurnal terbit, kewajiban subledger-nya harus ikut terbit —
        // tidak boleh ada pengakuan separuh.
        if ($jurnal) {
            $this->assertSame(
                1,
                $this->hutangUntukLedger($entry->id)->count(),
                'Jurnal dan kewajiban harus terbit bersama.'
            );
        } else {
            $this->assertSame(
                0,
                $this->hutangUntukLedger($entry->id)->count(),
                'Tidak boleh ada kewajiban tanpa jurnal.'
            );
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 7. Konflik pada kunci yang sama
    // ═══════════════════════════════════════════════════════════════════════

    public function test_konlik_pada_kunci_yang_sama_ditolak_tanpa_efek_samping(): void
    {
        $hutang = $this->fixtureHutangTerpotong();

        // Dua proses mencoba menyetor kewajiban yang sama, tetapi dengan
        // akun kas yang berbeda. Satu yang menang, yang lain tidak boleh
        // mengubah hasil.
        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('setor', self::USER_ID, [
                    'hutang_id' => $hutang->id,
                    'bank_coa_id' => $this->coa('1102')->id,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('setor', self::USER_ID, [
                    'hutang_id' => $hutang->id,
                    'bank_coa_id' => $this->coa('1101')->id,
                ]),
            ],
        ]);

        $settlement = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', 'settlement_ap_pajak')
            ->where('ref_id', $hutang->id)
            ->get();

        $this->assertCount(
            1,
            $settlement,
            'Kunci yang sama tidak boleh menghasilkan dua jurnal: '.$this->ringkas($hasil)
        );

        $totalKredit = (float) DB::table('jurnal_umum_detail')
            ->where('jurnal_umum_id', $settlement->first()->id)
            ->sum('kredit');

        $this->assertEqualsWithDelta(
            50_000.0,
            $totalKredit,
            0.01,
            'Kas keluar hanya satu kali.'
        );

        // Akun kas yang kalah tidak boleh ikut tergeser.
        $kreditLain = DB::table('jurnal_umum_detail')
            ->where('jurnal_umum_id', $settlement->first()->id)
            ->whereIn('coa_id', [$this->coa('1101')->id, $this->coa('1102')->id])
            ->where('kredit', '>', 0)
            ->count();

        $this->assertSame(
            1,
            $kreditLain,
            'Hanya satu akun kas yang boleh terkredit.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 8. Injeksi kegagalan / rollback
    // ═══════════════════════════════════════════════════════════════════════

    public function test_kegagalan_pencataan_subledger_tidak_meninggalkan_keadaan_keuangan_separuh(): void
    {
        $entry = $this->fixtureHonorEntry();

        $hasilGagal = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual_gagal', self::USER_ID, [
                    'ledger_entry_id' => $entry->id,
                ]),
            ],
        ]);

        $this->assertSame(
            0,
            $this->hitungSukses($hasilGagal),
            'Pengakuan dengan subledger gagal harus ditolak: '.$this->ringkas($hasilGagal)
        );

        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
                ->where('ref_id', $entry->id)
                ->count(),
            'Jurnal GL harus ikut tergulung.'
        );

        $this->assertSame(
            0,
            $this->hutangUntukLedger($entry->id)->count(),
            'Tidak boleh ada kewajiban yang tersisa.'
        );

        // Percobaan ulang setelah kegagalan harus berhasil dan tidak
        // menyisakan efek ganda.
        $hasilUlang = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual', self::USER_ID, [
                    'ledger_entry_id' => $entry->id,
                ]),
            ],
        ]);

        $this->assertSame(1, $this->hitungSukses($hasilUlang), $this->ringkas($hasilUlang));

        $this->assertSame(
            1,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
                ->where('ref_id', $entry->id)
                ->count(),
            'Percobaan ulang harus menghasilkan tepat satu jurnal.'
        );

        $this->assertSame(
            1,
            $this->hutangUntukLedger($entry->id)->count(),
            'Percobaan ulang harus menghasilkan tepat satu kewajiban.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 9. Operasi lintas tenant konkuren
    // ═══════════════════════════════════════════════════════════════════════

    public function test_operasi_lintas_tenant_yang_konkuren_tidak_menghasilkan_efek_lintas_tenant(): void
    {
        $lembagaA = $this->makeLembaga('Lembaga A');
        $this->makeStandardCoa();
        $this->makeKategori('Akrual', KategoriJurnal::JENIS_ADJUSTMENT);
        $siklusA = $this->makeSiklus($this->makeFaskes('RS A'), $lembagaA->id);
        $entryA = $this->makeHonorEntry($siklusA, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);

        $lembagaB = $this->makeLembaga('Lembaga B');
        $this->makeStandardCoa();
        $this->makeKategori('Akrual', KategoriJurnal::JENIS_ADJUSTMENT);
        $siklusB = $this->makeSiklus($this->makeFaskes('RS B'), $lembagaB->id);
        $entryB = $this->makeHonorEntry($siklusB, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 3_000_000, 90_000);

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual', self::USER_ID, [
                    'lembaga_id' => $lembagaA->id,
                    'ledger_entry_id' => $entryA->id,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual', self::USER_ID, [
                    'lembaga_id' => $lembagaB->id,
                    'ledger_entry_id' => $entryB->id,
                ]),
            ],
        ]);

        $this->assertSame(2, $this->hitungSukses($hasil), $this->ringkas($hasil));

        $jurnalA = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaA->id)
            ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
            ->get();

        $jurnalB = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaB->id)
            ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
            ->get();

        $this->assertCount(1, $jurnalA, 'Lembaga A harus punya tepat satu jurnal sendiri.');
        $this->assertCount(1, $jurnalB, 'Lembaga B harus punya tepat satu jurnal sendiri.');
        $this->assertSame($entryA->id, $jurnalA->first()->ref_id);
        $this->assertSame($entryB->id, $jurnalB->first()->ref_id);

        $this->assertSame(
            2,
            $this->hutangUntukLedger($entryA->id)->merge($this->hutangUntukLedger($entryB->id))->count(),
            'Setiap tenant harus punya satu kewajiban sendiri.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 10. Penomoran jurnal konkuren
    // ═══════════════════════════════════════════════════════════════════════

    public function test_jurnal_yang_dibuat_bersamaan_tidak_memperoleh_nomor_yang_sama(): void
    {
        $entry1 = $this->fixtureHonorEntry(1_000_000, 50_000);
        $entry2 = $this->fixtureHonorEntry(2_000_000, 90_000);

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual', self::USER_ID, [
                    'ledger_entry_id' => $entry1->id,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_c3a.php',
                'payload' => $this->payloadSkenario('akrual', self::USER_ID, [
                    'ledger_entry_id' => $entry2->id,
                ]),
            ],
        ]);

        $this->assertSame(2, $this->hitungSukses($hasil), $this->ringkas($hasil));

        $nomor = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', session('lembaga_id'))
            ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
            ->pluck('nomor')
            ->all();

        $this->assertCount(2, $nomor);
        $this->assertCount(
            2,
            array_unique($nomor),
            'Nomor jurnal tidak boleh sama: '.implode(', ', $nomor)
        );
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Fixture
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Membuat lembaga baru dan mencatatnya untuk pembersihan.
     */
    protected function makeLembaga(string $nama = 'Lembaga Uji Invariant'): Lembaga
    {
        $lembaga = $this->makeLembagaFixture($nama);

        $this->lembagaUji[] = $lembaga->id;

        return $lembaga;
    }

    /**
     * Fixture dasar: lembaga, COA, kategori jurnal, siklus, dan satu
     * ledger entry honor.
     */
    private function fixtureHonorEntry(float $bruto = 1_000_000, float $pph = 50_000): LedgerEntry
    {
        if (! session('lembaga_id')) {
            $this->makeLembaga();
            $this->makeStandardCoa();
            $this->makeKategori('Akrual', KategoriJurnal::JENIS_ADJUSTMENT);
        }

        $siklus = $this->makeSiklus($this->makeFaskes());

        return $this->makeHonorEntry(
            $siklus,
            LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
            $bruto,
            $pph,
        );
    }

    /**
     * Kewajiban PPh 21 yang sudah dipotong dan diakui di GL, tetapi
     * belum punya bukti setor — dipakai untuk menguji balapan
     * verifikasi bukti.
     */
    private function fixtureKewajibanSiapDibuktikan(): HutangPajak
    {
        $entry = $this->fixtureHonorEntry();

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $pembayaran = $this->buatPembayaranHonor($entry);

        $hutang = DB::table('hutang_pajak')
            ->where('pembayaran_honor_id', $pembayaran->id)
            ->first();

        $this->assertNotNull($hutang, 'Kewajiban PPh 21 harus terbentuk dari pembayaran honor.');

        return HutangPajak::withoutGlobalScope('lembaga')->findOrFail($hutang->id);
    }

    /**
     * Kewajiban PPh 21 yang sudah dipotong (sudah ada siklus pembayaran
     * honor) dan ditandai lunas, sehingga boleh disetor.
     *
     * @param  bool  $akrual  Whether the GL recognition is created first.
     */
    private function fixtureHutangTerpotong(?LedgerEntry $entry = null, bool $akrual = true): HutangPajak
    {
        $entry = $entry ?? $this->fixtureHonorEntry();

        if ($akrual) {
            app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);
        }

        $pembayaran = $this->buatPembayaranHonor($entry);

        $hutang = DB::table('hutang_pajak')
            ->where('pembayaran_honor_id', $pembayaran->id)
            ->first();

        $this->verifikasiBuktiSetor($hutang, self::USER_ID);

        $hasil = app(HutangPajakService::class)->markAsPaid($hutang->id, self::USER_ID);
        $this->assertTrue($hasil['success'], $hasil['error'] ?? 'Penandaan lunas gagal.');

        return HutangPajak::withoutGlobalScope('lembaga')->findOrFail($hutang->id);
    }

    /**
     * Kewajiban PPh 21 yang berasal dari satu ledger entry.
     *
     * Kewajiban akrual menyimpan sumbernya di penanda provenance pada
     * `catatan`; kewajiban jalur pembayaran menautkannya lewat
     * `pembayaran_honor_detail`. Dua-duanya harus ikut terambil.
     *
     * @return Collection<int, object>
     */
    private function hutangUntukLedger(string $ledgerEntryId)
    {
        $pembayaranIds = DB::table('pembayaran_honor_detail')
            ->where('ledger_entry_id', $ledgerEntryId)
            ->pluck('pembayaran_honor_id');

        // Baris baru menyimpan sumbernya di kolom `ledger_entry_id`;
        // baris legacy masih menyimpannya di penanda pada `catatan`.
        return DB::table('hutang_pajak')
            ->where(function ($q) use ($ledgerEntryId) {
                $q->where('ledger_entry_id', $ledgerEntryId)
                    ->orWhere('catatan', 'like', '%'.$ledgerEntryId.'%');
            })
            ->when(
                $pembayaranIds->isNotEmpty(),
                fn ($q) => $q->orWhereIn('pembayaran_honor_id', $pembayaranIds->all())
            )
            ->get();
    }

    /**
     * Pembayaran honor berisi satu line item, sudah disetujui.
     */
    private function buatPembayaranHonor(LedgerEntry $entry): PembayaranHonor
    {
        $pembayaran = PembayaranHonor::create([
            'id' => (string) Str::uuid(),
            'nomor_pembayaran' => 'BYR/UJI/'.strtoupper(Str::random(6)),
            'tanggal_pembayaran' => now()->toDateString(),
            'total_nominal' => (float) $entry->nominal_neto,
            'metode' => PembayaranHonor::METODE_TRANSFER,
            'status' => PembayaranHonor::STATUS_DISETUJUI,
            // `dibuat_oleh` punya FK ke `akun_pengguna`; biarkan null agar
            // fixture tidak bergantung pada akun yang belum dibuat.
            'dibuat_oleh' => null,
        ]);

        PembayaranHonorDetail::create([
            'id' => (string) Str::uuid(),
            'pembayaran_honor_id' => $pembayaran->id,
            'ledger_entry_id' => $entry->id,
            'nominal_dibayar' => (float) $entry->nominal_neto,
        ]);

        app(HutangPajakService::class)->createFromPembayaran($pembayaran, self::USER_ID);

        return $pembayaran;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Pembersihan
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Pembersihan fixture pajak sebelum pembersihan bawaan harness.
     *
     * `hutang_pajak` dan `pembayaran_honor` tidak punya kolom
     * `lembaga_id`, jadi keduanya harus dicocokkan lewat rantai
     * ledger entry → siklus → lemma.
     */
    protected function bersihkanFixture(): void
    {
        foreach ($this->lembagaUji as $lembagaId) {
            $this->bersihkanLembagaUji($lembagaId);
        }

        $this->lembagaUji = [];

        // Jaring pengaman untuk sisa yang tidak dimiliki test ini.
        $this->bersihkanFixtureHarness();
    }

    /**
     * Bersihkan seluruh jejak satu lemma uji.
     *
     * `hutang_pajak` dan `pembayaran_honor` tidak punya kolom
     * `lembaga_id`, jadi keduanya harus dicocokkan lewat rantai
     * ledger entry → siklus → lemma.
     */
    private function bersihkanLembagaUji(string $lembagaId): void
    {
        $siklusIds = DB::table('siklus_akreditasi')->where('lembaga_id', $lembagaId)->pluck('id')->all();

        $faskesIds = $siklusIds === []
            ? []
            : DB::table('siklus_akreditasi')->whereIn('id', $siklusIds)->pluck('faskes_id')->unique()->values()->all();

        $ledgerIds = $siklusIds === []
            ? []
            : DB::table('ledger_entries')->whereIn('siklus_id', $siklusIds)->pluck('id')->all();

        if ($ledgerIds !== []) {
            $pembayaranIds = DB::table('pembayaran_honor_detail')
                ->whereIn('ledger_entry_id', $ledgerIds)
                ->pluck('pembayaran_honor_id')
                ->all();

            if ($pembayaranIds !== []) {
                DB::table('hutang_pajak')->whereIn('pembayaran_honor_id', $pembayaranIds)->delete();
            }

            // Kewajiban yang lahir saat akrual tidak punya tautan
            // pembayaran; sumbernya disimpan di kolom `ledger_entry_id`
            // (baris baru) atau di penanda provenance pada `catatan`
            // (baris legacy). Keduanya harus dibersihkan sebelum
            // `ledger_entries` dihapus — FK-nya RESTRICT.
            DB::table('hutang_pajak')->whereIn('ledger_entry_id', $ledgerIds)->delete();

            foreach ($ledgerIds as $ledgerId) {
                DB::table('hutang_pajak')
                    ->where('catatan', 'like', '%'.$ledgerId.'%')
                    ->delete();
            }

            DB::table('pembayaran_honor_detail')->whereIn('ledger_entry_id', $ledgerIds)->delete();

            if ($pembayaranIds !== []) {
                DB::table('pembayaran_honor')->whereIn('id', $pembayaranIds)->delete();
            }

            DB::table('ledger_entries')->whereIn('id', $ledgerIds)->delete();
        }

        $jurnalIds = DB::table('jurnal_umum')->where('lembaga_id', $lembagaId)->pluck('id')->all();

        if ($jurnalIds !== []) {
            DB::table('jurnal_umum_detail')->whereIn('jurnal_umum_id', $jurnalIds)->delete();
        }

        DB::table('jurnal_umum')->where('lembaga_id', $lembagaId)->delete();
        DB::table('audit_trail')->where('lembaga_id', $lembagaId)->delete();
        DB::table('periode_tutup')->where('lembaga_id', $lembagaId)->delete();
        DB::table('kategori_jurnal')->where('lembaga_id', $lembagaId)->delete();

        if ($siklusIds !== []) {
            DB::table('siklus_akreditasi')->whereIn('id', $siklusIds)->delete();
        }

        DB::table('coa')->where('lembaga_id', $lembagaId)->delete();

        if ($faskesIds !== []) {
            DB::table('faskes')->whereIn('id', $faskesIds)->delete();
        }

        // Counter nomor jurnal dilindungi trigger; baris lemma ikut
        // tertahan selama counter ada. Keduanya dilepas lewat helper
        // harness yang memasang kembali trigger-nya.
        $this->hapusCounterDanTenant($lembagaId);
    }

    /**
     * Akun milik tenant aktif.
     */
    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }
}
