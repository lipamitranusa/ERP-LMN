<?php

namespace Tests\Feature;

use App\Exceptions\TanggalTransaksiBankException;
use App\Models\AkunPengguna;
use App\Models\AuditTrail;
use App\Models\BuktiPembayaran;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PeriodeTutup;
use App\Services\Keuangan\CustomerCreditPostingService;
use App\Services\Keuangan\CustomerCreditReservationService;
use App\Services\Keuangan\CustomerCreditSaldoService;
use App\Services\Keuangan\InvoiceArService;
use App\Services\Keuangan\SettlementJournalService;
use App\Services\Keuangan\TanggalTransaksiBankService;
use Illuminate\Support\Facades\DB;
use Tests\Concurrency\ConcurrencyTestHarness;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2B — konkurensi multi-proses yang **sungguhan**.
 *
 * ## Kenapa proses terpisah
 *
 * Pengujian konkurensi di dalam satu proses PHP tidak menguji apa pun: dua
 * permintaan dalam satu proses selalu diserialisasi, jadi perebutan kunci
 * baris tidak pernah terjadi. Test ini karena itu menjalankan **proses PHP
 * terpisah** (`tests/Concurrency/worker_c2b.php` dan
 * `tests/Concurrency/worker_reservasi.php`) yang berlomba pada baris yang
 * sama di database yang sama.
 *
 * ## Cakupan
 *
 * Balapan yang wajib diuji pada C.2B (menambah balapan C.2A yang tetap
 * dipertahankan):
 *
 *   1. Dua persetujuan refund berebut saldo yang tidak cukup.
 *   2. Refund versus alokasi berebut saldo yang sama.
 *   3. Refund yang sama dieksekusi banyak worker.
 *   4. Pembayaran terverifikasi yang sama dicatat ganda.
 *   5. Dua angsuran nominal sama yang terpisah.
 *   6. Settlement versus alokasi ke invoice yang sama.
 *   7. Pembatalan reservasi versus eksekusi refund.
 *   8. Koreksi moneter versus settlement.
 *   9. Penutupan periode versus posting settlement.
 *  10. Bukti tanggal transaksi bank yang saling bertentangan.
 *
 * ## Apa yang **tidak** dibuktikan test ini
 *
 * Perilaku penyedia pembayaran eksternal **tidak** diuji. Worker memakai
 * `FakeGateway` bawaan repositori, sehingga yang terbukti di sini adalah
 * perilaku *aplikasi* di bawah konkurensi — penguncian, idempotensi, dan
 * penghitungan jurnal — bukan perilaku gateway.
 *
 * ## Isolasi
 *
 * Test ini **tidak** memakai `RefreshDatabase`: fixture harus benar-benar
 * di-*commit* supaya proses lain bisa melihatnya. Baris fixture dihapus pada
 * `tearDown()`.
 *
 * @group batch-c2b
 */
class RefundSettlementConcurrencyTest extends TestCase
{
    use AccountingFixtures;
    use ConcurrencyTestHarness;
    use CustomerCreditWorkflowFixtures;

    /** Worker C.2B — skenario settlement, koreksi, refund, tanggal bank. */
    private const WORKER_C2B = 'tests/Concurrency/worker_c2b.php';

    /** Worker C.2A — skenario reservasi (setujui/batalkan/eksekusi/tutup periode). */
    private const WORKER_RESERVASI = 'tests/Concurrency/worker_reservasi.php';

    protected function evidencePrefix(): string
    {
        return 'C2B';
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

    // ═══════════════════════════════════════════════════════════════════
    // Balapan 1 — dua persetujuan refund berebut saldo yang tidak cukup
    // ═══════════════════════════════════════════════════════════════════

    public function test_dua_persetujuan_refund_berebut_saldo_hanya_satu_yang_berhasil(): void
    {
        [$staff, $manager, $pelangganId, $faskesId] = $this->siapkanDasar('3000000.00');

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $this->makeBukti($invoice, 3_000_000);

        // Dua reservasi refund masing-masing 2.000.000 — bersama-sama
        // melebihi saldo 3.000.000.
        $pertama = $this->reservasiRefund($staff, $pelangganId, $invoice, '2000000.00', 'c2b:konk:1:a');
        $kedua = $this->reservasiRefund($staff, $pelangganId, $invoice, '2000000.00', 'c2b:konk:1:b');

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => self::WORKER_RESERVASI,
                'payload' => $this->payload('setujui', (string) $pertama->id, $manager->id),
            ],
            [
                'jumlah' => 1,
                'worker' => self::WORKER_RESERVASI,
                'payload' => $this->payload('setujui', (string) $kedua->id, $manager->id),
            ],
        ]);

        $sukses = $this->hitungSukses($hasil);

        $this->assertSame(1, $sukses, sprintf(
            'Tepat satu persetujuan refund yang boleh berhasil. Aktual: %d.%s',
            $sukses,
            $this->ringkas($hasil),
        ));

        $saldo = $this->saldo($pelangganId);

        $this->assertSame('2000000.00', $saldo['reserved'], 'Dana yang tertahan tidak boleh melebihi saldo.');
        $this->assertSame('1000000.00', $saldo['available'], 'Saldo tersedia harus persis.');
        $this->assertGreaterThanOrEqual('0.00', $saldo['available'], 'Saldo tersedia tidak boleh negatif.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Balapan 2 — refund versus alokasi berebut saldo yang sama
    // ═══════════════════════════════════════════════════════════════════

    public function test_refund_dan_alokasi_berebut_saldo_yang_sama_tidak_boleh_melewati_saldo(): void
    {
        [$staff, $manager, $pelangganId, $faskesId] = $this->siapkanDasar('3000000.00');

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $this->makeBukti($invoice, 3_000_000);

        $refund = $this->reservasiRefund($staff, $pelangganId, $invoice, '2000000.00', 'c2b:konk:2:refund');
        $alokasi = app(CustomerCreditReservationService::class)->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '2000000.00',
            (string) $invoice->id, 'c2b:konk:2:alokasi',
        );

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => self::WORKER_RESERVASI,
                'payload' => $this->payload('setujui', (string) $refund->id, $manager->id),
            ],
            [
                'jumlah' => 1,
                'worker' => self::WORKER_RESERVASI,
                'payload' => $this->payload('setujui', (string) $alokasi->id, $manager->id),
            ],
        ]);

        $sukses = $this->hitungSukses($hasil);

        $this->assertLessThanOrEqual(1, $sukses, sprintf(
            'Refund dan alokasi tidak boleh sama-sama mengunci dana yang tidak cukup.%s',
            $this->ringkas($hasil),
        ));

        $saldo = $this->saldo($pelangganId);

        $this->assertSame('2000000.00', $saldo['reserved'], 'Hanya satu penahan yang boleh ada.');
        $this->assertSame('1000000.00', $saldo['available']);
        $this->assertGreaterThanOrEqual('0.00', $saldo['available'], 'Saldo tersedia tidak boleh negatif.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Balapan 3 — refund yang sama dieksekusi banyak worker
    // ═══════════════════════════════════════════════════════════════════

    public function test_eksekusi_refund_yang_sama_oleh_banyak_worker_hanya_satu_jurnal(): void
    {
        [$staff, $manager, $pelangganId, $faskesId] = $this->siapkanDasar('3000000.00');

        // Pemisahan tugas: pemohon tidak boleh mengeksekusi pengembalian
        // yang ia ajukan sendiri, dan manajer tidak memegang izin Eksekusi.
        // Jadi eksekutornya petugas keuangan yang lain.
        $eksekutor = $this->makeStaff();

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $this->makeBukti($invoice, 3_000_000);

        $reservasi = $this->reservasiRefund($staff, $pelangganId, $invoice, '1000000.00', 'c2b:konk:3');
        $disetujui = app(CustomerCreditReservationService::class)->setujui(
            $manager, (string) session('lembaga_id'), $reservasi,
        );

        $hasil = $this->jalankan([
            [
                'jumlah' => 5,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('eksekusi_refund', $eksekutor->id, [
                    'reservation_id' => (string) $disetujui->id,
                ]),
            ],
        ]);

        $this->assertSame(1, $this->hitungSukses($hasil), sprintf(
            'Hanya satu eksekusi refund yang boleh berhasil.%s',
            $this->ringkas($hasil),
        ));

        $this->assertSame(1, $this->jumlahMutasiRefund((string) $disetujui->id), 'Harus ada tepat satu mutasi refund.');
        $this->assertSame(1, $this->jumlahJurnalRefund((string) $disetujui->id), 'Harus ada tepat satu jurnal refund.');
        $this->assertSame(1, $this->jumlahSubledgerRefund((string) $invoice->id), 'Harus ada tepat satu entri subledger refund.');

        // Kewajiban kredit pelanggan turun **sekali**, bukan lima kali.
        $saldo = $this->saldo($pelangganId);

        $this->assertSame('2000000.00', $saldo['posted'], 'Dana keluar harus tepat sekali.');
        $this->assertSame('0.00', $saldo['reserved']);

        $reservasi->refresh();

        $this->assertSame(
            CustomerCreditReservation::STATUS_DIEXECUTE,
            $reservasi->status,
            'Reservasi harus berstatus dieksekusi.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Balapan 4 — pembayaran terverifikasi yang sama dicatat ganda
    // ═══════════════════════════════════════════════════════════════════

    public function test_pembayaran_terverifikasi_yang_sama_dicatat_ganda_hanya_satu_jurnal(): void
    {
        [$staff, , $pelangganId, $faskesId] = $this->siapkanDasar('3000000.00');

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $bukti = $this->makeBukti($invoice, 3_000_000);

        $hasil = $this->jalankan([
            [
                'jumlah' => 4,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('bank_masuk', $staff->id, [
                    'invoice_id' => (string) $invoice->id,
                    'bukti_id' => (string) $bukti->id,
                ]),
            ],
        ]);

        $this->assertSame(
            1,
            $this->jumlahJurnalSettlement((string) $bukti->id),
            sprintf('Hanya boleh ada satu jurnal settlement untuk satu bukti.%s', $this->ringkas($hasil)),
        );

        $this->assertSame(
            1,
            $this->jumlahAuditSettlement((string) $bukti->id),
            sprintf('Hanya boleh ada satu jejak audit jurnal settlement.%s', $this->ringkas($hasil)),
        );

        // 5.000.000 tagihan − 3.000.000 kas masuk = 2.000.000 sisa piutang.
        $this->assertSame('2000000.00', $this->sisaPiutang($invoice), 'Piutang invoice harus sesuai, bukan negatif.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Balapan 5 — dua angsuran nominal sama yang terpisah
    // ═══════════════════════════════════════════════════════════════════

    public function test_dua_angsuran_nominal_sama_terpisah_tercatat_masing_masing_satu_jurnal(): void
    {
        [$staff, , , $faskesId] = $this->siapkanDasar('3000000.00');

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $pertama = $this->makeBukti($invoice, 2_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-18');
        $kedua = $this->makeBukti($invoice, 2_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('bank_masuk', $staff->id, [
                    'invoice_id' => (string) $invoice->id,
                    'bukti_id' => (string) $pertama->id,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('bank_masuk', $staff->id, [
                    'invoice_id' => (string) $invoice->id,
                    'bukti_id' => (string) $kedua->id,
                ]),
            ],
        ]);

        $this->assertSame(1, $this->jumlahJurnalSettlement((string) $pertama->id), 'Satu bukti, satu jurnal.');
        $this->assertSame(1, $this->jumlahJurnalSettlement((string) $kedua->id), 'Satu bukti, satu jurnal.');

        // 5.000.000 tagihan − 2.000.000 − 2.000.000 = 1.000.000 sisa piutang.
        $this->assertSame('1000000.00', $this->sisaPiutang($invoice), sprintf(
            'Sisa piutang harus tepat.%s',
            $this->ringkas($hasil),
        ));
    }

    // ═══════════════════════════════════════════════════════════════════
    // Balapan 6 — settlement versus alokasi ke invoice yang sama
    // ═══════════════════════════════════════════════════════════════════

    public function test_settlement_dan_alokasi_ke_invoice_yang_sama_tidak_membuat_piutang_negatif(): void
    {
        [$staff, $manager, $pelangganId, $faskesId] = $this->siapkanDasar('5000000.00');

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $bukti = $this->makeBukti($invoice, 5_000_000);

        $alokasi = app(CustomerCreditReservationService::class)->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '5000000.00',
            (string) $invoice->id, 'c2b:konk:6:alokasi',
        );

        $disetujui = app(CustomerCreditReservationService::class)->setujui(
            $manager, (string) session('lembaga_id'), $alokasi,
        );

        // Tiga worker: dua mencatat settlement untuk bukti yang sama,
        // satu mengeksekusi alokasi ke invoice yang sama. Keduanya
        // menyentuh piutang invoice yang sama.
        $hasil = $this->jalankan([
            [
                'jumlah' => 2,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('bank_masuk', $staff->id, [
                    'invoice_id' => (string) $invoice->id,
                    'bukti_id' => (string) $bukti->id,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => self::WORKER_RESERVASI,
                'payload' => $this->payload('eksekusi', (string) $disetujui->id, $staff->id),
            ],
        ]);

        $sisa = $this->sisaPiutang($invoice);

        $this->assertGreaterThanOrEqual('0.00', $sisa, sprintf(
            'Piutang invoice tidak boleh menjadi negatif setelah settlement dan alokasi berebut.%s',
            $this->ringkas($hasil),
        ));

        // Satu bukti, satu jurnal settlement — berapa pun worker yang berlomba.
        $this->assertSame(1, $this->jumlahJurnalSettlement((string) $bukti->id));

        // Alokasi tidak boleh melebihi sisa piutang yang tercatat.
        $this->assertLessThanOrEqual(
            1,
            $this->jumlahJurnalAlokasi((string) $disetujui->id),
            'Alokasi tidak boleh membuat jurnal lebih dari satu.',
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Balapan 7 — pembatalan reservasi versus eksekusi refund
    // ═══════════════════════════════════════════════════════════════════

    public function test_pembatalan_versus_eksekusi_refund_hanya_satu_hasil_hukum(): void
    {
        [$staff, $manager, $pelangganId, $faskesId] = $this->siapkanDasar('3000000.00');

        $eksekutor = $this->makeStaff();

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $this->makeBukti($invoice, 3_000_000);

        $reservasi = $this->reservasiRefund($staff, $pelangganId, $invoice, '1000000.00', 'c2b:konk:7');
        $disetujui = app(CustomerCreditReservationService::class)->setujui(
            $manager, (string) session('lembaga_id'), $reservasi,
        );

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => self::WORKER_RESERVASI,
                'payload' => $this->payload('batalkan', (string) $disetujui->id, $staff->id),
            ],
            [
                'jumlah' => 1,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('eksekusi_refund', $eksekutor->id, [
                    'reservation_id' => (string) $disetujui->id,
                ]),
            ],
        ]);

        $disetujui->refresh();

        $status = (string) $disetujui->status;

        $this->assertContains(
            $status,
            [CustomerCreditReservation::STATUS_DIBATALKAN, CustomerCreditReservation::STATUS_DIEXECUTE],
            'Status akhir harus salah satu dari dua hasil yang sah.',
        );

        if ($status === CustomerCreditReservation::STATUS_DIEXECUTE) {
            $this->assertSame(1, $this->jumlahJurnalRefund((string) $disetujui->id), 'Refund dieksekusi: tepat satu jurnal.');
            $this->assertSame('2000000.00', $this->saldo($pelangganId)['posted'], 'Dana keluar tepat sekali.');
        } else {
            $this->assertSame(0, $this->jumlahJurnalRefund((string) $disetujui->id), 'Refund dibatalkan: tidak ada jurnal.');
            $this->assertSame('3000000.00', $this->saldo($pelangganId)['posted'], 'Dana tidak boleh keluar.');
        }

        // Penahan dana harus dilepas tepat sekali — tidak dobel, tidak tertinggal.
        $this->assertSame('0.00', $this->saldo($pelangganId)['reserved'], sprintf(
            'Penahan harus dilepas tepat sekali.%s',
            $this->ringkas($hasil),
        ));
    }

    // ═══════════════════════════════════════════════════════════════════
    // Balapan 8 — koreksi moneter versus settlement
    // ═══════════════════════════════════════════════════════════════════

    public function test_koreksi_moneter_versus_settlement_tidak_membuat_jurnal_ganda(): void
    {
        [$staff, , , $faskesId] = $this->siapkanDasar('3000000.00');

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $bukti = $this->makeBukti($invoice, 3_000_000);

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('koreksi', $staff->id, [
                    'invoice_id' => (string) $invoice->id,
                    'nominal_baru' => '6000000.00',
                    'idempotency_key' => 'c2b:konk:8:koreksi',
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('bank_masuk', $staff->id, [
                    'invoice_id' => (string) $invoice->id,
                    'bukti_id' => (string) $bukti->id,
                ]),
            ],
        ]);

        // Satu settlement untuk satu bukti.
        $this->assertSame(1, $this->jumlahJurnalSettlement((string) $bukti->id));

        // Satu identitas peristiwa koreksi → paling banyak satu jurnal koreksi.
        $this->assertLessThanOrEqual(
            1,
            $this->jumlahJurnalKoreksi((string) $invoice->id),
            sprintf('Satu peristiwa koreksi tidak boleh membuat dua jurnal.%s', $this->ringkas($hasil)),
        );

        $sisa = $this->sisaPiutang($invoice);

        $this->assertGreaterThanOrEqual('0.00', $sisa, sprintf(
            'Piutang invoice tidak boleh negatif setelah koreksi dan settlement.%s',
            $this->ringkas($hasil),
        ));
    }

    // ═══════════════════════════════════════════════════════════════════
    // Balapan 9 — penutupan periode versus posting settlement
    // ═══════════════════════════════════════════════════════════════════

    public function test_penutupan_periode_versus_posting_settlement_tidak_ada_jurnal_di_periode_tutup(): void
    {
        [$staff, $manager, , $faskesId] = $this->siapkanDasar('3000000.00');

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $bukti = $this->makeBukti($invoice, 3_000_000, BuktiPembayaran::STATUS_DITERIMA, '2026-03-20');

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => self::WORKER_RESERVASI,
                'payload' => $this->payload('tutup_periode', (string) $invoice->id, $manager->id, [
                    'tahun' => 2026,
                    'bulan' => 3,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('bank_masuk', $staff->id, [
                    'invoice_id' => (string) $invoice->id,
                    'bukti_id' => (string) $bukti->id,
                ]),
            ],
        ]);

        $tutup = $this->cariHasil($hasil, 'tutup_periode');
        $posting = $this->cariHasil($hasil, 'bank_masuk');

        // **Status "sukses" worker bukan berarti settlement berhasil.**
        // `recordArBankMasuk()` menangkap galat per bukti dan
        // mengembalikannya sebagai daftar `errors` — bukan exception. Jadi
        // settlement ke periode tertutup tetap dilaporkan sukses oleh worker,
        // padahal jurnalnya tidak pernah terbit. Yang diuji di sini karena
        // itu adalah **jurnal yang benar-benar ada**, bukan status worker.
        $jumlahJurnal = $this->jumlahJurnalSettlement((string) $bukti->id);

        if ($tutup['sukses']) {
            // Periode sudah ditutup. Jurnal settlement boleh ada **hanya**
            // kalau jurnal itu dibuat sebelum penutupan — artinya posting
            // menang balapan dan periodenya ditutup belakangan. Jurnal yang
            // dibuat setelah periode ditutup adalah pelanggaran.
            if ($jumlahJurnal > 0) {
                $this->assertTrue(
                    $this->jurnalDibuatSebelumPeriodeDitutup((string) $bukti->id),
                    sprintf(
                        'Jurnal settlement dibuat setelah periode ditutup — itu jurnal ke periode tertutup.%s',
                        $this->ringkas($hasil),
                    ),
                );
            }

            return;
        }

        // Penutupan periode ditolak: settlement tetap boleh terbit.
        $this->assertLessThanOrEqual(
            1,
            $jumlahJurnal,
            sprintf('Satu bukti hanya boleh menghasilkan satu jurnal settlement.%s', $this->ringkas($hasil)),
        );
    }

    /**
     * Apakah jurnal settlement dibuat sebelum periode ditutup?
     *
     * `@return bool` — false berarti jurnal tidak ada, atau periode tidak
     * pernah ditutup, atau jurnal dibuat setelah penutupan.
     */
    private function jurnalDibuatSebelumPeriodeDitutup(string $buktiId): bool
    {
        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
            ->where('ref_id', $buktiId)
            ->first();

        if (! $jurnal) {
            return false;
        }

        $periode = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('tahun', 2026)
            ->where('bulan', 3)
            ->first();

        if (! $periode || ! $periode->ditutup_pada) {
            return false;
        }

        return $jurnal->created_at->lte($periode->ditutup_pada);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Balapan 10 — bukti tanggal transaksi bank yang bertentangan
    // ═══════════════════════════════════════════════════════════════════

    public function test_bukti_tanggal_transaksi_bank_yang_bertentangan_tidak_dipakai_diam_diam(): void
    {
        [$staff, , , $faskesId] = $this->siapkanDasar('3000000.00');

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $bukti = $this->makeBukti($invoice, 3_000_000);

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('catat_tanggal_bank', $staff->id, [
                    'target_type' => TanggalTransaksiBankService::TARGET_BUKTI,
                    'target_id' => (string) $bukti->id,
                    'tanggal' => '2026-03-12',
                    'sumber' => TanggalTransaksiBankService::SUMBER_REKONSILIASI_BANK,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('catat_tanggal_bank', $staff->id, [
                    'target_type' => TanggalTransaksiBankService::TARGET_BUKTI,
                    'target_id' => (string) $bukti->id,
                    'tanggal' => '2026-03-14',
                    'sumber' => TanggalTransaksiBankService::SUMBER_REKONSILIASI_BANK,
                ]),
            ],
        ]);

        $tanggalTercatat = $this->tanggalTransaksiTercatat((string) $bukti->id);

        $this->assertLessThanOrEqual(
            2,
            count($tanggalTercatat),
            sprintf('Jejak tanggal transaksi bank tidak boleh melonjak.%s', $this->ringkas($hasil)),
        );

        if (count(array_unique($tanggalTercatat)) > 1) {
            // Dua tanggal berbeda untuk satu bukti → resolusi **harus**
            // menolak, bukan memilih salah satu.
            $ditolak = false;

            try {
                app(TanggalTransaksiBankService::class)->untuk(
                    (string) session('lembaga_id'),
                    TanggalTransaksiBankService::TARGET_BUKTI,
                    (string) $bukti->id,
                );
            } catch (TanggalTransaksiBankException $e) {
                $ditolak = true;
            }

            $this->assertTrue($ditolak, sprintf(
                'Bukti tanggal yang bertentangan harus ditolak saat dibaca.%s',
                $this->ringkas($hasil),
            ));
        }
    }

    public function test_tanggal_transaksi_bank_yang_sama_dicatat_banyak_worker_tidak_menggandakan_bukti(): void
    {
        [$staff, , , $faskesId] = $this->siapkanDasar('3000000.00');

        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $faskesId);
        $bukti = $this->makeBukti($invoice, 3_000_000);

        $hasil = $this->jalankan([
            [
                'jumlah' => 4,
                'worker' => self::WORKER_C2B,
                'payload' => $this->payloadSkenario('catat_tanggal_bank', $staff->id, [
                    'target_type' => TanggalTransaksiBankService::TARGET_BUKTI,
                    'target_id' => (string) $bukti->id,
                    'tanggal' => '2026-03-12',
                    'sumber' => TanggalTransaksiBankService::SUMBER_REKONSILIASI_BANK,
                ]),
            ],
        ]);

        $tanggalTercatat = $this->tanggalTransaksiTercatat((string) $bukti->id);

        $this->assertSame(
            ['2026-03-12'],
            array_values(array_unique($tanggalTercatat)),
            sprintf('Tanggal transaksi bank tidak boleh ambigu.%s', $this->ringkas($hasil)),
        );

        $dasar = app(TanggalTransaksiBankService::class)->untukSettlement($bukti, (string) session('lembaga_id'));

        $this->assertSame('2026-03-12', $dasar['tanggal']->toDateString());
        $this->assertTrue($dasar['terverifikasi'], 'Tanggal yang tercatat harus berstatus terverifikasi.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * @return array{0: AkunPengguna, 1: AkunPengguna, 2: string, 3: string}
     *                                                                       staff, manager, id pelanggan, id faskes
     */
    private function siapkanDasar(string $saldo): array
    {
        $this->siapkanTenantC2A('Lembaga Uji C.2B');

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId, $faskesId] = $this->makePelanggan($saldo);

        return [$staff, $manager, $pelangganId, $faskesId];
    }

    private function reservasiRefund(
        AkunPengguna $pemohon,
        string $pelangganId,
        Invoice $invoice,
        string $nominal,
        string $kunci,
    ): CustomerCreditReservation {
        return app(CustomerCreditReservationService::class)->ajukan(
            $pemohon, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_REFUND, $nominal,
            (string) $invoice->id, $kunci,
        );
    }

    /**
     * @return array{posted: string, reserved: string, available: string}
     */
    private function saldo(string $pelangganId): array
    {
        return app(CustomerCreditSaldoService::class)->saldo((string) session('lembaga_id'), $pelangganId);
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

    private function jumlahJurnalSettlement(string $buktiId): int
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
            ->where('ref_id', $buktiId)
            ->count();
    }

    private function jumlahAuditSettlement(string $buktiId): int
    {
        $baris = AuditTrail::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('aksi', 'settlement.jurnal_created')
            ->get();

        $n = 0;

        foreach ($baris as $b) {
            if ((string) (data_get($b->data_sesudah, 'ref_id') ?? '') === $buktiId) {
                $n++;
            }
        }

        return $n;
    }

    private function jumlahMutasiRefund(string $reservationId): int
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('source_type', CustomerCreditMutation::SOURCE_RESERVASI_REFUND)
            ->where('source_id', $reservationId)
            ->count();
    }

    private function jumlahJurnalRefund(string $reservationId): int
    {
        $ids = $this->idMutasi($reservationId, CustomerCreditMutation::SOURCE_RESERVASI_REFUND);

        if ($ids === []) {
            return 0;
        }

        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', CustomerCreditPostingService::REF_TYPE_JURNAL)
            ->whereIn('ref_id', $ids)
            ->count();
    }

    private function jumlahSubledgerRefund(string $invoiceId): int
    {
        return DB::table('ledger_entries')
            ->where('invoice_id', $invoiceId)
            ->where('tipe', LedgerEntry::TIPE_REFUND_KREDIT)
            ->count();
    }

    private function jumlahJurnalAlokasi(string $reservationId): int
    {
        $ids = $this->idMutasi($reservationId, CustomerCreditMutation::SOURCE_RESERVASI);

        if ($ids === []) {
            return 0;
        }

        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', CustomerCreditPostingService::REF_TYPE_JURNAL)
            ->whereIn('ref_id', $ids)
            ->count();
    }

    private function jumlahJurnalKoreksi(string $invoiceId): int
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', 'koreksi_moneter')
            ->where('ref_id', $invoiceId)
            ->count();
    }

    /**
     * @return array<int, string>
     */
    private function idMutasi(string $reservationId, string $sourceType): array
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('source_type', $sourceType)
            ->where('source_id', $reservationId)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * Tanggal transaksi bank yang tercatat untuk satu bukti.
     *
     * @return array<int, string>
     */
    private function tanggalTransaksiTercatat(string $buktiId): array
    {
        $baris = DB::table('audit_trail')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->where('target_type', TanggalTransaksiBankService::TARGET_BUKTI)
            ->where('target_id', $buktiId)
            ->where('aksi', TanggalTransaksiBankService::AKSI_TERVERIFIKASI)
            ->get();

        $tanggal = [];

        foreach ($baris as $b) {
            $isi = json_decode((string) $b->data_sesudah, true);
            $tanggal[] = (string) ($isi['tanggal'] ?? '');
        }

        return $tanggal;
    }
}
