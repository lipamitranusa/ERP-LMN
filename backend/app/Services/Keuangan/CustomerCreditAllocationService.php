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
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Services\Payment\InvoicePaidCalculator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Alokasi dana kewajiban kredit pelanggan ke invoice lain.
 *
 * ## Yang terjadi saat alokasi
 *
 * ```
 *   Dr Kewajiban Kredit Pelanggan   X
 *      Cr Piutang Usaha             X
 * ```
 *
 * Kewajiban dan piutang **keduanya turun**. Tidak ada kas baru, tidak ada
 * pendapatan baru, dan tidak ada pengakuan ganda. Dana yang sebelumnya
 * "menggenap" piutang invoice lama dipakai untuk mengurangi piutang invoice
 * lain.
 *
 * Alokasi **bukan** penerimaan kas. `bukti_pembayaran` tidak disentuh dan
 * entri `piutang_lunas` — penanda pemasukan kas — tidak dibuat untuk bagian
 * yang dilunasi dengan kredit. Yang berubah adalah saldo piutang di buku
 * besar, dan itu dicatat di subledger lewat entri bertipe `alokasi_kredit`
 * supaya operasional dan buku besar bisa dibandingkan.
 *
 * Status pembayaran invoice **tetap disinkronkan** setelah alokasi
 * (Batch C.2B): piutang invoice sudah tertutup di buku besar, jadi status
 * invoice harus ikut mencerminkan penyelesaian yang sebenarnya. Sinkronisasi
 * ini tidak mengakui kas baru — bagian kas dan bagian kredit tetap
 * dilaporkan terpisah.
 *
 * ## Syarat yang tidak bisa dinegosiasi
 *
 *   - Target harus invoice **milik pelanggan yang sama**, tenant yang sama,
 *     berstatus eligible, dan punya **piutang yang tercatat di buku
 *     besar**. `invoice.total_tagihan` bukan sumber kebenaran.
 *   - Nominal tidak boleh melebihi sisa piutang target, dan tidak boleh
 *     melebihi saldo yang tersedia.
 *   - Dana belum teridentifikasi, dana yang sudah dikembalikan, dan dana
 *     yang sudah pernah dialokasikan tidak boleh dialokasikan lagi.
 *   - Pemetaan akun kewajiban harus valid — fail-closed, tanpa akun
 *     pengganti.
 */
class CustomerCreditAllocationService
{
    /** Prefix kunci idempotensi alokasi. */
    public const PREFIX_KUNCI = 'cc:alokasi:';

    public function __construct(
        private CustomerCreditOtorisasi $otorisasi,
        private CustomerCreditPostingService $posting,
        private CustomerCreditCoaResolver $coaResolver,
        private InvoiceArService $invoiceAr,
        private CustomerCreditSaldoService $saldo,
        private InvoicePaidCalculator $paidCalculator,
        private CustomerCreditLockService $lock,
    ) {}

    /**
     * Eksekusi reservasi alokasi yang sudah disetujui.
     *
     * @return array{mutasi: CustomerCreditMutation, jurnal: mixed, reservasi: CustomerCreditReservation}
     *
     * @throws CustomerCreditAuthorizationException
     * @throws CustomerCreditBlockedException
     * @throws CustomerCreditException
     */
    public function eksekusiAlokasi(
        AkunPengguna $aktor,
        string $lembagaId,
        CustomerCreditReservation $reservasi,
    ): array {
        $this->otorisasi->assertIzin($aktor, CustomerCreditHakAkses::AKSI_EKSEKUSI, $lembagaId);

        if ($reservasi->tipe !== CustomerCreditReservation::TIPE_ALOKASI) {
            throw new CustomerCreditException(
                'Reservasi ini bukan tipe alokasi, layanan alokasi tidak dapat memprosesnya.'
            );
        }

        // Reservasi dibaca di **luar** transaksi.
        //
        // Alasannya urutan read view. Pada MySQL (REPEATABLE READ) read view
        // transaksi terbentuk pada statement consistent-read pertama. Kalau
        // baca reservasi ini terjadi sebagai statement pertama di dalam
        // transaksi, read view terbentuk **sebelum** kunci header diambil —
        // sehingga sisa piutang invoice dibaca dari snapshot lama. Dua
        // alokasi ke target yang sama lalu sama-sama melihat sisa piutang
        // yang sama dan sama-sama lolos, padahal hanya satu yang boleh
        // menutup piutang itu.
        //
        // Dengan baca ini di luar transaksi, statement pertama di dalam
        // transaksi adalah kunci header (current read, tidak membentuk read
        // view). Read view baru terbentuk setelah kunci header berhasil —
        // yaitu setelah transaksi lain untuk pelanggan yang sama selesai.
        $terkunci = CustomerCreditReservation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereKey($reservasi->id)
            ->first();

        if (! $terkunci) {
            throw new CustomerCreditException(
                'Reservasi tidak ditemukan pada tenant yang diminta.'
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

        return DB::transaction(function () use ($aktor, $lembagaId, $terkunci, $faskesHeader) {
            // Urutan kunci: header → invoice → reservasi.
            $header = $this->lock->kunci(
                $lembagaId,
                (string) $terkunci->customer_credit_id,
                $faskesHeader,
            );

            if (empty($header->faskes_id)) {
                throw new CustomerCreditBlockedException(
                    'Dana belum teridentifikasi belum boleh dialokasikan. Pelanggan atas dana ini belum '
                    .'ditentukan, sehingga alokasi diblokir.'
                );
            }

            $invoice = $this->invoiceAr->ambilInvoiceTenant($lembagaId, (string) $terkunci->invoice_id);

            // Kunci baris invoice supaya dua alokasi ke target yang sama
            // tidak sama-sama melihat sisa piutang yang sama.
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

            $nominal = Desimal::dari((string) $reservasiTerkunci->nominal, 'nominal alokasi');

            $this->assertSaldoCukup($lembagaId, (string) $header->id, $nominal, (string) $reservasiTerkunci->id);

            $coaPiutangId = $this->coaPiutangTarget($lembagaId, $invoice);
            $sisaPiutang = $this->invoiceAr->saldoPiutang($lembagaId, $invoice, $coaPiutangId);

            if (! Desimal::lebihBesar($sisaPiutang, Desimal::nol())) {
                throw new CustomerCreditBlockedException(sprintf(
                    'Invoice tujuan tidak punya piutang yang tercatat di buku besar. '
                    .'Alokasi dana kredit pelanggan hanya boleh menutup piutang yang benar-benar '
                    .'tercatat, bukan nominal tagihan.'
                ));
            }

            if (Desimal::lebihBesar($nominal, $sisaPiutang)) {
                throw new CustomerCreditException(sprintf(
                    'Nominal alokasi %s melebihi sisa piutang invoice tujuan %s. '
                    .'Alokasi ditolak agar piutang tidak menjadi negatif.',
                    $nominal,
                    $sisaPiutang,
                ));
            }

            $this->assertPelangganSama($header, $invoice);
            $this->assertTanpaPajak($lembagaId, $invoice, $coaPiutangId);
            $this->assertTidakAdaRefundTanpaJejak($invoice);

            $coaKewajiban = $this->coaResolver->resolve($lembagaId);

            $hasil = $this->posting->posting(
                lembagaId: $lembagaId,
                tipe: CustomerCreditMutation::TIPE_ALOKASI,
                arah: CustomerCreditMutation::ARAH_KURANG,
                nominal: $nominal,
                idempotencyKey: self::PREFIX_KUNCI.$reservasiTerkunci->id,
                sourceType: CustomerCreditMutation::SOURCE_RESERVASI,
                sourceId: (string) $reservasiTerkunci->id,
                barisJurnal: [
                    [
                        'coa_id' => $coaKewajiban->id,
                        'debit' => $nominal,
                        'kredit' => Desimal::nol(),
                        'keterangan' => 'Kewajiban kredit pelanggan — '.$coaKewajiban->nama,
                    ],
                    [
                        'coa_id' => $coaPiutangId,
                        'debit' => Desimal::nol(),
                        'kredit' => $nominal,
                        'keterangan' => 'Piutang usaha — alokasi kredit pelanggan',
                    ],
                ],
                faskesId: (string) $header->faskes_id,
                invoiceId: (string) $invoice->id,
                userId: $aktor->id,
                catatan: sprintf(
                    'Alokasi kewajiban kredit pelanggan ke invoice %s',
                    (string) ($invoice->nomor_invoice ?? $invoice->id),
                ),
                tanggal: $this->tanggalAlokasi($lembagaId, $invoice),
            );

            $reservasiTerkunci->forceFill([
                'status' => CustomerCreditReservation::STATUS_DIEXECUTE,
            ])->save();

            // Subledger operasional: alokasi dicatat supaya bisa
            // dibandingkan dengan buku besar.
            $this->catatSubledger($invoice, $nominal, (string) $hasil['mutasi']->id);

            // Status invoice disinkronkan dengan penyelesaian yang
            // sebenarnya: piutang invoice sudah tertutup di buku besar, jadi
            // statusnya harus ikut. Tanpa pengakuan kas baru — bagian kas
            // dan bagian kredit tetap terpisah.
            $this->paidCalculator->recalculate($invoice);

            $this->audit(
                $aktor, $lembagaId, 'customer_credit.alokasi_dieksekusi',
                $reservasiTerkunci->id, ['status' => CustomerCreditReservation::STATUS_DISETUJUI], [
                    'status' => CustomerCreditReservation::STATUS_DIEXECUTE,
                    'nominal' => $nominal,
                    'mutasi_id' => (string) $hasil['mutasi']->id,
                    'jurnal_id' => (string) $hasil['jurnal']->id,
                    'invoice_tujuan_id' => (string) $invoice->id,
                ],
            );

            return [
                'mutasi' => $hasil['mutasi'],
                'jurnal' => $hasil['jurnal'],
                'reservasi' => $reservasiTerkunci,
            ];
        }, 3);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Saldo posted harus menutup nominal, dan penahan lain tidak boleh
     * melebihi dana yang tersedia.
     *
     * Reservasi yang sedang dieksekusi dihitung sebagai penahan di
     * `reserved`. Ia **tidak** boleh mengurangi dana dua kali: bila
     * pemeriksaannya memakai `available` apa adanya, nominalnya terhitung
     * sekali saat persetujuan dan sekali lagi saat eksekusi.
     */
    private function assertSaldoCukup(
        string $lembagaId,
        string $customerCreditId,
        string $nominal,
        string $reservasiId,
    ): void {
        $saldo = $this->saldo->saldo($lembagaId, $customerCreditId);

        if (Desimal::lebihKecil($saldo['posted'], $nominal)) {
            throw new CustomerCreditException(sprintf(
                'Saldo kewajiban kredit pelanggan tidak cukup: tersedia %s, diminta %s.',
                $saldo['posted'],
                $nominal,
            ));
        }

        // Penahan lain = reserved − reservasi yang sedang dieksekusi.
        $tersediaTanpaIni = Desimal::tambah($saldo['available'], $nominal);

        if (Desimal::lebihKecil($tersediaTanpaIni, $nominal)) {
            throw new CustomerCreditException(sprintf(
                'Penahan lain melebihi dana yang tersedia: tersedia tanpa reservasi ini %s, '
                .'diminta %s. Saldo tersedia negatif adalah pelanggaran invarian.',
                $tersediaTanpaIni,
                $nominal,
            ));
        }
    }

    /**
     * Akun piutang yang dipakai invoice target, diturunkan dari jurnal
     * invoice itu sendiri.
     */
    private function coaPiutangTarget(string $lembagaId, Invoice $invoice): string
    {
        $coaId = $this->invoiceAr->coaPiutangId($lembagaId, $invoice);

        if (! $coaId) {
            throw new CustomerCreditBlockedException(
                'Akun piutang invoice tujuan tidak dapat ditentukan dari jurnal yang tercatat. '
                .'Alokasi diblokir sampai akun piutang dapat dipastikan.'
            );
        }

        return $coaId;
    }

    /**
     * Dana pelanggan A tidak boleh menutup piutang pelanggan B.
     *
     * Tanpa pemeriksaan ini, kewajiban kredit pelanggan bisa dialokasikan
     * ke invoice pelanggan lain — memindahkan kewajiban antar-pelanggan
     * tanpa jejak persetujuan siapa pun.
     */
    private function assertPelangganSama(CustomerCredit $header, Invoice $invoice): void
    {
        // Dana yang pelanggannya belum ditentukan tidak bisa dibandingkan
        // dengan pelanggan mana pun — alasannya "belum teridentifikasi",
        // bukan "pemindahan antar pelanggan".
        if (empty($header->faskes_id)) {
            throw new CustomerCreditBlockedException(
                'Dana belum teridentifikasi belum boleh dialokasikan. Pelanggan atas dana ini '
                .'belum ditentukan, sehingga alokasi diblokir.'
            );
        }

        $faskesIdInvoice = $invoice->siklus?->faskes_id;

        if (empty($faskesIdInvoice)) {
            throw new CustomerCreditBlockedException(
                'Pelanggan invoice tujuan tidak dapat ditentukan. Alokasi diblokir sampai '
                .'pelanggan invoice bisa dipastikan.'
            );
        }

        if ((string) $faskesIdInvoice !== (string) $header->faskes_id) {
            throw new CustomerCreditException(
                'Invoice tujuan bukan milik pelanggan yang sama dengan dana kredit pelanggan. '
                .'Pemindahan dana antar pelanggan tidak diizinkan.'
            );
        }
    }

    /**
     * Alokasi tidak boleh menyentuh invoice yang perlakuannya pajaknya belum
     * diputuskan.
     *
     * Deteksi konservatif: kalau jurnal akrual invoice memakai akun selain
     * piutang dan pendapatan, invoice itu memuat komponen pajak (atau
     * komponen lain yang belum diputuskan). Kebijakan pajak ditunda ke
     * Batch C.3.
     */
    private function assertTanpaPajak(string $lembagaId, Invoice $invoice, string $coaPiutangId): void
    {
        $akrual = $this->jurnalAkrual($lembagaId, $invoice);

        if (! $akrual) {
            return;
        }

        $coaPendapatanId = $this->invoiceAr->coaPendapatanId($lembagaId, $invoice);

        $lain = $akrual->details()->get()
            ->pluck('coa_id')->unique()
            ->reject(fn ($id) => (string) $id === (string) $coaPiutangId)
            ->reject(fn ($id) => $coaPendapatanId !== null && (string) $id === (string) $coaPendapatanId)
            ->values();

        if ($lain->isNotEmpty()) {
            throw new CustomerCreditBlockedException(
                'Invoice tujuan memuat komponen pajak atau komponen lain yang perlakuannya belum '
                .'diputuskan. Kebijakan pajak ditunda ke Batch C.3, alokasi diblokir.'
            );
        }
    }

    /**
     * Invoice dengan catatan pengembalian dana tanpa jejak jurnal tidak
     * boleh jadi target: sisa piutangnya di buku besar tidak dapat dipercaya.
     */
    private function assertTidakAdaRefundTanpaJejak(Invoice $invoice): void
    {
        $ada = LedgerEntry::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_REFUND)
            ->exists();

        if (! $ada) {
            return;
        }

        throw new CustomerCreditBlockedException(
            'Invoice tujuan punya catatan pengembalian dana pada subledger tanpa jejak jurnal buku '
            .'besar. Sisa piutang invoice tidak dapat dipercaya, alokasi diblokir sampai refund '
            .'diinvestigasi.'
        );
    }

    /**
     * Entri subledger untuk alokasi.
     *
     * `nominal_neto` negatif menandai pengurangan piutang — konvensi yang
     * sama dipakai entri penyesuaian dan refund.
     */
    private function catatSubledger(Invoice $invoice, string $nominal, string $mutasiId): void
    {
        LedgerEntry::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $invoice->siklus_id,
            'invoice_id' => $invoice->id,
            'konfigurasi_pajak_id' => null,
            'tipe' => LedgerEntry::TIPE_ALOKASI_KREDIT,
            'nominal_bruto' => $nominal,
            'potongan_ppn' => 0,
            'potongan_pph' => 0,
            'nominal_neto' => Desimal::kurang(Desimal::nol(), $nominal),
            'detail' => [
                'tipe' => LedgerEntry::TIPE_ALOKASI_KREDIT,
                'mutasi_id' => $mutasiId,
                'keterangan' => 'Alokasi kewajiban kredit pelanggan — bukan penerimaan kas',
            ],
            'created_at' => now(),
        ]);
    }

    /**
     * Tanggal pencatatan alokasi — tanggal periode tempat piutang target
     * tercatat, bukan tanggal hari ini.
     */
    private function tanggalAlokasi(string $lembagaId, Invoice $invoice): Carbon
    {
        $akrual = $this->jurnalAkrual($lembagaId, $invoice);

        if ($akrual) {
            return Carbon::parse($akrual->tanggal);
        }

        return now();
    }

    private function jurnalAkrual(string $lembagaId, Invoice $invoice): ?JurnalUmum
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->first();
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
            'user_agent' => request()?->userAgent() ?? 'system:CustomerCreditAllocationService',
            'lembaga_id' => $lembagaId,
            'created_at' => now(),
        ]);
    }
}
