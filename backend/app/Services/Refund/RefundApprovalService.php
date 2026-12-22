<?php

namespace App\Services\Refund;

use App\Exceptions\RefundAuthorizationException;
use App\Exceptions\RefundException;
use App\Exceptions\RefundValidationException;
use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\RefundRequest;
use App\Models\SiklusAkreditasi;
use App\Services\AuditService;
use App\Services\Keuangan\Desimal;
use App\Services\Keuangan\RefundInvoiceJournalService;
use App\Services\Payment\InvoicePaidCalculator;
use App\Services\Payment\PaymentGatewayManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Alur pengembalian dana pada invoice — jalur lama `refund_requests`.
 *
 * ## Bentuk kontrol (Batch C.2B — C2A-F7)
 *
 *   - **Aktor** selalu dari token autentikasi, tidak pernah dari body.
 *   - **Tenant** diturunkan dari sumber dayanya sendiri
 *     (`invoice.siklus.lembaga_id`), bukan dari session dan bukan dari
 *     nilai kiriman klien. Akun harus anggota tenant itu.
 *   - **Pemisahan tugas ditegakkan di lapisan servis**, bukan hanya di
 *     middleware: pemohon tidak boleh menyetujui **maupun menolak**
 *     permintaannya sendiri, dan pemohon tidak boleh mengeksekusinya.
 *     Middleware hanya menahan according aturan privilege; satu akun bisa
 *     memegang izin gabungan, jadi aturan ini harus hidup di servis.
 *   - **Eksekusi** memanggil gateway **di dalam** transaksi, setelah baris
 *     refund dikunci. Dengan begitu dua eksekusi paralel tidak bisa
 *     sama-sama memanggil gateway.
 *   - **Hanya hasil yang terkonfirmasi** yang boleh menghasilkan efek
 *     keuangan. Permintaan, persetujuan, timeout, atau respons yang belum
 *     terverifikasi **bukan** arus kas keluar.
 *
 * ## Batas akuntansi
 *
 * Jalur ini **tidak** membuat jurnal umum untuk refund yang tidak punya
 * bukti buku besar yang cukup (jurnal akrual pendapatan atau jurnal
 * penerimaan kas invoice belum posted). Kebijakan akuntansi untuk refund
 * tingkat invoice (akun mana yang didebit) belum disetujui, dan
 * menusyaratkan penomoran/akun final adalah keputusan akuntan — bukan
 * implementasi Batch C.2B. Yang dibuat di sini hanya entri subledger
 * operasional; ACC-05 untuk jalur ini **tetap terbuka** dan dilaporkan
 * sebagai penghalang rilis.
 *
 * Case yang **didukung** sudah dibukukan: pengembalian atas invoice yang
 * masih valid, yang piutangnya masih bisa ditagih, dan yang pembayaran
 * aslinya sudah posted di buku besar. Arahnya `Dr Piutang Usaha /
 * Cr Kas-Bank`, dengan akun diambil dari jurnal invoice itu sendiri —
 * lihat `RefundInvoiceJournalService`.
 *
 * Cakupan ACC-05 yang **ditutup** Batch C.2B adalah refund kredit pelanggan
 * (`CustomerCreditRefundService`), yang jurnal dan mutasinya sudah
 * disetujui lisan oleh akuntan untuk lingkup C.1B/C.2B.
 */
class RefundApprovalService
{
    /** Modul tempat izin refund berada. */
    public const MODUL = 'Kontrak & Invoicing';

    /** Mengajukan permintaan refund. */
    public const AKSI_AJUKAN = 'Tambah';

    /** Memeriksa keputusan atas permintaan refund. */
    public const AKSI_KEPUTUSAN = 'Setujui';

    /** Mengeksekusi refund yang sudah disetujui. */
    public const AKSI_EKSEKUSI = 'Setujui';

    /**
     * Status respons gateway yang berarti "refund sudah benar-benar terjadi".
     *
     * Status lain — termasuk `pending`, `failed`, atau status kosong —
     * berarti belum ada arus kas keluar, jadi tidak boleh menghasilkan
     * entri ledger.
     */
    public const STATUS_GATEWAY_TERKONFIRMASI = ['processed', 'success', 'settled', 'refunded'];

    public function __construct(
        private AuditService $audit,
        private PaymentGatewayManager $gateways,
        private RefundOperationLedger $ledger,
        private ?RefundInvoiceJournalService $jurnalRefund = null,
        private ?InvoicePaidCalculator $paidCalculator = null,
    ) {}

    /**
     * Layanan jurnal pengembalian invoice.
     *
     * Opsional supaya instance yang dibuat tanpa constructor (partial mock
     * pada tes) tetap bisa dipakai; resolution dilakukan lewat container.
     */
    private function jurnalRefund(): RefundInvoiceJournalService
    {
        return $this->jurnalRefund ??= app(RefundInvoiceJournalService::class);
    }

    /**
     * Layanan penghitungan ulang status invoice.
     */
    private function paidCalculator(): InvoicePaidCalculator
    {
        return $this->paidCalculator ??= app(InvoicePaidCalculator::class);
    }

    /**
     * Status terakhir dari penyedia pada percobaan yang sedang berjalan.
     *
     * Dipakai untuk membedakan "uang pasti tidak keluar" dari "hasilnya
     * tidak diketahui" ketika percobaan gagal.
     */
    private string $statusPenyediaTerakhir = '';

    /**
     * Apakah panggilan ke penyedia sudah dimasuki pada percobaan ini.
     */
    private bool $dispatchDimasuki = false;

    // ═══════════════════════════════════════════════════════════════════
    // Pengajuan
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Ajukan refund atas invoice.
     *
     * @param  string  $nominal  string desimal — bukan float
     *
     * @throws RefundAuthorizationException
     * @throws RefundException
     */
    public function ajukan(
        AkunPengguna $aktor,
        Invoice $invoice,
        string $nominal,
        string $alasan,
    ): RefundRequest {
        $lembagaId = $this->lembagaDariInvoice($invoice);

        $this->assertIzin($aktor, self::AKSI_AJUKAN);
        $this->assertAnggotaLembaga($aktor, $lembagaId);

        if (trim($alasan) === '') {
            throw new RefundException('Alasan refund wajib diisi.');
        }

        $nominalDesimal = Desimal::dari($nominal, 'nominal refund');

        if (! Desimal::lebihBesar(
            $nominalDesimal,
            Desimal::nol(),
        )) {
            throw new RefundException('Nominal refund harus lebih besar dari nol.');
        }

        // Refund tidak boleh melebihi nilai yang benar-benar diterima.
        // `totalDiterima()` hanya menghitung bukti berstatus "diterima",
        // jadi refund atas pembayaran yang belum diverifikasi ditolak di
        // sini — bukan discovered saat uang sudah keluar.
        $sisa = $this->sisaTagihanTepat($invoice);

        if (! Desimal::lebihBesar($sisa, Desimal::nol())) {
            throw new RefundException(
                'Invoice tidak punya sisa pembayaran yang bisa direfund. Refund hanya boleh '
                .'atas pembayaran yang sudah diterima.'
            );
        }

        if (Desimal::lebihBesar($nominalDesimal, $sisa)) {
            throw new RefundValidationException(sprintf(
                'Nominal refund melebihi sisa pembayaran invoice (sisa %s).',
                $sisa,
            ));
        }

        $refund = RefundRequest::create([
            'invoice_id' => $invoice->id,
            'requested_by' => $aktor->id,
            'alasan' => $alasan,
            'nominal' => $nominalDesimal,
            'status' => RefundRequest::STATUS_REQUESTED,
        ]);

        $this->audit->log('refund.requested', 'refund_request', (string) $refund->id, [
            'invoice_id' => (string) $invoice->id,
            'nominal' => $nominalDesimal,
            'lembaga_id' => $lembagaId,
        ], $lembagaId);

        return $refund;
    }

    /**
     * Daftar refund yang menunggu keputusan, **hanya** untuk satu tenant.
     *
     * Query tidak bergantung pada session: filter tenant ditulis eksplisit
     * supaya daftar ini tidak pernah bocor ke tenant lain.
     *
     * @return Collection<int, RefundRequest>
     */
    public function daftarPending(string $lembagaId): Collection
    {
        $idInvoice = Invoice::withoutGlobalScope('lembaga')
            ->select('invoice.id')
            ->join('siklus_akreditasi', 'siklus_akreditasi.id', '=', 'invoice.siklus_id')
            ->where('siklus_akreditasi.lembaga_id', $lembagaId)
            ->pluck('invoice.id');

        return RefundRequest::withoutGlobalScope('lembaga')
            ->whereIn('status', [
                RefundRequest::STATUS_REQUESTED,
                RefundRequest::STATUS_APPROVED,
            ])
            ->whereIn('invoice_id', $idInvoice)
            ->with(['invoice.siklus.faskes', 'requester', 'approver'])
            ->orderBy('created_at')
            ->get();
    }

    // ═══════════════════════════════════════════════════════════════════
    // Keputusan
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Setujui permintaan refund.
     *
     * @throws RefundAuthorizationException
     * @throws RefundException
     */
    public function approve(
        AkunPengguna $aktor,
        RefundRequest $refund,
        ?string $catatan = null,
    ): RefundRequest {
        $lembagaId = $this->lembagaDariRefund($refund);

        $this->assertIzin($aktor, self::AKSI_KEPUTUSAN);
        $this->assertAnggotaLembaga($aktor, $lembagaId);
        $this->assertBukanPemohon($aktor, (string) $refund->requested_by);

        return DB::transaction(function () use ($aktor, $lembagaId, $refund, $catatan) {
            $terkunci = $this->kunciRefund($lembagaId, $refund);

            if ($terkunci->status !== RefundRequest::STATUS_REQUESTED) {
                throw new RefundException(sprintf(
                    'Refund tidak dalam status "%s" (saat ini: "%s").',
                    RefundRequest::STATUS_REQUESTED,
                    (string) $terkunci->status,
                ));
            }

            $terkunci->update([
                'status' => RefundRequest::STATUS_APPROVED,
                'approved_by' => $aktor->id,
                'tanggal_approved' => now(),
                'catatan_approval' => $catatan,
            ]);

            $this->audit->log('refund.approved', 'refund_request', (string) $terkunci->id, [
                'nominal' => (string) $terkunci->nominal,
                'invoice_id' => (string) $terkunci->invoice_id,
                'status' => RefundRequest::STATUS_APPROVED,
                'lembaga_id' => $lembagaId,
            ], $lembagaId);

            return $terkunci->fresh();
        });
    }

    /**
     * Tolak permintaan refund.
     *
     * Penolakan oleh pemohon sendiri **ditolak** — sama seperti persetujuan.
     * Menolak permintaan sendiri bisa dipakai untuk membebaskan dana tanpa
     * jejak.
     *
     * @throws RefundAuthorizationException
     * @throws RefundException
     */
    public function reject(
        AkunPengguna $aktor,
        RefundRequest $refund,
        string $alasan,
    ): RefundRequest {
        $lembagaId = $this->lembagaDariRefund($refund);

        $this->assertIzin($aktor, self::AKSI_KEPUTUSAN);
        $this->assertAnggotaLembaga($aktor, $lembagaId);
        $this->assertBukanPemohon($aktor, (string) $refund->requested_by);

        if (trim($alasan) === '') {
            throw new RefundException('Alasan penolakan refund wajib diisi.');
        }

        return DB::transaction(function () use ($aktor, $lembagaId, $refund, $alasan) {
            $terkunci = $this->kunciRefund($lembagaId, $refund);

            if ($terkunci->status !== RefundRequest::STATUS_REQUESTED) {
                throw new RefundException(sprintf(
                    'Refund tidak dalam status "%s" (saat ini: "%s").',
                    RefundRequest::STATUS_REQUESTED,
                    (string) $terkunci->status,
                ));
            }

            $terkunci->update([
                'status' => RefundRequest::STATUS_REJECTED,
                // Kolom `approved_by` dipakai sebagai "pemberi keputusan" —
                // penolakan juga butuh jejak siapa yang memutuskan.
                'approved_by' => $aktor->id,
                'tanggal_approved' => now(),
                'catatan_approval' => $alasan,
            ]);

            $this->audit->log('refund.rejected', 'refund_request', (string) $terkunci->id, [
                'alasan' => $alasan,
                'status' => RefundRequest::STATUS_REJECTED,
                'lembaga_id' => $lembagaId,
            ], $lembagaId);

            return $terkunci->fresh();
        });
    }

    // ═══════════════════════════════════════════════════════════════════
    // Eksekusi
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Eksekusi refund yang sudah disetujui.
     *
     * Jejak percobaan dispatch ditulis di **transaksi sendiri** yang sudah
     * ter-commit, sebelum penyedia dipanggil. Jejak inilah yang bertahan
     * ketika proses mati di tengah jalan — sehingga percobaan berikutnya
     * tahu bahwa uang mungkin sudah keluar dan menahannya sampai
     * direkonsiliasi.
     *
     * Setelah itu baris refund dikunci di dalam transaksi dan gateway
     * dipanggil. Dua proses paralel tidak bisa sama-sama memanggil
     * gateway: yang kedua tertahan di klaim percobaan, lalu melihat
     * status `executed` dan berhenti.
     *
     * @throws RefundAuthorizationException
     * @throws RefundException
     */
    public function execute(AkunPengguna $aktor, RefundRequest $refund): RefundRequest
    {
        $lembagaId = $this->lembagaDariRefund($refund);

        $this->assertIzin($aktor, self::AKSI_EKSEKUSI);
        $this->assertAnggotaLembaga($aktor, $lembagaId);
        $this->assertBukanPemohon($aktor, (string) $refund->requested_by);

        $invoice = Invoice::withoutGlobalScope('lembaga')->find($refund->invoice_id);

        if (! $invoice) {
            throw new RefundException('Invoice untuk refund ini tidak ditemukan.');
        }

        $percobaan = $this->klaimPercobaanDispatch($aktor, $lembagaId, $refund);

        $this->statusPenyediaTerakhir = '';
        $this->dispatchDimasuki = false;

        try {
            return DB::transaction(function () use ($aktor, $lembagaId, $refund, $invoice, $percobaan) {
                $terkunci = $this->kunciRefund($lembagaId, $refund);

                if ($terkunci->status !== RefundRequest::STATUS_APPROVED) {
                    throw new RefundException(sprintf(
                        'Refund tidak dalam status "%s" (saat ini: "%s").',
                        RefundRequest::STATUS_APPROVED,
                        (string) $terkunci->status,
                    ));
                }

                // Periode tertutup ditolak **sebelum** uang dikirim: kalau
                // uang sudah keluar tapi jurnal tidak bisa dibuat, kas keluar
                // tidak punya jejak di buku besar.
                $cekJurnal = $this->jurnalRefund()->cekSiapDibukukan($invoice, (string) $terkunci->nominal);

                if ($cekJurnal['kode_alasan'] === RefundInvoiceJournalService::ALASAN_PERIODE_TUTUP) {
                    throw new RefundException(sprintf(
                        'Pengembalian tidak dapat dieksekusi: %s Dana tidak dikirim ke penyedia.',
                        (string) $cekJurnal['alasan'],
                    ));
                }

                $hasil = $this->kirimKePenyedia($invoice, (string) $terkunci->nominal);

                $statusGateway = strtolower((string) ($hasil['status'] ?? ''));

                $ledgerEntry = LedgerEntry::create([
                    'siklus_id' => $invoice->siklus_id,
                    'invoice_id' => $invoice->id,
                    'tipe' => LedgerEntry::TIPE_REFUND,
                    'nominal_bruto' => (float) $terkunci->nominal,
                    'potongan_ppn' => 0,
                    'potongan_pph' => 0,
                    'nominal_neto' => -(float) $terkunci->nominal,
                    'created_at' => now(),
                ]);

                $terkunci->update([
                    'status' => RefundRequest::STATUS_EXECUTED,
                    'ledger_entry_id' => $ledgerEntry->id,
                ]);

                // Jurnal pengembalian — Dr Piutang Usaha / Cr Kas-Bank, dengan
                // akun yang diambil dari jurnal invoice itu sendiri. Kalau
                // buktinya belum cukup, jurnal tidak dibuat dan alasannya
                // dicatat; jurnal yang dibuat tanpa bukti akan memalsukan
                // posisi piutang.
                $jurnalRefund = $this->jurnalRefund()->catat(
                    $invoice,
                    $terkunci,
                    (string) $terkunci->nominal,
                    $lembagaId,
                    $aktor->id,
                );

                if ($jurnalRefund) {
                    // Uang yang kembali berarti piutang itu bisa ditagih
                    // lagi: status invoice dihitung ulang dari penerimaan
                    // kas yang tersisa.
                    $this->paidCalculator()->recalculate($invoice);
                }

                $this->audit->log('refund.executed', 'refund_request', (string) $terkunci->id, [
                    'refund_id' => $hasil['refund_id'] ?? null,
                    'gateway_status' => $statusGateway,
                    'nominal' => (string) $terkunci->nominal,
                    'ledger_entry_id' => (string) $ledgerEntry->id,
                    'jurnal_id' => $jurnalRefund?->id,
                    'status' => RefundRequest::STATUS_EXECUTED,
                    'lembaga_id' => $lembagaId,
                ], $lembagaId);

                // Bukti dispatch yang berhasil ikut ter-commit bersama entri
                // ledger dan perubahan status refund.
                $this->ledger->catatHasil(
                    $lembagaId,
                    $aktor->id,
                    RefundOperationLedger::AKSI_TERKONFIRMASI,
                    'refund_request',
                    (string) $terkunci->id,
                    $percobaan,
                    [
                        'nominal' => (string) $terkunci->nominal,
                        'refund_id' => $hasil['refund_id'] ?? null,
                        'status_penyedia' => $statusGateway,
                    ],
                );

                Log::info('refund.executed', [
                    'refund_id' => (string) $terkunci->id,
                    'invoice_id' => (string) $invoice->id,
                    'amount' => (string) $terkunci->nominal,
                ]);

                return $terkunci->fresh();
            }, 3);
        } catch (\Throwable $e) {
            $this->catatKegagalanDispatch($aktor, $lembagaId, $refund, $percobaan, $e);

            throw $e;
        }
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Klaim percobaan dispatch — ditulis di transaksi sendiri yang sudah
     * ter-commit.
     *
     * Baris refund dikunci selama klaim, jadi dua eksekusi paralel tidak
     * bisa sama-sama mengklaim percobaan lalu memanggil penyedia dua kali.
     *
     * Percobaan yang sudah ada dengan hasil **tidak diketahui** menahan
     * percobaan baru: uang mungkin sudah keluar, dan mengulangi panggilan
     * berarti dana keluar dua kali. Hanya penolakan **pasti** dari
     * penyedia yang melepas kunci — saat itu uang dipastikan belum keluar.
     *
     * @throws RefundException
     */
    private function klaimPercobaanDispatch(
        AkunPengguna $aktor,
        string $lembagaId,
        RefundRequest $refund,
    ): int {
        return DB::transaction(function () use ($aktor, $lembagaId, $refund) {
            $terkunci = $this->kunciRefund($lembagaId, $refund);

            // Status diperiksa **sebelum** jejak percobaan ditulis. Permintaan
            // yang belum layak dieksekusi tidak boleh meninggalkan jejak
            // dispatch di ledger.
            if ($terkunci->status !== RefundRequest::STATUS_APPROVED) {
                throw new RefundException(sprintf(
                    'Refund tidak dalam status "%s" (saat ini: "%s").',
                    RefundRequest::STATUS_APPROVED,
                    (string) $terkunci->status,
                ));
            }

            $terakhir = $this->ledger->statusTerakhir(
                $lembagaId,
                'refund_request',
                (string) $terkunci->id,
            );
            if ($terakhir && $terakhir['status'] !== RefundOperationLedger::STATUS_GAGAL) {
                throw new RefundException(sprintf(
                    'Percobaan pengembalian sebelumnya (percobaan %d) belum menghasilkan kepastian. '
                    .'Dana mungkin sudah keluar; pengembalian tidak boleh dicoba lagi sebelum '
                    .'hasilnya direkonsiliasi dengan penyedia pembayaran.',
                    $terakhir['percobaan'],
                ));
            }

            $percobaan = ($terakhir['percobaan'] ?? 0) + 1;

            $this->ledger->catatMulai(
                $lembagaId,
                $aktor->id,
                'refund_request',
                (string) $terkunci->id,
                $percobaan,
                [
                    'nominal' => (string) $terkunci->nominal,
                    'invoice_id' => (string) $terkunci->invoice_id,
                ],
            );

            return $percobaan;
        });
    }

    /**
     * Catat hasil percobaan dispatch yang gagal.
     *
     * Kegagalan **sebelum** panggilan ke penyedia berarti uang pasti belum
     * keluar — percobaan ulang aman. Kegagalan **setelah** panggilan masuk
     * berarti hasilnya tidak diketahui, sehingga percobaan berikutnya
     * ditahan sampai direkonsiliasi.
     */
    private function catatKegagalanDispatch(
        AkunPengguna $aktor,
        string $lembagaId,
        RefundRequest $refund,
        int $percobaan,
        \Throwable $e,
    ): void {
        $gagalPasti = ! $this->dispatchDimasuki
            || in_array(
                $this->statusPenyediaTerakhir,
                RefundOperationLedger::STATUS_GATEWAY_GAGAL_PASTI,
                true,
            );

        $aksi = $gagalPasti
            ? RefundOperationLedger::AKSI_GAGAL
            : RefundOperationLedger::AKSI_TIDAK_PASTI;

        try {
            $this->ledger->catatHasil(
                $lembagaId,
                $aktor->id,
                $aksi,
                'refund_request',
                (string) $refund->id,
                $percobaan,
                [
                    'status_penyedia' => $this->statusPenyediaTerakhir,
                    'pesan' => $e->getMessage(),
                ],
            );
        } catch (\Throwable $eCatat) {
            // Jejak kegagalan gagal ditulis — jangan menimpa masalah
            // aslinya. Tanpa jejak, percobaan berikutnya tetap tertahan
            // karena klaim "dimulai" masih ada.
            Log::error('refund.dispatch_gagal_catat', [
                'refund_id' => (string) $refund->id,
                'percobaan' => $percobaan,
                'pesan' => $eCatat->getMessage(),
            ]);
        }
    }

    /**
     * Kirim permintaan pengembalian ke penyedia pembayaran.
     *
     * Hanya status yang benar-benar mengonfirmasi bahwa uang keluar yang
     * boleh diterima. Selain itu, transaksi dibatalkan: tidak ada entri
     * ledger, tidak ada perubahan status.
     *
     * @return array<string, mixed>
     *
     * @throws RefundException
     */
    private function kirimKePenyedia(Invoice $invoice, string $nominal): array
    {
        $penyedia = $this->gateways->driver();

        $this->dispatchDimasuki = true;

        try {
            $hasil = $penyedia->refund($invoice, (float) $nominal);
        } catch (\Throwable $e) {
            // Panggilan keluar tapi hasilnya tidak diketahui.
            $this->statusPenyediaTerakhir = '';

            throw new RefundException(sprintf(
                'Penyedia pembayaran tidak memberikan jawaban saat pengembalian diproses. '
                .'Pengembalian tidak dicatat sebagai kas keluar dan harus direkonsiliasi '
                .'sebelum dicoba lagi. Detail: %s',
                $e->getMessage(),
            ));
        }

        $status = strtolower((string) ($hasil['status'] ?? ''));
        $this->statusPenyediaTerakhir = $status;

        if (! in_array($status, self::STATUS_GATEWAY_TERKONFIRMASI, true)) {
            // Timeout, penolakan, atau status yang belum terverifikasi
            // **bukan** arus kas keluar. Tidak ada entri ledger, tidak ada
            // perubahan status — transaksi dibatalkan.
            throw new RefundException(sprintf(
                'Penyedia pembayaran belum mengonfirmasi refund (status: "%s"). '
                .'Refund tidak dicatat sebagai kas keluar; dana tetap terkunci sampai '
                .'hasilnya diketahui.',
                $status === '' ? 'tidak diketahui' : $status,
            ));
        }

        return $hasil;
    }

    /**
     * Sisa tagihan yang belum dibayar, dihitung **tepat** (bukan lewat
     * `float`).
     *
     * `Invoice::totalDiterima()` menjumlah lewat `float`, yang bisa kehilangan
     * presisi sen. Batas refund dihitung dari penjumlahan desimal di
     * database supaya batasnya sama persis dengan uang yang tercatat.
     */
    private function sisaTagihanTepat(Invoice $invoice): string
    {
        $totalDiterima = DB::table('bukti_pembayaran')
            ->where('invoice_id', $invoice->id)
            ->where('status_verifikasi', BuktiPembayaran::STATUS_DITERIMA)
            ->selectRaw('COALESCE(SUM(nominal), 0) AS total')
            ->first();

        return Desimal::kurang(
            Desimal::dari((string) $invoice->total_tagihan, 'total tagihan'),
            Desimal::dari((string) ($totalDiterima->total ?? '0'), 'total diterima'),
        );
    }

    /**
     * Kunci baris refund pada tenant yang diminta.
     */
    private function kunciRefund(string $lembagaId, RefundRequest $refund): RefundRequest
    {
        $terkunci = RefundRequest::withoutGlobalScope('lembaga')
            ->where('invoice_id', $refund->invoice_id)
            ->whereKey($refund->getKey())
            ->lockForUpdate()
            ->first();

        if (! $terkunci) {
            throw new RefundException('Refund tidak ditemukan pada tenant yang diminta.');
        }

        if ($this->lembagaDariRefund($terkunci) !== $lembagaId) {
            throw new RefundException('Refund tidak ditemukan pada tenant yang diminta.');
        }

        return $terkunci;
    }

    /**
     * Tenant dari invoice — sumber daya, bukan dari kiriman klien.
     *
     * Relasi `siklus` **tidak** dipakai untuk membaca tenant: `SiklusAkreditasi`
     * punya global scope per session, sehingga hasilnya bisa ikut berubah
     * menurut session — dan session bisa saja belum selaras dengan tenant
     * sumber daya saat route masih dalam tahap binding. Tenant di sini
     * dibaca tanpa scope, dari baris siklus itu sendiri.
     */
    private function lembagaDariInvoice(Invoice $invoice): string
    {
        $siklus = SiklusAkreditasi::withoutGlobalScope('lembaga')
            ->find($invoice->siklus_id);

        $lembagaId = $siklus?->lembaga_id;

        if (! is_string($lembagaId) || trim($lembagaId) === '') {
            throw new RefundException('Tenant tidak dapat ditentukan dari invoice.');
        }

        return $lembagaId;
    }

    /**
     * Tenant dari refund.
     */
    private function lembagaDariRefund(RefundRequest $refund): string
    {
        $invoice = Invoice::withoutGlobalScope('lembaga')
            ->find($refund->invoice_id);

        if (! $invoice) {
            throw new RefundException('Refund tidak ditemukan pada tenant yang diminta.');
        }

        return $this->lembagaDariInvoice($invoice);
    }

    /**
     * Aktor harus memegang izin yang diminta.
     *
     * @throws RefundAuthorizationException
     */
    private function assertIzin(AkunPengguna $aktor, string $aksi): void
    {
        if (! $aktor->hasPrivilege(self::MODUL, $aksi)) {
            throw new RefundAuthorizationException(sprintf(
                'Akun tidak memiliki izin "%s" pada modul "%s".',
                $aksi,
                self::MODUL,
            ));
        }
    }

    /**
     * Aktor harus anggota tenant yang diminta.
     *
     * @throws RefundAuthorizationException
     */
    private function assertAnggotaLembaga(AkunPengguna $aktor, string $lembagaId): void
    {
        if (! $aktor->belongsToLembaga($lembagaId)) {
            throw new RefundAuthorizationException(
                'Akun bukan anggota tenant yang diminta, operasi refund ditolak.'
            );
        }
    }

    /**
     * Pemohon tidak boleh memeriksa permintaannya sendiri.
     *
     * Berlaku untuk persetujuan **dan** penolakan, dan untuk eksekusi.
     *
     * @throws RefundAuthorizationException
     */
    private function assertBukanPemohon(AkunPengguna $aktor, string $requestedBy): void
    {
        if ((string) $requestedBy === (string) $aktor->id) {
            throw new RefundAuthorizationException(
                'Permintaan tidak boleh diputuskan atau dieksekusi oleh pemohonnya sendiri. '
                .'Pemisahan tugas menuntut pihak yang berbeda dari pemohon.'
            );
        }
    }
}
