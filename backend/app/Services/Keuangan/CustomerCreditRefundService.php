<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditAuthorizationException;
use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditException;
use App\Models\AkunPengguna;
use App\Models\AuditTrail;
use App\Models\BuktiPembayaran;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Refund\RefundApprovalService;
use App\Services\Refund\RefundOperationLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pengembalian dana atas **kewajiban kredit pelanggan** (ACC-05).
 *
 * Jalur ini berbeda dari refund invoice (`RefundApprovalService`).
 * Refund invoice membatalkan penerimaan kas pada sebuah invoice; yang di
 * sini mengembalikan **kelebihan bayar** yang sejak awal dicatat sebagai
 * kewajiban di akun kendali pelanggan.
 *
 * ```
 *   Dr Kewajiban Kredit Pelanggan   X
 *      Cr Kas/Bank                   X
 * ```
 *
 * Kewajiban turun dan kas keluar. Pendapatan **tidak** tersentuh —
 * kelebihan bayar memang tidak pernah diakui sebagai pendapatan.
 *
 * ## Batas yang tidak bisa dinegosiasi
 *
 *   - **Tanpa konfirmasi penyedia, tidak ada arus kas keluar.** Permintaan,
 *     persetujuan, timeout, atau respons yang belum terverifikasi bukan
 *     kas keluar. Kalau penyedia tidak mengonfirmasi, transaksi dibatalkan:
 *     tidak ada jurnal, tidak ada mutasi, saldo tidak berubah, dan dana
 *     tetap terkunci di reservasi.
 *   - **Pemisahan tugas.** Pemohon tidak boleh mengeksekusi pengembalian
 *     yang ia ajukan sendiri.
 *   - **Fail-closed.** Tanpa pemetaan akun kewajiban, tanpa akun
 *     kas/bank, tanpa sumber dana yang jelas, atau tanpa bukti bahwa uangnya
 *     benar-benar masuk — pengembalian diblokir, bukan dicatat dengan
 *     tebakan.
 *   - **Uang yang dikembalikan harus uang yang diterima.** Nominal refund
 *     tidak boleh melebihi pembayaran yang sudah diterima pada invoice
 *     sumber dananya.
 *
 * ## Urutan kunci
 *
 * `customer_credit` → `invoice` → `customer_credit_reservation` → periode →
 * nomor jurnal. Urutannya sama dengan jalur alokasi supaya kedua jalur
 * tidak saling menunggu kunci.
 */
class CustomerCreditRefundService
{
    /** Prefix kunci idempotensi refund kredit pelanggan. */
    public const PREFIX_KUNCI = 'cc:refund:';

    public function __construct(
        private CustomerCreditOtorisasi $otorisasi,
        private CustomerCreditPostingService $posting,
        private CustomerCreditCoaResolver $coaResolver,
        private CustomerCreditSaldoService $saldo,
        private InvoiceArService $invoiceAr,
        private SettlementJournalService $journals,
        private PaymentGatewayManager $gateways,
        private RefundOperationLedger $ledger,
        private CustomerCreditLockService $lock,
    ) {}

    /**
     * Status terakhir dari penyedia pada percobaan yang sedang berjalan.
     *
     * Dipakai untuk membedakan "uang pasti tidak keluar" dari "hasilnya
     * tidak diketahui" ketika percobaan gagal.
     */
    private string $statusPenyediaTerakhir = '';

    /**
     * Apakah panggilan ke penyedia sudah dimasuki pada percobaan ini.
     *
     * Kegagalan **sebelum** panggilan keluar berarti uang pasti belum
     * keluar — percobaan ulang aman. Kegagalan **setelah** panggilan
     * masuk berarti hasilnya tidak diketahui.
     */
    private bool $dispatchDimasuki = false;

    /**
     * Eksekusi reservasi refund yang sudah disetujui.
     *
     * @return array{mutasi: CustomerCreditMutation, jurnal: mixed, reservasi: CustomerCreditReservation}
     *
     * @throws CustomerCreditAuthorizationException
     * @throws CustomerCreditBlockedException
     * @throws CustomerCreditException
     */
    public function eksekusiRefund(
        AkunPengguna $aktor,
        string $lembagaId,
        CustomerCreditReservation $reservasi,
    ): array {
        $this->otorisasi->assertIzin($aktor, CustomerCreditHakAkses::AKSI_EKSEKUSI, $lembagaId);
        $this->otorisasi->assertBukanPemohon($aktor, (string) $reservasi->requested_by, $lembagaId);

        // Reservasi dibaca **di luar** transaksi. Alasannya sama dengan
        // jalur alokasi: pada MySQL (REPEATABLE READ) baca pertama di
        // dalam transaksi membentuk read view, sehingga snapshot saldo
        // bisa formed sebelum kunci header diambil.
        $terkunci = CustomerCreditReservation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereKey($reservasi->id)
            ->first();

        if (! $terkunci) {
            throw new CustomerCreditException(
                'Reservasi tidak ditemukan pada tenant yang diminta.'
            );
        }

        if ($terkunci->tipe !== CustomerCreditReservation::TIPE_REFUND) {
            throw new CustomerCreditException(
                'Reservasi ini bukan tipe refund, layanan pengembalian dana tidak dapat memprosesnya.'
            );
        }

        // Pelanggan pemilik header dibaca **di luar** transaksi: nilainya
        // dipakai untuk mengunci header lewat index unik (lembaga_id,
        // faskes_id) — jalur kunci yang sama dengan `CustomerCreditPostingService`.
        // Kalau header dikunci lewat primary key di satu jalur dan lewat
        // index unik di jalur lain, InnoDB mengunci dua catatan berbeda
        // untuk baris yang sama dan dua transaksi bisa saling menunggu
        // kunci (deadlock).
        $faskesHeader = $this->lock->faskesId($lembagaId, (string) $terkunci->customer_credit_id);

        // Klaim percobaan dispatch dicatat **di transaksi sendiri** yang
        // sudah ter-commit, sebelum penyedia dipanggil. Jejak inilah yang
        // bertahan kalau proses mati di tengah jalan — sehingga percobaan
        // berikutnya tahu bahwa uang mungkin sudah keluar.
        $percobaan = $this->klaimPercobaanDispatch($aktor, $lembagaId, $terkunci);

        $this->statusPenyediaTerakhir = '';
        $this->dispatchDimasuki = false;

        try {
            return DB::transaction(function () use ($aktor, $lembagaId, $terkunci, $percobaan, $faskesHeader) {
                // Urutan kunci: header → invoice → reservasi.
                $header = $this->lock->kunci(
                    $lembagaId,
                    (string) $terkunci->customer_credit_id,
                    $faskesHeader,
                );

                if (empty($header->faskes_id)) {
                    throw new CustomerCreditBlockedException(
                        'Dana belum teridentifikasi belum boleh dikembalikan ke pelanggan. Pelanggan atas '
                        .'dana ini belum ditentukan, sehingga pengembalian diblokir.'
                    );
                }

                // Invoice sumber dana: tempat uang yang dikembalikan diterima.
                if (empty($terkunci->invoice_id)) {
                    throw new CustomerCreditBlockedException(
                        'Reservasi refund wajib menunjuk invoice sumber dana. Tanpa invoice sumber, '
                        .'tidak ada pembayaran yang bisa ditunjukkan sebagai asal uang yang dikembalikan, '
                        .'sehingga pengembalian diblokir.'
                    );
                }

                $invoice = $this->invoiceAr->ambilInvoiceTenant($lembagaId, (string) $terkunci->invoice_id);

                Invoice::withoutGlobalScope('lembaga')
                    ->whereKey($invoice->id)
                    ->lockForUpdate()
                    ->first();

                $reservasiTerkunci = CustomerCreditReservation::withoutGlobalScope('lembaga')
                    ->where('lembaga_id', $lembagaId)
                    ->whereKey($terkunci->id)
                    ->lockForUpdate()
                    ->first();

                if (! $reservasiTerkunci || $reservasiTerkunci->status !== CustomerCreditReservation::STATUS_DISETUJUI) {
                    throw new CustomerCreditException(sprintf(
                        'Reservasi tidak dalam status "%s" (saat ini: "%s").',
                        CustomerCreditReservation::STATUS_DISETUJUI,
                        (string) ($reservasiTerkunci?->status ?? 'tidak ditemukan'),
                    ));
                }

                $nominal = Desimal::dari((string) $reservasiTerkunci->nominal, 'nominal pengembalian dana');

                $this->assertSaldoCukup($lembagaId, (string) $header->id, $nominal);
                $this->assertPelangganSama($header, $invoice);
                $this->assertDanaSudahMasuk($invoice, $nominal);

                $coaKewajiban = $this->coaResolver->resolve($lembagaId);
                $bankCoa = $this->journals->resolveBankCoa($lembagaId, null);

                if (! $bankCoa) {
                    throw new CustomerCreditBlockedException(
                        'Akun kas/bank belum tersedia pada tenant ini, pengembalian dana diblokir. '
                        .'Tanpa akun kas yang jelas, arus kas keluar tidak boleh dicatat.'
                    );
                }

                // Penyedia dipanggil **di dalam** transaksi, setelah baris
                // reservasi dikunci. Dua eksekusi paralel tidak bisa
                // sama-sama memanggil penyedia: yang kedua menunggu kunci,
                // lalu melihat status `dieksekusi` dan berhenti.
                $hasilPenyedia = $this->kirimKePenyedia($invoice, $nominal);

                // Tanggal akuntansi pengembalian = saat penyedia mengonfirmasi
                // kas keluar. Tanggal ini bukan "hari ini" yang dipakai diam-diam:
                // yang dipakai adalah waktu konfirmasi penyedia, yang dicatat
                // bersama jejaknya.
                $tanggalKonfirmasi = now();

                $hasil = $this->posting->posting(
                    lembagaId: $lembagaId,
                    tipe: CustomerCreditMutation::TIPE_REFUND,
                    arah: CustomerCreditMutation::ARAH_KURANG,
                    nominal: $nominal,
                    idempotencyKey: self::PREFIX_KUNCI.$reservasiTerkunci->id,
                    sourceType: CustomerCreditMutation::SOURCE_RESERVASI_REFUND,
                    sourceId: (string) $reservasiTerkunci->id,
                    barisJurnal: [
                        [
                            'coa_id' => $coaKewajiban->id,
                            'debit' => $nominal,
                            'kredit' => Desimal::nol(),
                            'keterangan' => 'Pengembalian dana — kewajiban kredit pelanggan',
                        ],
                        [
                            'coa_id' => $bankCoa->id,
                            'debit' => Desimal::nol(),
                            'kredit' => $nominal,
                            'keterangan' => 'Kas/Bank — pengembalian dana pelanggan',
                        ],
                    ],
                    faskesId: (string) $header->faskes_id,
                    invoiceId: (string) $invoice->id,
                    userId: $aktor->id,
                    catatan: sprintf(
                        'Pengembalian dana atas kewajiban kredit pelanggan ke invoice %s',
                        (string) ($invoice->nomor_invoice ?? $invoice->id),
                    ),
                    tanggal: $tanggalKonfirmasi,
                );

                $this->catatSubledger($invoice, $nominal, (string) $hasil['mutasi']->id);

                $reservasiTerkunci->forceFill([
                    'status' => CustomerCreditReservation::STATUS_DIEXECUTE,
                ])->save();

                $this->audit(
                    $aktor, $lembagaId, 'customer_credit.refund_dieksekusi',
                    $reservasiTerkunci->id, ['status' => CustomerCreditReservation::STATUS_DISETUJUI], [
                        'status' => CustomerCreditReservation::STATUS_DIEXECUTE,
                        'nominal' => $nominal,
                        'mutasi_id' => (string) $hasil['mutasi']->id,
                        'jurnal_id' => (string) $hasil['jurnal']->id,
                        'refund_id' => $hasilPenyedia['refund_id'] ?? null,
                        'status_penyedia' => (string) ($hasilPenyedia['status'] ?? ''),
                        'tanggal_transaksi' => $tanggalKonfirmasi->toDateString(),
                        'sumber_tanggal' => TanggalTransaksiBankService::SUMBER_KONFIRMASI_PENYEDIA,
                    ],
                );

                Log::info('customer_credit.refund_dieksekusi', [
                    'reservasi_id' => (string) $reservasiTerkunci->id,
                    'invoice_id' => (string) $invoice->id,
                    'nominal' => $nominal,
                    'refund_id' => $hasilPenyedia['refund_id'] ?? null,
                ]);

                // Bukti dispatch yang berhasil ikut ter-commit bersama
                // jurnal dan mutasinya.
                $this->ledger->catatHasil(
                    $lembagaId,
                    $aktor->id,
                    RefundOperationLedger::AKSI_TERKONFIRMASI,
                    'CustomerCreditReservation',
                    (string) $reservasiTerkunci->id,
                    $percobaan,
                    [
                        'nominal' => $nominal,
                        'refund_id' => $hasilPenyedia['refund_id'] ?? null,
                        'status_penyedia' => (string) ($hasilPenyedia['status'] ?? ''),
                    ],
                );

                return [
                    'mutasi' => $hasil['mutasi'],
                    'jurnal' => $hasil['jurnal'],
                    'reservasi' => $reservasiTerkunci,
                ];
            }, 3);
        } catch (\Throwable $e) {
            $this->catatKegagalanDispatch($aktor, $lembagaId, $terkunci, $percobaan, $e);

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
     * Baris reservasi dikunci selama klaim, jadi dua eksekusi paralel tidak
     * bisa sama-sama mengklaim percobaan. Percobaan yang sudah ada dengan
     * hasil **tidak diketahui** menahan percobaan baru: uang mungkin sudah
     * keluar, dan mengulangi panggilan berarti dana keluar dua kali.
     *
     * @throws CustomerCreditBlockedException
     */
    private function klaimPercobaanDispatch(
        AkunPengguna $aktor,
        string $lembagaId,
        CustomerCreditReservation $reservasi,
    ): int {
        return DB::transaction(function () use ($aktor, $lembagaId, $reservasi) {
            $terkunci = CustomerCreditReservation::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->whereKey($reservasi->id)
                ->lockForUpdate()
                ->first();

            if (! $terkunci) {
                throw new CustomerCreditException(
                    'Reservasi tidak ditemukan pada tenant yang diminta.'
                );
            }

            // Status diperiksa **sebelum** jejak percobaan ditulis. Reservasi
            // yang belum layak dieksekusi tidak boleh meninggalkan jejak
            // dispatch di ledger.
            if ($terkunci->status !== CustomerCreditReservation::STATUS_DISETUJUI) {
                throw new CustomerCreditException(sprintf(
                    'Reservasi tidak dalam status "%s" (saat ini: "%s").',
                    CustomerCreditReservation::STATUS_DISETUJUI,
                    (string) $terkunci->status,
                ));
            }

            $terakhir = $this->ledger->statusTerakhir(
                $lembagaId,
                'CustomerCreditReservation',
                (string) $reservasi->id,
            );

            if ($terakhir && $terakhir['status'] !== RefundOperationLedger::STATUS_GAGAL) {
                throw new CustomerCreditBlockedException(sprintf(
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
                'CustomerCreditReservation',
                (string) $reservasi->id,
                $percobaan,
                ['nominal' => (string) $reservasi->nominal],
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
        CustomerCreditReservation $reservasi,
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
                'CustomerCreditReservation',
                (string) $reservasi->id,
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
            Log::error('customer_credit.refund_gagal_catat', [
                'reservasi_id' => (string) $reservasi->id,
                'percobaan' => $percobaan,
                'pesan' => $eCatat->getMessage(),
            ]);
        }
    }

    /**
     * Saldo yang tersedia harus menutup nominal.
     *
     * `available` = posted − reserved, dan reservasi yang sedang
     * dieksekusi ikut dihitung sebagai penahan. Karena itu pembandingnya
     * adalah nilai `posted` — dana yang benar-benar ada — bukan `available`
     * yang sudah dipotong oleh reservasi ini sendiri.
     */
    private function assertSaldoCukup(string $lembagaId, string $customerCreditId, string $nominal): void
    {
        $saldo = $this->saldo->saldo($lembagaId, $customerCreditId);

        if (! Desimal::lebihBesar($saldo['posted'], Desimal::nol())) {
            throw new CustomerCreditException(
                'Saldo kewajiban kredit pelanggan kosong, tidak ada dana yang bisa dikembalikan.'
            );
        }

        if (Desimal::lebihBesar($nominal, $saldo['posted'])) {
            throw new CustomerCreditException(sprintf(
                'Nominal pengembalian %s melebihi saldo kewajiban kredit pelanggan (%s).',
                $nominal,
                $saldo['posted'],
            ));
        }
    }

    /**
     * Dana pelanggan A tidak boleh dikembalikan atas invoice pelanggan B.
     */
    private function assertPelangganSama(CustomerCredit $header, Invoice $invoice): void
    {
        $faskesIdInvoice = $invoice->siklus?->faskes_id;

        if (empty($faskesIdInvoice)) {
            throw new CustomerCreditBlockedException(
                'Pelanggan invoice sumber dana tidak dapat ditentukan. Pengembalian diblokir sampai '
                .'pelanggan invoice bisa dipastikan.'
            );
        }

        if ((string) $faskesIdInvoice !== (string) $header->faskes_id) {
            throw new CustomerCreditException(
                'Dana pelanggan ini tidak boleh dikembalikan atas invoice pelanggan lain.'
            );
        }
    }

    /**
     * Uang yang dikembalikan harus uang yang benar-benar diterima.
     *
     * Nominal refund tidak boleh melebihi total pembayaran yang sudah
     * diverifikasi pada invoice sumber dananya — kalau tidak, pengembalian
     * bisa melebihi uang yang benar-benar masuk.
     */
    private function assertDanaSudahMasuk(Invoice $invoice, string $nominal): void
    {
        $total = DB::table('bukti_pembayaran')
            ->where('invoice_id', $invoice->id)
            ->where('status_verifikasi', BuktiPembayaran::STATUS_DITERIMA)
            ->selectRaw('COALESCE(SUM(nominal), 0) AS total')
            ->first();

        $diterima = Desimal::dari((string) ($total->total ?? '0'), 'total pembayaran diterima');

        if (! Desimal::lebihBesar($diterima, Desimal::nol())) {
            throw new CustomerCreditBlockedException(
                'Invoice sumber dana belum punya pembayaran yang diterima. Tidak ada uang masuk yang '
                .'bisa dikembalikan, pengembalian diblokir.'
            );
        }

        if (Desimal::lebihBesar($nominal, $diterima)) {
            throw new CustomerCreditException(sprintf(
                'Nominal pengembalian %s melebihi pembayaran yang diterima pada invoice sumber (%s).',
                $nominal,
                $diterima,
            ));
        }
    }

    /**
     * Kirim permintaan pengembalian ke penyedia pembayaran.
     *
     * Hanya status yang benar-benar mengonfirmasi bahwa uang keluar yang
     * boleh diterima. Selain itu, transaksi dibatalkan: tidak ada jurnal,
     * tidak ada mutasi, saldo tidak berubah.
     *
     * @return array<string, mixed>
     *
     * @throws CustomerCreditException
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

            throw new CustomerCreditException(sprintf(
                'Penyedia pembayaran tidak memberikan jawaban saat pengembalian diproses. '
                .'Pengembalian tidak dicatat sebagai kas keluar dan harus direkonsiliasi '
                .'sebelum dicoba lagi. Detail: %s',
                $e->getMessage(),
            ));
        }

        $status = strtolower((string) ($hasil['status'] ?? ''));
        $this->statusPenyediaTerakhir = $status;

        if (! in_array($status, RefundApprovalService::STATUS_GATEWAY_TERKONFIRMASI, true)) {
            Log::warning('customer_credit.refund_tidak_terkonfirmasi', [
                'invoice_id' => (string) $invoice->id,
                'nominal' => $nominal,
                'status' => $status === '' ? 'tidak diketahui' : $status,
            ]);

            throw new CustomerCreditException(sprintf(
                'Penyedia pembayaran belum mengonfirmasi pengembalian (status: "%s"). '
                .'Pengembalian tidak dicatat sebagai kas keluar; dana tetap terkunci sampai '
                .'hasilnya diketahui.',
                $status === '' ? 'tidak diketahui' : $status,
            ));
        }

        return $hasil;
    }

    /**
     * Entri subledger untuk pengembalian dana kredit pelanggan.
     *
     * `nominal_neto` negatif menandai pengurangan kas — konvensi yang sama
     * dipakai entri penyesuaian dan refund.
     */
    private function catatSubledger(Invoice $invoice, string $nominal, string $mutasiId): void
    {
        LedgerEntry::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $invoice->siklus_id,
            'invoice_id' => $invoice->id,
            'konfigurasi_pajak_id' => null,
            'tipe' => LedgerEntry::TIPE_REFUND_KREDIT,
            'nominal_bruto' => $nominal,
            'potongan_ppn' => 0,
            'potongan_pph' => 0,
            'nominal_neto' => Desimal::kurang(Desimal::nol(), $nominal),
            'detail' => [
                'tipe' => LedgerEntry::TIPE_REFUND_KREDIT,
                'mutasi_id' => $mutasiId,
                'keterangan' => 'Pengembalian dana kewajiban kredit pelanggan',
            ],
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $sebelum
     * @param  array<string, mixed>|null  $sesudah
     */
    private function audit(
        AkunPengguna $aktor,
        string $lembagaId,
        string $aksi,
        string $targetId,
        ?array $sebelum,
        ?array $sesudah,
    ): void {
        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $aktor->id,
            'aksi' => $aksi,
            'target_type' => 'CustomerCreditReservation',
            'target_id' => $targetId,
            'data_sebelum' => $sebelum,
            'data_sesudah' => $sesudah,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ?? 'system:CustomerCreditRefundService',
            'lembaga_id' => $lembagaId,
            'created_at' => now(),
        ]);
    }
}
