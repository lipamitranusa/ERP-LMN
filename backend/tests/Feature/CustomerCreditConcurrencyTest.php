<?php

namespace Tests\Feature;

use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Services\Keuangan\CustomerCreditHakAkses;
use App\Services\Keuangan\CustomerCreditPostingService;
use App\Services\Keuangan\CustomerCreditReservationService;
use App\Services\Keuangan\CustomerCreditSaldoService;
use App\Services\Keuangan\Desimal;
use App\Services\Keuangan\InvoiceArService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2A — konkurensi multi-proses yang **sungguhan**.
 *
 * ## Kenapa proses terpisah
 *
 * Pengujian konkurensi di dalam satu proses PHP tidak menguji apa pun: dua
 * permintaan dalam satu proses selalu diserialisasi, jadi perebutan kunci
 * baris tidak pernah terjadi. Test ini karena itu menjalankan **proses PHP
 * terpisah** yang berlomba pada baris yang sama di database yang sama.
 *
 * ## Identitas database
 *
 * Setiap worker memverifikasi nama database yang benar-benar terhubung
 * sebelum melakukan apa pun, lalu membandingkannya dengan nama yang
 * diharapkan. Kalau berbeda, worker berhenti tanpa menyentuh data. Identitas
 * yang terverifikasi ikut ditulis ke berkas hasil, jadi buktinya bisa
 * diperiksa.
 *
 * ## Isolasi
 *
 * Test ini **tidak** memakai `RefreshDatabase`: fixture harus benar-benar
 * di-*commit* supaya proses lain bisa melihatnya. Sebagai gantinya, baris
 * fixture dihapus pada `tearDown()`. Pengecualian teknisnya (counter jurnal
 * dilindungi trigger) ditangani di `bersihkanFixture()`.
 *
 * @group batch-c2a
 */
class CustomerCreditConcurrencyTest extends TestCase
{
    use AccountingFixtures;
    use CustomerCreditWorkflowFixtures;

    /** Batas waktu menunggu worker, dalam milidetik. */
    private const TIMEOUT_MS = 90000;

    private string $direktoriKerja = '';

    private string $barrier = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->pastikanSkemaAda();

        $this->direktoriKerja = storage_path('framework/testing/conkurensi-c2a-'.Str::random(10));
        File::ensureDirectoryExists($this->direktoriKerja);
        $this->barrier = $this->direktoriKerja.'/barrier';
    }

    protected function tearDown(): void
    {
        $this->bersihkanFixture();
        $this->hapusBerkasKerja();

        parent::tearDown();
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 1 — dua persetujuan berebut dana yang tidak cukup
    // ═══════════════════════════════════════════════════════════════════

    public function test_dua_persetujuan_berebut_dana_kurang_hanya_satu_yang_berhasil(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->makePelanggan('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        // Dua reservasi masing-masing 2.000.000 — bersama-sama melebihi
        // saldo 3.000.000.
        $pertama = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '2000000.00',
            (string) $invoice->id, 'cc:konk:s1:a',
        );

        $kedua = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '2000000.00',
            (string) $invoice->id, 'cc:konk:s1:b',
        );

        $hasil = $this->jalankan([
            ['jumlah' => 1, 'payload' => $this->payload('setujui', (string) $pertama->id, $manager->id)],
            ['jumlah' => 1, 'payload' => $this->payload('setujui', (string) $kedua->id, $manager->id)],
        ]);

        $sukses = $this->hitungSukses($hasil);

        $this->assertSame(1, $sukses, sprintf(
            'Tepat satu persetujuan yang boleh berhasil. Aktual: %d.%s',
            $sukses,
            $this->ringkas($hasil),
        ));

        $saldo = $this->saldo($pelangganId);

        $this->assertSame('2000000.00', $saldo['reserved'], 'Dana yang tertahan tidak boleh melebihi saldo.');
        $this->assertSame('1000000.00', $saldo['available'], 'Saldo tersedia harus persis.');
        $this->assertGreaterThanOrEqual('0.00', $saldo['available'], 'Saldo tersedia tidak boleh negatif.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 2 — dua persetujuan yang muat, keduanya berhasil
    // ═══════════════════════════════════════════════════════════════════

    public function test_dua_persetujuan_yang_muat_keduanya_berhasil_dan_total_tertahan_tepats(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->makePelanggan('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $pertama = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:konk:s2:a',
        );

        $kedua = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:konk:s2:b',
        );

        $hasil = $this->jalankan([
            ['jumlah' => 1, 'payload' => $this->payload('setujui', (string) $pertama->id, $manager->id)],
            ['jumlah' => 1, 'payload' => $this->payload('setujui', (string) $kedua->id, $manager->id)],
        ]);

        $this->assertSame(2, $this->hitungSukses($hasil), sprintf(
            'Kedua persetujuan harus berhasil.%s',
            $this->ringkas($hasil),
        ));

        $saldo = $this->saldo($pelangganId);

        $this->assertSame('2000000.00', $saldo['reserved']);
        $this->assertSame('1000000.00', $saldo['available']);
        $this->assertSame('3000000.00', $saldo['posted'], 'Persetujuan tidak boleh mengubah saldo posted.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 3 — pengulangan persetujuan pada reservasi yang sama
    // ═══════════════════════════════════════════════════════════════════

    public function test_persetujuan_diulang_pada_reservasi_yang_sama_hanya_satu_transisi(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->makePelanggan('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:konk:s3',
        );

        $hasil = $this->jalankan([
            ['jumlah' => 5, 'payload' => $this->payload('setujui', (string) $reservasi->id, $manager->id)],
        ]);

        $this->assertSame(1, $this->hitungSukses($hasil), sprintf(
            'Hanya satu transisi persetujuan yang boleh terjadi.%s',
            $this->ringkas($hasil),
        ));

        $reservasi->refresh();

        $this->assertSame(CustomerCreditReservation::STATUS_DISETUJUI, $reservasi->status);

        $saldo = $this->saldo($pelangganId);

        $this->assertSame('1000000.00', $saldo['reserved'], 'Penahan tidak boleh dobel.');
        $this->assertSame('3000000.00', $saldo['posted'], 'Persetujuan tidak boleh memindahkan dana.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 4 — reservasi yang sama dieksekusi dua kali
    // ═══════════════════════════════════════════════════════════════════

    public function test_reservasi_yang_sama_dieksekusi_dua_kali_hanya_satu_jurnal(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->makePelanggan('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:konk:s4',
        );

        $disetujui = $this->reservasiService()->setujui(
            $manager, (string) session('lembaga_id'), $reservasi,
        );

        $hasil = $this->jalankan([
            ['jumlah' => 5, 'payload' => $this->payload('eksekusi', (string) $disetujui->id, $staff->id)],
        ]);

        $this->assertSame(1, $this->hitungSukses($hasil), sprintf(
            'Hanya satu eksekusi yang boleh berhasil.%s',
            $this->ringkas($hasil),
        ));

        $this->assertSame(1, $this->jumlahMutasiReservasi((string) $disetujui->id));
        $this->assertSame(1, $this->jumlahJurnalAlokasi((string) $disetujui->id));

        $saldo = $this->saldo($pelangganId);

        $this->assertSame('2000000.00', $saldo['posted'], 'Dana harus berpindah tepat sekali.');
        $this->assertSame('0.00', $saldo['reserved'], 'Penahan harus dilepas tepat sekali.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 5 — dua alokasi berebut piutang target yang sama
    // ═══════════════════════════════════════════════════════════════════

    public function test_dua_alokasi_berebut_piutang_target_yang_sama_tidak_ada_alokasi_lebih(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->makePelanggan('9000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $pertama = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '4000000.00',
            (string) $invoice->id, 'cc:konk:s5:a',
        );

        $kedua = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '4000000.00',
            (string) $invoice->id, 'cc:konk:s5:b',
        );

        $pertama = $this->reservasiService()->setujui($manager, (string) session('lembaga_id'), $pertama);
        $kedua = $this->reservasiService()->setujui($manager, (string) session('lembaga_id'), $kedua);

        $hasil = $this->jalankan([
            ['jumlah' => 1, 'payload' => $this->payload('eksekusi', (string) $pertama->id, $staff->id)],
            ['jumlah' => 1, 'payload' => $this->payload('eksekusi', (string) $kedua->id, $staff->id)],
        ]);

        $this->assertSame(1, $this->hitungSukses($hasil), sprintf(
            'Hanya satu alokasi yang boleh menutup piutang yang sama.%s',
            $this->ringkas($hasil),
        ));

        $this->assertSame('1000000.00', $this->sisaPiutang($invoice), 'Piutang tidak boleh menjadi negatif.');

        // Yang dihitung jurnal milik **kedua reservasi yang berlomba**,
        // bukan seluruh jurnal tenant: fixture penerimaan dana juga punya
        // jurnal dengan ref_type yang sama, dan itu bukan alokasi.
        $jurnalAlokasi = $this->jumlahJurnalAlokasi((string) $pertama->id)
            + $this->jumlahJurnalAlokasi((string) $kedua->id);

        $this->assertSame(1, $jurnalAlokasi, 'Hanya boleh ada satu jurnal alokasi.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 6 — pembatalan versus eksekusi
    // ═══════════════════════════════════════════════════════════════════

    public function test_pembatalan_versus_eksekusi_hanya_satu_hasil_hukum(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->makePelanggan('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:konk:s6',
        );

        $disetujui = $this->reservasiService()->setujui(
            $manager, (string) session('lembaga_id'), $reservasi,
        );

        $hasil = $this->jalankan([
            ['jumlah' => 1, 'payload' => $this->payload('batalkan', (string) $disetujui->id, $staff->id)],
            ['jumlah' => 1, 'payload' => $this->payload('eksekusi', (string) $disetujui->id, $staff->id)],
        ]);

        $this->assertSame(1, $this->hitungSukses($hasil), sprintf(
            'Hanya satu dari pembatalan/eksekusi yang boleh berhasil.%s',
            $this->ringkas($hasil),
        ));

        $disetujui->refresh();

        $status = (string) $disetujui->status;

        $this->assertContains(
            $status,
            [CustomerCreditReservation::STATUS_DIBATALKAN, CustomerCreditReservation::STATUS_DIEXECUTE],
            'Status akhir harus salah satu dari dua hasil yang sah.',
        );

        $saldo = $this->saldo($pelangganId);

        $this->assertSame('0.00', $saldo['reserved'], 'Penahan harus dilepas tepat sekali, tidak dobel.');

        if ($status === CustomerCreditReservation::STATUS_DIEXECUTE) {
            $this->assertSame('2000000.00', $saldo['posted']);
            $this->assertSame(1, $this->jumlahJurnalAlokasi((string) $disetujui->id));
        } else {
            $this->assertSame('3000000.00', $saldo['posted'], 'Dana tidak boleh berpindah kalau dibatalkan.');
            $this->assertSame(0, $this->jumlahJurnalAlokasi((string) $disetujui->id));
        }
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 7 — pembuatan kredit C.1B bersamaan dengan alokasi
    // ═══════════════════════════════════════════════════════════════════

    public function test_penerimaan_dana_bersamaan_dengan_alokasi_tidak_ada_header_atau_mutasi_ganda(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->makePelanggan('3000000.00');
        $faskesId = $this->faskesPelanggan($pelangganId);
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:konk:s7:alokasi',
        );

        $disetujui = $this->reservasiService()->setujui(
            $manager, (string) session('lembaga_id'), $reservasi,
        );

        $kunci = 'cc:konk:s7:terima';
        $eventId = (string) Str::uuid();

        // Tiga worker: dua menerima dana dengan kunci idempotensi yang sama,
        // satu mengeksekusi alokasi — semuanya berlomba bersamaan.
        $hasil = $this->jalankan([
            ['jumlah' => 2, 'payload' => $this->payload('terima', (string) $disetujui->id, $staff->id, [
                'nominal' => '1000000.00',
                'idempotency_key' => $kunci,
                'event_id' => $eventId,
                'faskes_id' => $faskesId,
            ])],
            ['jumlah' => 1, 'payload' => $this->payload('eksekusi', (string) $disetujui->id, $staff->id)],
        ]);

        // Dua penerimaan dengan kunci sama: paling banyak satu mutasi baru.
        $mutasiKunci = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('idempotency_key', $kunci)
            ->count();

        $this->assertSame(1, $mutasiKunci, sprintf(
            'Kunci idempotensi yang sama harus menghasilkan tepat satu mutasi.%s',
            $this->ringkas($hasil),
        ));

        // Header pelanggan tidak boleh terduplikasi.
        $jumlahHeader = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('faskes_id', $faskesId)
            ->count();

        $this->assertSame(1, $jumlahHeader, 'Header pelanggan tidak boleh terduplikasi.');

        // Saldo tidak boleh basi: satu penerimaan (1.000.000) dan satu
        // alokasi (1.000.000) dari saldo awal 3.000.000.
        $saldo = $this->saldo($pelangganId);

        $this->assertSame('3000000.00', $saldo['posted'], sprintf(
            'Saldo posted harus 3.000.000 (3.000.000 + 1.000.000 − 1.000.000).%s',
            $this->ringkas($hasil),
        ));
        $this->assertSame('0.00', $saldo['reserved']);
        $this->assertSame('3000000.00', $saldo['available']);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 8 — penutupan periode versus posting
    // ═══════════════════════════════════════════════════════════════════

    public function test_penutupan_periode_versus_posting_tidak_ada_jurnal_di_periode_tutup(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->makePelanggan('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:konk:s8',
        );

        $disetujui = $this->reservasiService()->setujui(
            $manager, (string) session('lembaga_id'), $reservasi,
        );

        $hasil = $this->jalankan([
            ['jumlah' => 1, 'payload' => $this->payload('tutup_periode', (string) $disetujui->id, $manager->id, [
                'tahun' => 2026,
                'bulan' => 3,
            ])],
            ['jumlah' => 1, 'payload' => $this->payload('eksekusi', (string) $disetujui->id, $staff->id)],
        ]);

        $tutup = $this->cariHasil($hasil, 'tutup_periode');
        $eksekusi = $this->cariHasil($hasil, 'eksekusi');

        // Tidak boleh dua-duanya berhasil: bila periode tertutup, alokasi
        // harus terblokir.
        $this->assertFalse(
            $tutup['sukses'] && $eksekusi['sukses'],
            sprintf('Periode tertutup dan alokasi berhasil bersamaan.%s', $this->ringkas($hasil)),
        );

        // Kalau alokasi berhasil, jurnalnya harus ber tanggal di periode
        // yang saat itu masih terbuka.
        if ($eksekusi['sukses']) {
            $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', CustomerCreditPostingService::REF_TYPE_JURNAL)
                ->whereIn('ref_id', $this->idMutasiReservasi((string) $disetujui->id))
                ->first();

            $this->assertNotNull($jurnal, 'Alokasi yang berhasil harus punya jurnal.');
            $this->assertSame('2026-03-10', (string) $jurnal->tanggal);
        }

        // Kalau periode tertutup duluan, posting harus ditolak dan tidak
        // boleh ada jurnal sama sekali.
        if ($tutup['sukses']) {
            $this->assertFalse($eksekusi['sukses'], 'Posting ke periode tertutup harus diblokir.');
            $this->assertSame(0, $this->jumlahJurnalAlokasi((string) $disetujui->id));
            $this->assertStringContainsString(
                'ditutup',
                strtolower((string) $eksekusi['pesan']),
                'Alasan penolakan harus menyebut periode tertutup.',
            );
        }
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario tambahan — tegangan tinggi dan payload berkonflik
    // ═══════════════════════════════════════════════════════════════════

    public function test_sepuluh_worker_berebut_satu_reservasi_hanya_satu_yang_berhasil(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->makePelanggan('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:konk:s9',
        );

        $hasil = $this->jalankan([
            ['jumlah' => 10, 'payload' => $this->payload('setujui', (string) $reservasi->id, $manager->id)],
        ]);

        $this->assertSame(1, $this->hitungSukses($hasil), sprintf(
            'Dari 10 worker, tepat satu yang boleh berhasil.%s',
            $this->ringkas($hasil),
        ));

        $saldo = $this->saldo($pelangganId);

        $this->assertSame('1000000.00', $saldo['reserved']);
        $this->assertSame('3000000.00', $saldo['posted']);
    }

    public function test_peristiwa_sama_dengan_payload_berbeda_ditolak(): void
    {
        $this->siapkanTenantC2A();

        [$pelangganId] = $this->makePelanggan('3000000.00');
        $faskesId = $this->faskesPelanggan($pelangganId);

        $kunci = 'cc:konk:s10:konflik';
        $eventId = (string) Str::uuid();

        $baris = function (string $nominal): array {
            $coaPiutang = $this->coaAktif('1105');
            $coaKewajiban = $this->coaAktif('2108');

            return [
                [
                    'coa_id' => $coaPiutang->id,
                    'debit' => $nominal,
                    'kredit' => Desimal::nol(),
                    'keterangan' => 'Piutang usaha',
                ],
                [
                    'coa_id' => $coaKewajiban->id,
                    'debit' => Desimal::nol(),
                    'kredit' => $nominal,
                    'keterangan' => 'Kewajiban kredit pelanggan',
                ],
            ];
        };

        app(CustomerCreditPostingService::class)->posting(
            lembagaId: (string) session('lembaga_id'),
            tipe: CustomerCreditMutation::TIPE_TERIMA,
            arah: CustomerCreditMutation::ARAH_TAMBAH,
            nominal: '1000000.00',
            idempotencyKey: $kunci,
            sourceType: CustomerCreditMutation::SOURCE_SETTLEMENT,
            sourceId: $eventId,
            barisJurnal: $baris('1000000.00'),
            faskesId: $faskesId,
            userId: null,
        );

        // Pengulangan dengan payload yang sama → hasil aslinya, tanpa mutasi
        // kedua.
        $ulang = app(CustomerCreditPostingService::class)->posting(
            lembagaId: (string) session('lembaga_id'),
            tipe: CustomerCreditMutation::TIPE_TERIMA,
            arah: CustomerCreditMutation::ARAH_TAMBAH,
            nominal: '1000000.00',
            idempotencyKey: $kunci,
            sourceType: CustomerCreditMutation::SOURCE_SETTLEMENT,
            sourceId: $eventId,
            barisJurnal: $baris('1000000.00'),
            faskesId: $faskesId,
            userId: null,
        );

        $this->assertFalse($ulang['dibuat'], 'Pengulangan identik tidak boleh membuat mutasi baru.');

        // Payload berbeda untuk peristiwa yang sama → ditolak.
        $ditolak = false;

        try {
            app(CustomerCreditPostingService::class)->posting(
                lembagaId: (string) session('lembaga_id'),
                tipe: CustomerCreditMutation::TIPE_TERIMA,
                arah: CustomerCreditMutation::ARAH_TAMBAH,
                nominal: '2000000.00',
                idempotencyKey: $kunci,
                sourceType: CustomerCreditMutation::SOURCE_SETTLEMENT,
                sourceId: $eventId,
                barisJurnal: $baris('2000000.00'),
                faskesId: $faskesId,
                userId: null,
            );
        } catch (\Throwable $e) {
            $ditolak = true;
        }

        $this->assertTrue($ditolak, 'Payload berbeda untuk peristiwa yang sama harus ditolak.');

        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('idempotency_key', $kunci)
            ->count();

        $this->assertSame(1, $mutasi, 'Tetap satu mutasi untuk satu kunci idempotensi.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Harness
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Jalankan beberapa grup worker yang berlomba memakai satu barrier.
     *
     * @param  array<int, array{jumlah: int, payload: array<string, mixed>}>  $grup
     * @return array<int, array<string, mixed>>
     */
    private function jalankan(array $grup): array
    {
        $proses = [];
        $berkas = [];
        $indeks = 0;

        foreach ($grup as $g) {
            for ($i = 0; $i < $g['jumlah']; $i++) {
                $payload = $g['payload'];
                $payload['worker'] = 'worker-'.$indeks;
                $payload['barrier'] = $this->barrier;
                $payload['ready'] = $this->direktoriKerja.'/ready-'.$indeks;
                $payload['result'] = $this->direktoriKerja.'/result-'.$indeks.'.json';
                $payload['timeout_ms'] = self::TIMEOUT_MS;

                $payloadFile = $this->direktoriKerja.'/payload-'.$indeks.'.json';
                File::put($payloadFile, json_encode($payload, JSON_PRETTY_PRINT));

                $berkas[$indeks] = [
                    'payload' => $payload,
                    'ready' => $payload['ready'],
                    'result' => $payload['result'],
                ];

                $process = new Process(
                    [PHP_BINARY, base_path('tests/Concurrency/worker_reservasi.php'), $payloadFile],
                    base_path(),
                    ['APP_ENV' => 'testing'],
                );

                $process->start();

                $proses[$indeks] = $process;
                $indeks++;
            }
        }

        // Tunggu semua worker siap, baru lepas barrier.
        $this->tungguSiap($berkas, count($proses), $proses);

        File::put($this->barrier, 'go');

        $rincian = [];

        foreach ($proses as $i => $process) {
            $process->wait();

            $hasil = File::exists($berkas[$i]['result'])
                ? json_decode((string) File::get($berkas[$i]['result']), true)
                : null;

            $rincian[$i] = [
                'skenario' => (string) $berkas[$i]['payload']['skenario'],
                'keluar' => $process->getExitCode(),
                'keluaran' => trim($process->getErrorOutput()."\n".$process->getOutput()),
                'hasil' => is_array($hasil) ? $hasil : null,
            ];
        }

        // Setiap worker harus bisa membuktikan identitas database-nya.
        foreach ($rincian as $i => $baris) {
            $this->assertNotNull(
                $baris['hasil']['identitas_database'] ?? null,
                sprintf('Worker %s (%s) tidak melaporkan identitas database.', $i, $baris['skenario']),
            );

            $this->assertSame(
                $this->databaseHarapan(),
                $baris['hasil']['identitas_database']['database'] ?? null,
                sprintf('Worker %s (%s) terhubung ke database yang salah.', $i, $baris['skenario']),
            );

            $this->assertNotSame(
                'identitas_database_salah',
                (string) ($baris['hasil']['status'] ?? ''),
                sprintf('Worker %s berhenti karena identitas database salah.', $i),
            );
        }

        $this->simpanBuktiWorker($rincian);

        return $rincian;
    }

    /**
     * Simpan bukti worker (keluaran proses + identitas database) ke disk.
     *
     * Hanya aktif bila `C2A_EVIDENCE_DIR` diisi — test tetap bisa dijalankan
     * tanpa direktori bukti, misalnya pada mesin yang tidak punya checkout QA.
     * Tidak ada kredensial yang ditulis: keluaran worker hanya berisi
     * pesan galat dan identitas database.
     *
     * @param  array<int, array<string, mixed>>  $rincian
     */
    private function simpanBuktiWorker(array $rincian): void
    {
        $direktori = env('C2A_EVIDENCE_DIR');

        if (! is_string($direktori) || $direktori === '') {
            return;
        }

        if (! is_dir($direktori) && ! mkdir($direktori, 0o777, true) && ! is_dir($direktori)) {
            throw new RuntimeException("Direktori bukti worker tidak dapat dibuat: {$direktori}");
        }

        $skenario = (string) ($rincian[0]['skenario'] ?? 'tanpa-skenario');
        $label = env('C2A_EVIDENCE_LABEL', 'mysql');
        $nama = sprintf(
            'worker-%s-%s-%s.json',
            $label,
            preg_replace('/[^a-z0-9]+/i', '-', $skenario),
            (string) (int) (microtime(true) * 1000)
        );

        $isi = [
            'label' => $label,
            'skenario' => $skenario,
            'waktu_utc' => gmdate('c'),
            'identitas_database_harapan' => $this->databaseHarapan(),
            'jumlah_worker' => count($rincian),
            'worker' => $rincian,
        ];

        File::put(
            rtrim($direktori, '/\\').DIRECTORY_SEPARATOR.$nama,
            (string) json_encode($isi, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $hasil
     */
    private function hitungSukses(array $hasil): int
    {
        $n = 0;

        foreach ($hasil as $baris) {
            if (($baris['hasil']['status'] ?? '') === 'sukses') {
                $n++;
            }
        }

        return $n;
    }

    /**
     * @param  array<int, array<string, mixed>>  $hasil
     * @return array{sukses: bool, pesan: string}
     */
    private function cariHasil(array $hasil, string $skenario): array
    {
        foreach ($hasil as $baris) {
            if ($baris['skenario'] === $skenario) {
                return [
                    'sukses' => ($baris['hasil']['status'] ?? '') === 'sukses',
                    'pesan' => (string) ($baris['hasil']['pesan'] ?? ''),
                ];
            }
        }

        return ['sukses' => false, 'pesan' => 'skenario tidak dijalankan'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $hasil
     */
    private function ringkas(array $hasil): string
    {
        $baris = [];

        foreach ($hasil as $i => $b) {
            $baris[] = sprintf(
                "\n  #%d[%s] status=%s exit=%s pesan=%s",
                $i,
                $b['skenario'],
                (string) ($b['hasil']['status'] ?? 'tidak ada hasil'),
                (string) $b['keluar'],
                (string) ($b['hasil']['pesan'] ?? ''),
            );
        }

        return implode('', $baris);
    }

    /**
     * @param  array<int, array{ready: string, result: string}>  $berkas
     * @param  array<int, Process>  $proses
     */
    private function tungguSiap(array $berkas, int $jumlah, array $proses = []): void
    {
        $batas = microtime(true) + (self::TIMEOUT_MS / 1000);

        while (true) {
            $siap = 0;

            foreach ($berkas as $b) {
                if (File::exists($b['ready'])) {
                    $siap++;
                }
            }

            if ($siap >= $jumlah) {
                return;
            }

            if (microtime(true) > $batas) {
                // Keluaran worker ikut disertakan. Tanpa itu, kegagalan
                // "worker tidak siap" tidak bisa dibedakan dari worker yang
                // berhenti karena versi database atau konfigurasi koneksi.
                $keluaran = [];

                foreach ($proses as $i => $prosesWorker) {
                    $teks = trim($prosesWorker->getErrorOutput()."\n".$prosesWorker->getOutput());

                    if ($teks !== '') {
                        $keluaran[] = sprintf('worker-%d: %s', $i, $teks);
                    }
                }

                $this->fail(sprintf(
                    'Hanya %d dari %d worker yang siap.%s',
                    $siap,
                    $jumlah,
                    $keluaran === [] ? '' : "\n".implode("\n", $keluaran),
                ));
            }

            usleep(50000);
        }
    }

    /**
     * @param  array<string, mixed>  $tambahan
     * @return array<string, mixed>
     */
    private function payload(
        string $skenario,
        string $reservationId,
        string $aktorId,
        array $tambahan = [],
    ): array {
        $koneksi = (array) config('database.connections.'.config('database.default'));

        return array_merge([
            'skenario' => $skenario,
            'lembaga_id' => (string) session('lembaga_id'),
            'reservation_id' => $reservationId,
            'actor_id' => $aktorId,
            'db' => [
                'driver' => (string) $koneksi['driver'],
                'host' => (string) $koneksi['host'],
                'port' => (string) $koneksi['port'],
                'database' => (string) $koneksi['database'],
                'username' => (string) $koneksi['username'],
                'password' => (string) ($koneksi['password'] ?? ''),
            ],
            'expected_database' => (string) $koneksi['database'],
        ], $tambahan);
    }

    private function databaseHarapan(): string
    {
        $koneksi = (array) config('database.connections.'.config('database.default'));

        return (string) $koneksi['database'];
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    private function reservasiService(): CustomerCreditReservationService
    {
        return app(CustomerCreditReservationService::class);
    }

    /**
     * @return array{posted: string, reserved: string, available: string}
     */
    private function saldo(string $pelangganId): array
    {
        return app(CustomerCreditSaldoService::class)->saldo((string) session('lembaga_id'), $pelangganId);
    }

    private function faskesPelanggan(string $pelangganId): string
    {
        return (string) CustomerCredit::withoutGlobalScope('lembaga')
            ->whereKey($pelangganId)
            ->firstOrFail()
            ->faskes_id;
    }

    private function jumlahMutasiReservasi(string $reservationId): int
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('source_type', CustomerCreditMutation::SOURCE_RESERVASI)
            ->where('source_id', $reservationId)
            ->count();
    }

    /**
     * @return array<int, string>
     */
    private function idMutasiReservasi(string $reservationId): array
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('source_type', CustomerCreditMutation::SOURCE_RESERVASI)
            ->where('source_id', $reservationId)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    private function jumlahJurnalAlokasi(string $reservationId): int
    {
        $ids = $this->idMutasiReservasi($reservationId);

        if ($ids === []) {
            return 0;
        }

        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', CustomerCreditPostingService::REF_TYPE_JURNAL)
            ->whereIn('ref_id', $ids)
            ->count();
    }

    private function sisaPiutang(Invoice $invoice): string
    {
        $coaPiutang = $this->coaAktif('1105');

        return app(InvoiceArService::class)->saldoPiutang(
            (string) session('lembaga_id'),
            $invoice,
            (string) $coaPiutang->id,
        );
    }

    /**
     * Skema harus ada karena fixture di-commit dan dibaca proses lain.
     */
    private function pastikanSkemaAda(): void
    {
        if (! Schema::hasTable('customer_credit_reservation')) {
            \Artisan::call('migrate', ['--force' => true]);
        }
    }

    /**
     * Hapus baris fixture yang sudah di-commit.
     *
     * Test ini tidak memakai `RefreshDatabase`, jadi barisnya harus dihapus
     * sendiri supaya tidak bocor ke test lain.
     *
     * Pengecualian satu-satunya adalah baris tenant `lembaga` beserta baris
     * counter `jurnal_nomor_urut`-nya: keduanya dilindungi trigger dan FK
     * `RESTRICT`, jadi keduanya dihapus lewat `hapusCounterDanTenant()`.
     *
     * Urutan hapus mengikuti graf foreign key (anak → induk) dan **tidak**
     * bergantung pada `Schema::disableForeignKeyConstraints()`. Matikan FK
     * hanya benar-benar berlaku di MySQL; di PostgreSQL perintah itu
     * `SET CONSTRAINTS ALL DEFERRED` dan tidak melumpuhkan constraint yang
     * `NOT DEFERRABLE` — hasil cleanup di sana tetap gagal dengan pelanggaran
     * FK. Karena itu urutan hapus ditulis eksplisit supaya kedua engine
     * berperilaku sama.
     */
    private function bersihkanFixture(): void
    {
        $lembagaId = session('lembaga_id');

        if (! $lembagaId) {
            return;
        }

        $siklusIds = DB::table('siklus_akreditasi')->where('lembaga_id', $lembagaId)->pluck('id')->all();
        $invoiceIds = $siklusIds === []
            ? []
            : DB::table('invoice')->whereIn('siklus_id', $siklusIds)->pluck('id')->all();
        $akunIds = DB::table('akun_pengguna_lembaga')->where('lembaga_id', $lembagaId)->pluck('akun_pengguna_id')->all();
        $ledgerIds = $invoiceIds === []
            ? []
            : DB::table('ledger_entries')->whereIn('invoice_id', $invoiceIds)->pluck('id')->all();
        $jurnalIds = DB::table('jurnal_umum')->where('lembaga_id', $lembagaId)->pluck('id')->all();

        // ── Anak invoice dan anak ledger_entries ───────────────────────
        if ($invoiceIds !== []) {
            $this->hapusJikaAda('bukti_pembayaran', 'invoice_id', $invoiceIds);
            $this->hapusJikaAda('invoice_items', 'invoice_id', $invoiceIds);
            $this->hapusJikaAda('refund_requests', 'invoice_id', $invoiceIds);
        }

        if ($ledgerIds !== []) {
            $this->hapusJikaAda('pembayaran_honor_detail', 'ledger_entry_id', $ledgerIds);
            $this->hapusJikaAda('refund_requests', 'ledger_entry_id', $ledgerIds);
        }

        if ($invoiceIds !== []) {
            $this->hapusJikaAda('ledger_entries', 'invoice_id', $invoiceIds);
        }

        // ── Customer credit: mutasi merujuk jurnal & header ────────────
        $this->hapusBerdasarkanLembaga('customer_credit_mutation', $lembagaId);
        $this->hapusBerdasarkanLembaga('customer_credit_reservation', $lembagaId);

        // ── Jurnal umum: detail merujuk jurnal & coa ────────────────────
        if ($jurnalIds !== []) {
            $this->hapusJikaAda('jurnal_umum_detail', 'jurnal_umum_id', $jurnalIds);
        }

        $this->hapusBerdasarkanLembaga('jurnal_umum', $lembagaId);

        // ── Sisa tabel milik tenant ─────────────────────────────────────
        $this->hapusBerdasarkanLembaga('ledger_entries', $lembagaId);
        $this->hapusBerdasarkanLembaga('customer_credit', $lembagaId);
        $this->hapusBerdasarkanLembaga('audit_trail', $lembagaId);
        $this->hapusBerdasarkanLembaga('periode_tutup', $lembagaId);

        // Tabel lain yang membawa `lembaga_id`. Sebagian besar tidak punya
        // FK ke `lembaga`, jadi penghapusannya tidak diblokir — tapi baris
        // yang tertinggal akan menunjuk tenant yang sudah tidak ada, dan
        // itu bocor ke test lain.
        //
        // `jurnal_nomor_urut` sengaja TIDAK ada di daftar ini. Baris
        // counter dilindungi trigger `jurnal_nomor_urut_lindungi_hapus`
        // (BEFORE DELETE) di kedua engine: penghapusan ditolak dengan
        // "baris counter jurnal tidak boleh dihapus (bukti penerbitan
        // nomor)". Karena `jurnal_nomor_urut.lembaga_id` tidak nullable dan
        // FK-nya ke `lembaga` bersifat RESTRICT, konsekuensinya baris
        // tenant pun tidak boleh dihapus selama counter masih ada. Keduanya
        // ditangani terpisah di `hapusCounterDanTenant()`.
        foreach ([
            'kategori_jurnal',
            'konfigurasi_pajak',
            'konfigurasi_penugasan',
            'master_biaya_tenaga_ahli',
            'biaya_per_jenis_faskes',
            'jenis_faskes',
            'tenaga_ahli',
        ] as $tabel) {
            $this->hapusBerdasarkanLembaga($tabel, $lembagaId);
        }

        if ($invoiceIds !== []) {
            DB::table('invoice')->whereIn('id', $invoiceIds)->delete();
        }

        // Akun pengguna merujuk `faskes` dan `roles`, jadi harus dihapus
        // sebelum keduanya.
        if ($akunIds !== []) {
            DB::table('akun_pengguna_lembaga')->whereIn('akun_pengguna_id', $akunIds)->delete();
            DB::table('akun_pengguna')->whereIn('id', $akunIds)->delete();
        }

        $this->hapusBerdasarkanLembaga('pks', $lembagaId);
        $this->hapusBerdasarkanLembaga('siklus_akreditasi', $lembagaId);
        $this->hapusBerdasarkanLembaga('faskes', $lembagaId);

        // `lembaga` ↔ `coa` membentuk rujukan silang: `coa.lembaga_id` → `lembaga`
        // dan `lembaga.customer_credit_liability_coa_id` → `coa`. Keduanya
        // `RESTRICT`, jadi tidak ada urutan hapus yang memuaskan keduanya
        // sekaligus. Rujukan silangnya diputus lebih dulu dengan mengosongkan
        // kolom yang nullable itu; setelah itu `coa` boleh dihapus, lalu
        // `lembaga`.
        if (Schema::hasColumn('lembaga', 'customer_credit_liability_coa_id')) {
            DB::table('lembaga')
                ->where('id', $lembagaId)
                ->update(['customer_credit_liability_coa_id' => null]);
        }

        $this->hapusBerdasarkanLembaga('coa', $lembagaId);

        DB::table('role_privileges')->whereIn(
            'menu_action_id',
            DB::table('menu_actions')->where('modul', CustomerCreditHakAkses::MODUL)->pluck('id'),
        )->delete();

        DB::table('menu_actions')->where('modul', CustomerCreditHakAkses::MODUL)->delete();

        $roleIds = DB::table('roles')->whereIn('nama_role', CustomerCreditHakAkses::daftarPeran())->pluck('id');

        DB::table('role_privileges')->whereIn('role_id', $roleIds)->delete();

        // Peran customer credit **tidak** ter-scope tenant, jadi akun yang
        // memegang peran itu harus dihapus berdasarkan perannya — bukan
        // berdasarkan tenant. Akun yang tertinggal dari run sebelumnya
        // (mis. run yang gagal di tengah cleanup) akan memblokir penghapusan
        // `roles` lewat FK `akun_pengguna.role_id`.
        $akunPeranIds = DB::table('akun_pengguna')->whereIn('role_id', $roleIds)->pluck('id');

        if ($akunPeranIds->isNotEmpty()) {
            DB::table('akun_pengguna_lembaga')->whereIn('akun_pengguna_id', $akunPeranIds)->delete();
            DB::table('akun_pengguna')->whereIn('id', $akunPeranIds)->delete();
        }

        DB::table('roles')->whereIn('id', $roleIds)->delete();

        $this->hapusCounterDanTenant($lembagaId);
    }

    /**
     * Hapus baris counter jurnal milik tenant, lalu baris tenantnya.
     *
     * Baris `jurnal_nomor_urut` dilindungi trigger `BEFORE DELETE`
     * (`jurnal_nomor_urut_lindungi_hapus`) di kedua engine: penghapusan
     * ditolak dengan "baris counter jurnal tidak boleh dihapus (bukti
     * penerbitan nomor)". Karena `jurnal_nomor_urut.lembaga_id` tidak nullable
     * dengan FK `RESTRICT` ke `lembaga`, selama counter milik tenant itu ada,
     * baris tenantnya juga tidak boleh dihapus.
     *
     * Melepaskan trigger untuk sesaat lalu memasangnya kembali adalah satu-
     *-satunya cara mengembalikan database uji ke keadaan bersih: sisa counter
     * untuk tenant uji akan **terbaca** oleh audit sekuens jurnal dan ikut
     * menghitung partisi, sehingga test lain ikut gagal.
     *
     * Trigger dipasang kembali di dalam `finally`, sehingga tetap terpasang
     * walau penghapusan gagal di tengah jalan. Bila prosesnya sendiri mati
     * di antara keduanya, `migrate:fresh` pada run berikutnya memasang ulang
     * trigger dari migrasi aslinya — jadi kondisi itu tidak permanen.
     */
    private function hapusCounterDanTenant(string $lembagaId): void
    {
        $driver = DB::connection()->getDriverName();

        $adaCounter = Schema::hasTable('jurnal_nomor_urut')
            && DB::table('jurnal_nomor_urut')->where('lembaga_id', $lembagaId)->exists();

        if (! $adaCounter) {
            DB::table('lembaga')->where('id', $lembagaId)->delete();

            return;
        }

        $this->lepasPenjagaHapusCounter($driver);

        try {
            DB::table('jurnal_nomor_urut')->where('lembaga_id', $lembagaId)->delete();
            DB::table('lembaga')->where('id', $lembagaId)->delete();
        } finally {
            $this->pasangPenjagaHapusCounter($driver);
        }
    }

    /**
     * Lepas trigger penjaga penghapusan counter.
     *
     * SQL-nya mirrors migrasi
     * `2026_12_01_090000_protect_jurnal_nomor_urut_monotonic`.
     */
    private function lepasPenjagaHapusCounter(string $driver): void
    {
        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_lindungi_hapus');

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_lindungi_hapus ON jurnal_nomor_urut');

            return;
        }

        throw new RuntimeException("Driver database tidak didukung untuk trigger counter: {$driver}.");
    }

    /**
     * Pasang kembali trigger penjaga penghapusan counter.
     */
    private function pasangPenjagaHapusCounter(string $driver): void
    {
        if ($driver === 'mysql') {
            DB::unprepared(
                "CREATE TRIGGER jurnal_nomor_urut_lindungi_hapus
                BEFORE DELETE ON jurnal_nomor_urut
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'baris counter jurnal tidak boleh dihapus (bukti penerbitan nomor)';
                END"
            );

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared(
                "CREATE OR REPLACE FUNCTION jurnal_nomor_urut_lindungi_hapus() RETURNS trigger
                LANGUAGE plpgsql AS \$\$
                BEGIN
                    RAISE EXCEPTION 'baris counter jurnal tidak boleh dihapus (bukti penerbitan nomor)'
                        USING ERRCODE = 'check_violation';
                END;
                \$\$"
            );
            DB::unprepared(
                'CREATE TRIGGER jurnal_nomor_urut_lindungi_hapus
                BEFORE DELETE ON jurnal_nomor_urut
                FOR EACH ROW EXECUTE FUNCTION jurnal_nomor_urut_lindungi_hapus()'
            );

            return;
        }

        throw new RuntimeException("Driver database tidak didukung untuk trigger counter: {$driver}.");
    }

    /**
     * Hapus baris sebuah tabel yang punya kolom `lembaga_id`.
     */
    private function hapusBerdasarkanLembaga(string $tabel, string $lembagaId): void
    {
        if (Schema::hasTable($tabel) && Schema::hasColumn($tabel, 'lembaga_id')) {
            DB::table($tabel)->where('lembaga_id', $lembagaId)->delete();
        }
    }

    /**
     * Hapus baris sebuah tabel berdasarkan nilai kolom kunci fluff yang
     * dirujuk baris lain.
     *
     * @param  array<int, string>  $nilai
     */
    private function hapusJikaAda(string $tabel, string $kolom, array $nilai): void
    {
        if (! Schema::hasTable($tabel) || ! Schema::hasColumn($tabel, $kolom)) {
            return;
        }

        DB::table($tabel)->whereIn($kolom, $nilai)->delete();
    }

    private function hapusBerkasKerja(): void
    {
        if ($this->direktoriKerja !== '' && File::isDirectory($this->direktoriKerja)) {
            File::deleteDirectory($this->direktoriKerja);
        }
    }
}
