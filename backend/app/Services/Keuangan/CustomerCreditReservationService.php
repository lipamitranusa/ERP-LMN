<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditAuthorizationException;
use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditException;
use App\Models\AkunPengguna;
use App\Models\AuditTrail;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Models\Invoice;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * State machine reservasi atas kewajiban kredit pelanggan — **Opsi A**.
 *
 * ```
 *   menunggu ──setujui──▶ disetujui ──eksekusi──▶ dieksekusi
 *      │                      │
 *      ├──tolak──▶ ditolak    └──batalkan──▶ dibatalkan
 *      └──batalkan──▶ dibatalkan
 * ```
 *
 * Aturan Opsi A yang dipegang:
 *
 *   - `menunggu` **tidak** menahan dana. Dana baru terkunci saat
 *     `disetujui`.
 *   - `disetujui` menahan dana sebesar `nominal`.
 *   - `dieksekusi` sudah menjadi mutasi — bukan lagi penahan.
 *   - Status terminal (`ditolak`, `dibatalkan`, `dieksekusi`) tidak dapat
 *     dibuka kembali dan nominal/customer/target tidak dapat diubah.
 *
 * **Tidak ada jurnal dan tidak ada mutasi** pada pengajuan, persetujuan,
 * penolakan, maupun pembatalan. Jurnal lahir pada eksekusi, dalam satu
 * transaksi bersama pengurangan saldo.
 *
 * ## Saldo
 *
 *   - `posted`    = jumlah mutasi bertanda yang sudah diposting
 *   - `reserved`  = jumlah reservasi berstatus `disetujui`
 *   - `available` = posted − reserved
 *
 * `available` negatif adalah **pelanggaran invarian**, bukan angka yang
 * dijepitkan. Aplikasi menolak, bukan memaksa saldo menjadi nol.
 *
 * ## Urutan kunci
 *
 * 1. `customer_credit` — baris header saldo pelanggan
 * 2. `invoice` — invoice tujuan
 * 3. `customer_credit_reservation` — baris reservasi
 * 4. `periode_tutup` — baris periode
 * 5. `jurnal_nomor_urut` — urutan nomor jurnal
 *
 * Urutan ini sama dengan jalur `CustomerCreditPostingService`, sehingga
 * tidak ada inversi kunci antara reservasi dan posting.
 */
class CustomerCreditReservationService
{
    /** Prefix kunci idempotensi reservasi. */
    public const PREFIX_KUNCI = 'cc:reservasi:';

    public function __construct(
        private CustomerCreditOtorisasi $otorisasi,
        private CustomerCreditSaldoService $saldo,
        private InvoiceArService $invoiceAr,
        private CustomerCreditAllocationService $alokasi,
        private CustomerCreditRefundService $refund,
    ) {}

    // ═══════════════════════════════════════════════════════════════════
    // Pengajuan
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Ajukan reservasi.
     *
     * @param  string  $nominal  string desimal — bukan float
     *
     * @throws CustomerCreditAuthorizationException
     * @throws CustomerCreditException
     */
    public function ajukan(
        AkunPengguna $aktor,
        string $lembagaId,
        string $customerCreditId,
        string $tipe,
        string $nominal,
        ?string $invoiceId,
        string $idempotencyKey,
        ?string $alasan = null,
        ?string $sumberBukti = null,
    ): CustomerCreditReservation {
        $this->otorisasi->assertIzin($aktor, CustomerCreditHakAkses::AKSI_AJUKAN, $lembagaId);

        $nominal = Desimal::dari($nominal, 'nominal reservasi');

        if (! Desimal::lebihBesar($nominal, Desimal::nol())) {
            throw new CustomerCreditException('Nominal reservasi harus lebih besar dari nol.');
        }

        if (trim($idempotencyKey) === '') {
            throw new CustomerCreditException('Kunci idempotensi reservasi tidak boleh kosong.');
        }

        if (! in_array($tipe, [CustomerCreditReservation::TIPE_ALOKASI, CustomerCreditReservation::TIPE_REFUND], true)) {
            throw new CustomerCreditException(sprintf('Tipe reservasi "%s" tidak dikenal.', $tipe));
        }

        $header = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereKey($customerCreditId)
            ->first();

        if (! $header) {
            throw new CustomerCreditException(
                'Saldo kewajiban kredit pelanggan tidak ditemukan pada tenant yang diminta.'
            );
        }

        $invoice = null;

        if ($tipe === CustomerCreditReservation::TIPE_ALOKASI) {
            if (empty($invoiceId)) {
                throw new CustomerCreditException('Reservasi alokasi wajib menunjuk invoice tujuan.');
            }

            $invoice = $this->invoiceAr->ambilInvoiceTenant($lembagaId, $invoiceId);

            $this->assertInvoiceLayakJadiTujuan($header, $invoice);
        }

        if ($tipe === CustomerCreditReservation::TIPE_REFUND) {
            // Pengembalian dana harus menunjuk invoice **sumber dananya**:
            // tempat uang yang akan dikembalikan diterima. Tanpa itu tidak
            // ada pembayaran yang bisa ditunjukkan sebagai asal uang, dan
            // penyedia pembayaran tidak punya transaksi untuk direfund.
            if (empty($invoiceId)) {
                throw new CustomerCreditException(
                    'Reservasi refund wajib menunjuk invoice sumber dana.'
                );
            }

            $invoice = $this->invoiceAr->ambilInvoiceTenant($lembagaId, $invoiceId);

            $this->assertInvoiceMilikPelangganYangSama($header, $invoice);
        }

        $kunci = self::PREFIX_KUNCI.$idempotencyKey;

        try {
            return DB::transaction(function () use (
                $aktor, $lembagaId, $header, $tipe, $nominal, $invoice, $kunci,
                $alasan, $sumberBukti,
            ) {
                $reservasi = new CustomerCreditReservation;
                $reservasi->forceFill([
                    'id' => (string) Str::uuid(),
                    'lembaga_id' => $lembagaId,
                    'customer_credit_id' => $header->id,
                    'tipe' => $tipe,
                    'nominal' => $nominal,
                    'status' => CustomerCreditReservation::STATUS_MENUNGGU,
                    'idempotency_key' => $kunci,
                    'invoice_id' => $invoice?->id,
                    'requested_by' => $aktor->id,
                    'decided_by' => null,
                    'decided_at' => null,
                    'alasan' => $alasan,
                    'sumber_bukti' => $sumberBukti,
                ]);
                $reservasi->save();

                $this->audit(
                    $aktor, $lembagaId, 'customer_credit.reservasi_diajukan',
                    $reservasi->id, null, [
                        'tipe' => $tipe,
                        'nominal' => $nominal,
                        'invoice_id' => $invoice?->id,
                        'idempotency_key' => $kunci,
                    ],
                );

                return $reservasi;
            });
        } catch (QueryException $e) {
            // Balapan idempotensi: permintaan lain membuat reservasi dengan
            // kunci yang sama lebih dulu.
            $ada = CustomerCreditReservation::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->where('idempotency_key', $kunci)
                ->first();

            if ($ada) {
                $this->assertPayloadSama($ada, $header, $tipe, $nominal, $invoice?->id);

                return $ada;
            }

            throw $e;
        }
    }

    // ═══════════════════════════════════════════════════════════════════
    // Keputusan
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Setujui reservasi — dana baru terkunci pada status ini.
     *
     * @throws CustomerCreditAuthorizationException
     * @throws CustomerCreditException
     */
    public function setujui(
        AkunPengguna $aktor,
        string $lembagaId,
        CustomerCreditReservation $reservasi,
        ?string $alasan = null,
    ): CustomerCreditReservation {
        $this->otorisasi->assertIzin($aktor, CustomerCreditHakAkses::AKSI_SETUJUI, $lembagaId);
        $this->otorisasi->assertBukanPemohon($aktor, (string) $reservasi->requested_by, $lembagaId);

        return DB::transaction(function () use ($aktor, $lembagaId, $reservasi, $alasan) {
            // Urutan kunci: header pelanggan → reservasi. Urutan ini
            // **sama** dengan jalur eksekusi alokasi
            // (`CustomerCreditAllocationService`). Kunci reservasi dulu
            // lalu header akan membalik urutan itu, dan dua jalur yang
            // saling menyalip bisa saling menunggu kunci — deadlock.
            $header = $this->kunciHeader($lembagaId, (string) $reservasi->customer_credit_id);

            $terkunci = $this->kunciReservasi($lembagaId, $reservasi);

            if ($terkunci->status !== CustomerCreditReservation::STATUS_MENUNGGU) {
                throw new CustomerCreditException(sprintf(
                    'Reservasi tidak dalam status "%s" (saat ini: "%s").',
                    CustomerCreditReservation::STATUS_MENUNGGU,
                    (string) $terkunci->status,
                ));
            }

            // Header sudah terkunci, sehingga dua persetujuan bersamaan
            // tidak sama-sama melihat saldo yang sama lalu sama-sama
            // mengunci dana yang tidak cukup.
            $saldo = $this->saldo->saldo($lembagaId, (string) $header->id);

            if (Desimal::lebihKecil($saldo['available'], (string) $terkunci->nominal)) {
                throw new CustomerCreditException(sprintf(
                    'Dana tidak cukup untuk disetujui: tersedia %s, diminta %s. '
                    .'Saldo tersedia negatif adalah pelanggaran invarian dan tidak boleh dijepitkan.',
                    $saldo['available'],
                    (string) $terkunci->nominal,
                ));
            }

            $terkunci->forceFill([
                'status' => CustomerCreditReservation::STATUS_DISETUJUI,
                'decided_by' => $aktor->id,
                'decided_at' => now(),
                'alasan' => $alasan,
            ])->save();

            $this->audit(
                $aktor, $lembagaId, 'customer_credit.reservasi_disetujui',
                $terkunci->id, ['status' => CustomerCreditReservation::STATUS_MENUNGGU], [
                    'status' => CustomerCreditReservation::STATUS_DISETUJUI,
                    'nominal' => (string) $terkunci->nominal,
                    'alasan' => $alasan,
                ],
            );

            return $terkunci;
        });
    }

    /**
     * Tolak reservasi.
     *
     * @throws CustomerCreditAuthorizationException
     * @throws CustomerCreditException
     */
    public function tolak(
        AkunPengguna $aktor,
        string $lembagaId,
        CustomerCreditReservation $reservasi,
        string $alasan,
    ): CustomerCreditReservation {
        $this->otorisasi->assertIzin($aktor, CustomerCreditHakAkses::AKSI_TOLAK, $lembagaId);
        $this->otorisasi->assertBukanPemohon($aktor, (string) $reservasi->requested_by, $lembagaId);

        if (trim($alasan) === '') {
            throw new CustomerCreditException('Alasan penolakan wajib diisi.');
        }

        return DB::transaction(function () use ($aktor, $lembagaId, $reservasi, $alasan) {
            // Urutan kunci sama dengan jalur persetujuan dan eksekusi:
            // header pelanggan → reservasi.
            $this->kunciHeader($lembagaId, (string) $reservasi->customer_credit_id);

            $terkunci = $this->kunciReservasi($lembagaId, $reservasi);

            if ($terkunci->status !== CustomerCreditReservation::STATUS_MENUNGGU) {
                throw new CustomerCreditException(sprintf(
                    'Reservasi tidak dalam status "%s" (saat ini: "%s").',
                    CustomerCreditReservation::STATUS_MENUNGGU,
                    (string) $terkunci->status,
                ));
            }

            $terkunci->forceFill([
                'status' => CustomerCreditReservation::STATUS_DITOLAK,
                'decided_by' => $aktor->id,
                'decided_at' => now(),
                'alasan' => $alasan,
            ])->save();

            $this->audit(
                $aktor, $lembagaId, 'customer_credit.reservasi_ditolak',
                $terkunci->id, ['status' => CustomerCreditReservation::STATUS_MENUNGGU], [
                    'status' => CustomerCreditReservation::STATUS_DITOLAK,
                    'alasan' => $alasan,
                ],
            );

            return $terkunci;
        });
    }

    /**
     * Batalkan reservasi.
     *
     * Pembatalan `menunggu` tidak melepas apa pun — dana belum terkunci.
     * Pembatalan `disetujui` melepas penahan sebesar nominalnya. Penolakan
     * oleh pemohon sendiri tetap **ditolak**: itu keputusan, bukan
     * pembatalan.
     *
     * @throws CustomerCreditAuthorizationException
     * @throws CustomerCreditException
     */
    public function batalkan(
        AkunPengguna $aktor,
        string $lembagaId,
        CustomerCreditReservation $reservasi,
        string $alasan,
    ): CustomerCreditReservation {
        $this->otorisasi->assertIzin($aktor, CustomerCreditHakAkses::AKSI_AJUKAN, $lembagaId);

        if (trim($alasan) === '') {
            throw new CustomerCreditException('Alasan pembatalan wajib diisi.');
        }

        return DB::transaction(function () use ($aktor, $lembagaId, $reservasi, $alasan) {
            // Urutan kunci sama dengan jalur persetujuan dan eksekusi:
            // header pelanggan → reservasi.
            $this->kunciHeader($lembagaId, (string) $reservasi->customer_credit_id);

            $terkunci = $this->kunciReservasi($lembagaId, $reservasi);

            $boleh = [
                CustomerCreditReservation::STATUS_MENUNGGU,
                CustomerCreditReservation::STATUS_DISETUJUI,
            ];

            if (! in_array($terkunci->status, $boleh, true)) {
                throw new CustomerCreditException(sprintf(
                    'Reservasi berstatus "%s" tidak dapat dibatalkan.',
                    (string) $terkunci->status,
                ));
            }

            $sebelum = (string) $terkunci->status;

            $terkunci->forceFill([
                'status' => CustomerCreditReservation::STATUS_DIBATALKAN,
                'decided_by' => $aktor->id,
                'decided_at' => now(),
                'alasan' => $alasan,
            ])->save();

            $this->audit(
                $aktor, $lembagaId, 'customer_credit.reservasi_dibatalkan',
                $terkunci->id, ['status' => $sebelum], [
                    'status' => CustomerCreditReservation::STATUS_DIBATALKAN,
                    'nominal' => (string) $terkunci->nominal,
                    'alasan' => $alasan,
                ],
            );

            return $terkunci;
        });
    }

    // ═══════════════════════════════════════════════════════════════════
    // Eksekusi
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Eksekusi reservasi yang sudah disetujui.
     *
     * Jurnal dan mutasi lahir di sini, dalam satu transaksi bersama
     * perubahan status reservasi.
     *
     * @return array{mutasi: CustomerCreditMutation, jurnal: mixed, reservasi: CustomerCreditReservation}
     *
     * @throws CustomerCreditAuthorizationException
     * @throws CustomerCreditException
     * @throws CustomerCreditBlockedException
     */
    public function eksekusi(
        AkunPengguna $aktor,
        string $lembagaId,
        CustomerCreditReservation $reservasi,
    ): array {
        $this->otorisasi->assertIzin($aktor, CustomerCreditHakAkses::AKSI_EKSEKUSI, $lembagaId);

        if ($reservasi->tipe === CustomerCreditReservation::TIPE_REFUND) {
            return $this->refund->eksekusiRefund($aktor, $lembagaId, $reservasi);
        }

        return $this->alokasi->eksekusiAlokasi($aktor, $lembagaId, $reservasi);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Saldo
    // ═══════════════════════════════════════════════════════════════════

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Kunci baris reservasi.
     */
    private function kunciReservasi(string $lembagaId, CustomerCreditReservation $reservasi): CustomerCreditReservation
    {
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

        return $terkunci;
    }

    /**
     * Kunci baris header saldo pelanggan.
     */
    private function kunciHeader(string $lembagaId, string $customerCreditId): CustomerCredit
    {
        $header = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereKey($customerCreditId)
            ->lockForUpdate()
            ->first();

        if (! $header) {
            throw new CustomerCreditException(
                'Saldo kewajiban kredit pelanggan tidak ditemukan pada tenant yang diminta.'
            );
        }

        return $header;
    }

    /**
     * Invoice tujuan harus milik pelanggan yang sama, berstatus eligible,
     * dan punya sisa piutang yang tercatat di buku besar.
     */
    private function assertInvoiceLayakJadiTujuan(CustomerCredit $header, Invoice $invoice): void
    {
        // Dana yang pelanggannya belum ditentukan tidak bisa dibandingkan
        // dengan pelanggan mana pun. Pemeriksaan ini harus lebih dulu,
        // supaya alasannya tepat: "belum teridentifikasi", bukan
        // "pemindahan antar pelanggan".
        if (empty($header->faskes_id)) {
            throw new CustomerCreditBlockedException(
                'Dana belum teridentifikasi belum boleh dialokasikan. Pelanggan atas dana ini belum '
                .'ditentukan, sehingga alokasi diblokir.'
            );
        }

        $siklus = $invoice->siklus;

        if ((string) $siklus->faskes_id !== (string) $header->faskes_id) {
            throw new CustomerCreditException(
                'Invoice tujuan bukan milik pelanggan yang sama dengan dana kredit pelanggan. '
                .'Pemindahan dana antar pelanggan tidak diizinkan.'
            );
        }

        $this->assertStatusInvoiceEligible($invoice);
    }

    /**
     * Invoice sumber dana refund harus milik pelanggan yang sama dengan
     * dana kredit pelanggan.
     *
     * Mengembalikan dana pelanggan A atas invoice pelanggan B memindahkan
     * uang ke orang yang salah — jadi dicek di pengajuan, bukan hanya di
     * eksekusi.
     */
    private function assertInvoiceMilikPelangganYangSama(CustomerCredit $header, Invoice $invoice): void
    {
        if (empty($header->faskes_id)) {
            throw new CustomerCreditBlockedException(
                'Dana belum teridentifikasi belum boleh dikembalikan ke pelanggan. Pelanggan atas dana '
                .'ini belum ditentukan, sehingga pengembalian diblokir.'
            );
        }

        $siklus = $invoice->siklus;

        if ((string) $siklus->faskes_id !== (string) $header->faskes_id) {
            throw new CustomerCreditException(
                'Invoice sumber dana bukan milik pelanggan yang sama dengan dana kredit pelanggan. '
                .'Pengembalian dana antar pelanggan tidak diizinkan.'
            );
        }
    }

    /**
     * Status invoice yang boleh jadi tujuan alokasi.
     */
    private function assertStatusInvoiceEligible(Invoice $invoice): void
    {
        $eligible = [
            Invoice::STATUS_BELUM_BAYAR,
            Invoice::STATUS_SEBAGIAN,
        ];

        if (! in_array($invoice->status, $eligible, true)) {
            throw new CustomerCreditException(sprintf(
                'Invoice berstatus "%s" tidak dapat menjadi tujuan alokasi kredit pelanggan. '
                .'Hanya invoice yang belum lunas dan belum dibatalkan yang boleh dipakai.',
                (string) $invoice->status,
            ));
        }
    }

    /**
     * Peristiwa yang sama dengan payload berbeda ditolak.
     */
    private function assertPayloadSama(
        CustomerCreditReservation $ada,
        CustomerCredit $header,
        string $tipe,
        string $nominal,
        ?string $invoiceId,
    ): void {
        $bentrok = [];

        if ((string) $ada->customer_credit_id !== (string) $header->id) {
            $bentrok[] = 'pelanggan berbeda';
        }

        if ((string) $ada->tipe !== $tipe) {
            $bentrok[] = sprintf('tipe "%s" vs "%s"', (string) $ada->tipe, $tipe);
        }

        if (! Desimal::samaDengan((string) $ada->nominal, $nominal)) {
            $bentrok[] = sprintf('nominal %s vs %s', (string) $ada->nominal, $nominal);
        }

        if ((string) ($ada->invoice_id ?? '') !== (string) ($invoiceId ?? '')) {
            $bentrok[] = sprintf(
                'invoice "%s" vs "%s"',
                (string) ($ada->invoice_id ?? '-'),
                (string) ($invoiceId ?? '-'),
            );
        }

        if ($bentrok !== []) {
            throw new CustomerCreditException(
                'Permintaan dengan kunci idempotensi yang sama sudah pernah diajukan dengan '
                .'payload berbeda: '.implode('; ', $bentrok).'. Permintaan kedua ditolak.'
            );
        }
    }

    /**
     * Catat jejak audit.
     *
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
            'user_agent' => request()?->userAgent() ?? 'system:CustomerCreditReservationService',
            'lembaga_id' => $lembagaId,
            'created_at' => now(),
        ]);
    }
}
