<?php

namespace Tests\Feature;

use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditException;
use App\Models\AkunPengguna;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditReservation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\CustomerCreditReconciliationService;
use App\Services\Keuangan\CustomerCreditReservationService;
use App\Services\Keuangan\CustomerCreditSaldoService;
use App\Services\Keuangan\Desimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\CustomerCreditWorkflowFixtures;
use Tests\TestCase;

/**
 * Batch C.2A — alokasi dana kredit pelanggan ke piutang invoice.
 *
 * Yang diuji:
 *
 *   - Jurnal alokasi: **Dr Kewajiban Kredit Pelanggan / Cr Piutang Usage**
 *     — akun piutang diturunkan dari jurnal invoice itu sendiri, bukan
 *     kode akun yang dikodekan di keras.
 *   - Alokasi **tidak** mengubah status pembayaran invoice dan tidak
 *     membuat bukti pembayaran: yang dipindahkan adalah kewajiban, bukan
 *     uang masuk.
 *   - Alokasi ke invoice pelanggan lain ditolak.
 *   - Alokasi ke invoice dengan komponen pajak diblokir (Batch C.3).
 *   - Dana yang pelanggannya belum teridentifikasi diblokir.
 *   - Alokasi melebihi sisa piutang ditolak.
 *
 * @group batch-c2a
 */
class CustomerCreditAllocationTest extends TestCase
{
    use AccountingFixtures;
    use CustomerCreditWorkflowFixtures;
    use RefreshDatabase;

    private function reservasiService(): CustomerCreditReservationService
    {
        return app(CustomerCreditReservationService::class);
    }

    private function saldoService(): CustomerCreditSaldoService
    {
        return app(CustomerCreditSaldoService::class);
    }

    /**
     * @return array{0: string, 1: string} id pelanggan dan id faskes
     */
    private function pelangganDenganDana(string $nominal = '3000000.00'): array
    {
        return $this->makePelanggan($nominal);
    }

    private function faskesPelanggan(string $pelangganId): string
    {
        return (string) CustomerCredit::withoutGlobalScope('lembaga')
            ->whereKey($pelangganId)
            ->firstOrFail()
            ->faskes_id;
    }

    /**
     * Reservasi alokasi yang sudah disetujui.
     *
     * @return array{0: CustomerCreditReservation, 1: Invoice}
     */
    private function reservasiDisetujui(
        AkunPengguna $staff,
        AkunPengguna $manager,
        string $pelangganId,
        Invoice $invoice,
        string $nominal = '1000000.00',
        string $kunci = 'cc:alokasi:1',
    ): array {
        $reservasi = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, $nominal,
            (string) $invoice->id, $kunci,
        );

        $disetujui = $this->reservasiService()->setujui(
            $manager, (string) session('lembaga_id'), $reservasi,
        );

        return [$disetujui, $invoice];
    }

    // ═══════════════════════════════════════════════════════════════════
    // Jurnal dan subledger
    // ═══════════════════════════════════════════════════════════════════

    public function test_alokasi_membuat_jurnal_kewajiban_kredit_ke_piutang_usaha(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        [$disetujui] = $this->reservasiDisetujui($staff, $manager, $pelangganId, $invoice);

        $hasil = $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);

        $jurnal = $hasil['jurnal'];
        $this->assertNotNull($jurnal);

        $detail = $jurnal->details()->get()->keyBy('coa_id');

        $coaKewajiban = $this->coaAktif('2108');
        $coaPiutang = $this->coaAktif('1105');

        $this->assertSame(
            '1000000.00',
            (string) $detail[$coaKewajiban->id]->debit,
            'Kewajiban kredit pelanggan harus didebit — kewajiban berpindah ke piutang.'
        );
        $this->assertSame(
            '1000000.00',
            (string) $detail[$coaPiutang->id]->kredit,
            'Piutang usaha harus dikredit — piutang berkurang.'
        );
        $this->assertSame(
            (string) $jurnal->total_debit,
            (string) $jurnal->total_kredit,
            'Jurnal alokasi harus seimbang.'
        );
    }

    public function test_alokasi_menurunkan_saldo_piutang_dan_menaikkan_kewajiban(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $piutangSebelum = $this->glNettoCoa($this->coaAktif('1105')->id);
        $kewajibanSebelum = $this->glNettoCoa($this->coaAktif('2108')->id);

        [$disetujui] = $this->reservasiDisetujui($staff, $manager, $pelangganId, $invoice);

        $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);

        $this->assertSame(
            Desimal::kurang($piutangSebelum, '1000000.00'),
            $this->glNettoCoa($this->coaAktif('1105')->id),
            'Saldo piutang invoice harus turun sebesar alokasi.'
        );

        // Kewajiban adalah saldo kredit, jadi netonya negatif. Alokasi
        // mengurangi kewajiban —-artinya netonya bergerak menuju nol.
        $this->assertSame(
            Desimal::tambah($kewajibanSebelum, '1000000.00'),
            $this->glNettoCoa($this->coaAktif('2108')->id),
            'Saldo kewajiban kredit pelanggan harus turun sebesar alokasi.'
        );
    }

    public function test_alokasi_tidak_mengaku_penerimaan_kas_tetapi_menyinkronkan_status_pembayaran(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $kasSebelum = (float) $invoice->totalDiterima();

        [$disetujui] = $this->reservasiDisetujui($staff, $manager, $pelangganId, $invoice);

        $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);

        $invoice->refresh();

        // Alokasi menutup piutang di buku besar, jadi status invoice ikut
        // disinkronkan (Batch C.2B). Yang tidak boleh terjadi adalah
        // pengakuan kas yang tidak pernah terjadi.
        $this->assertSame(
            Invoice::STATUS_SEBAGIAN,
            (string) $invoice->status,
            'Status pembayaran invoice harus mencerminkan penyelesaian yang sebenarnya.'
        );

        $this->assertSame(
            0,
            DB::table('bukti_pembayaran')->where('invoice_id', $invoice->id)->count(),
            'Alokasi tidak boleh membuat bukti pembayaran.'
        );

        $this->assertSame(
            0,
            LedgerEntry::withoutGlobalScope('lembaga')
                ->where('invoice_id', $invoice->id)
                ->where('tipe', LedgerEntry::TIPE_PIUTANG_LUNAS)
                ->count(),
            'Alokasi kewajiban bukan penerimaan kas — entri piutang_lunas tidak boleh dibuat.'
        );

        $this->assertSame(
            $kasSebelum,
            (float) $invoice->totalDiterima(),
            'Jumlah kas yang diterima tidak boleh berubah karena alokasi kredit.'
        );
    }

    public function test_alokasi_mencatat_entri_subledger_operasional(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        [$disetujui] = $this->reservasiDisetujui($staff, $manager, $pelangganId, $invoice);

        $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);

        $entri = LedgerEntry::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_ALOKASI_KREDIT)
            ->first();

        $this->assertNotNull($entri, 'Alokasi harus punya entri subledger pada invoice tujuan.');
        $this->assertSame(
            '-1000000.00',
            (string) $entri->nominal_neto,
            'Nominal neto alokasi negatif — piutang berkurang.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Penolakan
    // ═══════════════════════════════════════════════════════════════════

    public function test_alokasi_melebihi_sisa_piutang_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(1_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        [$disetujui] = $this->reservasiDisetujui($staff, $manager, $pelangganId, $invoice, '2000000.00', 'cc:alokasi:lebih');

        $this->expectException(CustomerCreditException::class);
        $this->expectExceptionMessage('melebihi sisa piutang');

        $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);
    }

    public function test_alokasi_ke_invoice_pelanggan_lain_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');

        // Invoice milik faskes lain.
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', null);

        // Permintaan dengan target milik pelanggan lain ditolak sejak awal:
        // permintaan seperti ini tidak akan pernah bisa dieksekusi.
        $this->expectException(CustomerCreditException::class);
        $this->expectExceptionMessage('bukan milik pelanggan yang sama');

        $this->reservasiDisetujui($staff, $manager, $pelangganId, $invoice, '1000000.00', 'cc:alokasi:pelanggan-lain');
    }

    public function test_alokasi_ke_invoice_dengan_komponen_pajak_diblokir(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        // Tambahkan akun utang PPN pada jurnal pengakuan invoice, sehingga
        // invoice terlihat memuat komponen pajak.
        $this->tambahKomponenPajakPadaAkrual($invoice);

        [$disetujui] = $this->reservasiDisetujui($staff, $manager, $pelangganId, $invoice, '1000000.00', 'cc:alokasi:pajak');

        $this->expectException(CustomerCreditBlockedException::class);
        $this->expectExceptionMessage('Batch C.3');

        $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);
    }

    public function test_alokasi_dana_belum_teridentifikasi_diblokir(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        // Pelanggan atas dana ini belum ditentukan.
        CustomerCredit::withoutGlobalScope('lembaga')
            ->whereKey($pelangganId)
            ->update(['faskes_id' => null]);

        $this->expectException(CustomerCreditBlockedException::class);
        $this->expectExceptionMessage('belum teridentifikasi');

        $this->reservasiDisetujui($staff, $manager, $pelangganId, $invoice, '1000000.00', 'cc:alokasi:belum-teridentifikasi');
    }

    public function test_eksekusi_ulang_reservasi_yang_sudah_dieksekusi_ditolak(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        [$disetujui] = $this->reservasiDisetujui($staff, $manager, $pelangganId, $invoice);

        $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);

        $this->expectException(CustomerCreditException::class);

        $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Rekonsiliasi
    // ═══════════════════════════════════════════════════════════════════

    public function test_rekonsiliasi_melaporkan_reservasi_dieksekusi_dengan_satu_mutasi(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        $disetujui = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '1000000.00',
            (string) $invoice->id, 'cc:rek:1',
        );

        $disetujui = $this->reservasiService()->setujui(
            $manager, (string) session('lembaga_id'), $disetujui,
        );

        $this->reservasiService()->eksekusi($staff, (string) session('lembaga_id'), $disetujui);

        $hasil = app(CustomerCreditReconciliationService::class)->tenant((string) session('lembaga_id'));

        $baris = collect($hasil['reservasi'])->firstWhere('reservasi_id', (string) $disetujui->id);

        $this->assertNotNull($baris, 'Reservasi harus muncul di rekonsiliasi.');
        $this->assertSame(1, $baris['jumlah_mutasi_alokasi']);
        $this->assertSame('2000000.00', $baris['posted']);
        $this->assertSame('0.00', $baris['reserved']);

        $kodeTemuan = array_column($hasil['temuan'], 'kode');
        $this->assertNotContains('RESERVASI_EKSEKUSI_TANPA_MUTASI', $kodeTemuan);
        $this->assertNotContains('SALDO_TERSEDIA_NEGATIF', $kodeTemuan);
    }

    public function test_rekonsiliasi_melaporkan_saldo_tersedia_negatif_sebagai_pelanggaran_invarian(): void
    {
        $this->siapkanTenantC2A();

        $staff = $this->makeStaff();
        $manager = $this->makeManager();
        [$pelangganId] = $this->pelangganDenganDana('3000000.00');
        [$invoice] = $this->makeInvoiceTerakru(5_000_000, '2026-03-10', $this->faskesPelanggan($pelangganId));

        // Dua reservasi disetujui yang bersama-sama melebihi saldo.
        $pertama = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '2000000.00',
            (string) $invoice->id, 'cc:rek:a',
        );
        $kedua = $this->reservasiService()->ajukan(
            $staff, (string) session('lembaga_id'), $pelangganId,
            CustomerCreditReservation::TIPE_ALOKASI, '2000000.00',
            (string) $invoice->id, 'cc:rek:b',
        );

        $this->reservasiService()->setujui($manager, (string) session('lembaga_id'), $pertama);

        // Status kedua dipaksakan lewat DB supaya keadaan yang tidak
        // mungkin terjadi di alur normal bisa diuji.
        CustomerCreditReservation::withoutGlobalScope('lembaga')
            ->whereKey($kedua->id)
            ->update([
                'status' => CustomerCreditReservation::STATUS_DISETUJUI,
                'decided_by' => (string) $manager->id,
                'decided_at' => now(),
            ]);

        $hasil = app(CustomerCreditReconciliationService::class)->tenant((string) session('lembaga_id'));

        $kodeTemuan = array_column($hasil['temuan'], 'kode');

        $this->assertContains(
            'SALDO_TERSEDIA_NEGATIF',
            $kodeTemuan,
            'Saldo tersedia negatif harus dilaporkan sebagai pelanggaran invarian, bukan dijepitkan.'
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Tambahkan satu akun utang PPN pada jurnal pengakuan invoice,
     * sehingga invoice terlihat memuat komponen pajak.
     */
    private function tambahKomponenPajakPadaAkrual(Invoice $invoice): void
    {
        $akrual = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->firstOrFail();

        $coaPpn = $this->coaAktif('2104');
        $coaPiutang = $this->coaAktif('1105');

        // Jurnal pengakuan dengan pajak: Dr Piutang 6.000.000 /
        // Cr Pendapatan 5.000.000 / Cr Utang PPN 1.000.000.
        DB::table('jurnal_umum_detail')
            ->where('jurnal_umum_id', $akrual->id)
            ->where('coa_id', $coaPiutang->id)
            ->update(['debit' => '6000000.00']);

        DB::table('jurnal_umum_detail')->insert([
            'id' => (string) Str::uuid(),
            'jurnal_umum_id' => $akrual->id,
            'coa_id' => $coaPpn->id,
            'debit' => '0.00',
            'kredit' => '1000000.00',
        ]);

        DB::table('jurnal_umum')->where('id', $akrual->id)->update([
            'total_debit' => '6000000.00',
            'total_kredit' => '6000000.00',
        ]);
    }
}
