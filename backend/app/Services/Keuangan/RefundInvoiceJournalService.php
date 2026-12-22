<?php

namespace App\Services\Keuangan;

use App\Models\BuktiPembayaran;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\KategoriJurnal;
use App\Models\RefundRequest;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Jurnal pengembalian dana di tingkat invoice (ACC-05).
 *
 * ## Arah yang disetujui
 *
 * Pengembalian atas invoice yang **masih valid** dan piutangnya **masih bisa
 * ditagih** dicatat sebagai:
 *
 * ```
 *   Dr Piutang Usaha
 *       Cr Kas/Bank
 * ```
 *
 * Karena pengembalian adalah pembalikan dari penerimaan kas, akun debit dan
 * kredit **diambil dari jurnal yang sudah posted untuk invoice itu sendiri**
 * — bukan dari kode COA yang ditebak:
 *
 *   - akun piutang: baris debit jurnal akrual pendapatan invoice
 *     (`akrual_pendapatan_invoice`), yang harus sama dengan akun piutang
 *     yang dikreditkan di jurnal penerimaan kas;
 *   - akun kas: baris debit jurnal penerimaan kas (`settlement_piutang`).
 *
 * Kalau bukti itu tidak ada — jurnal akrual belum dibuat, penerimaan kas
 * belum dibukukan, jurnalnya memuat baris pajak, atau refund melebihi sisa
 * piutang — jurnal **tidak** dibuat. Jurnal yang dibuat tanpa bukti akan
 * menjadi pembukuan baru yang tidak bisa dipertanggungjawabkan, dan
 * memalsukan posisi piutang.
 *
 * Identitas jurnal Deterministik: `ref_type = refund_invoice` dengan
 * `ref_id = refund_requests.id`, jadi satu refund tidak bisa menghasilkan
 * dua jurnal dan pemanggilan berulang aman.
 *
 * ### Batas
 *
 * - Jalur ini **tidak** membalik akun pajak. Invoice berpajak tidak boleh
 *   lewat jalur ini — pemeriksa menolak jurnal penerimaan kas yang memuat
 *   baris selain kas dan piutang.
 * - Pengembalian atas invoice yang dibatalkan (`superseded`) atau yang
 *   piutangnya sudah lunas tidak boleh dibukukan di sini.
 * - Jurnal dibuat di dalam transaksi yang sama dengan entri subledger
 *   refund dan perubahan status refund, supaya buku besar dan subledger
 *   tidak pernah bergerak terpisah.
 */
class RefundInvoiceJournalService
{
    /** Penanda jurnal pengembalian di `jurnal_umum.ref_type`. */
    public const REF_REFUND_INVOICE = 'refund_invoice';

    /**
     * Alasan pemeriksaan yang membuat refund **ditolak** sebelum uang
     * dikirim ke penyedia.
     */
    public const ALASAN_PERIODE_TUTUP = 'periode_tutup';

    public function __construct(
        private SettlementJournalService $journals,
        private PeriodeTutupService $periodeTutup,
    ) {}

    /**
     * Pemeriksaan sebelum uang dikirim ke penyedia.
     *
     * @param  string  $nominal  nominal refund dalam desimal string
     * @return array{siap: bool, kode_alasan: ?string, alasan: ?string, piutang_coa_id: ?string, kas_coa_id: ?string}
     */
    public function cekSiapDibukukan(Invoice $invoice, string $nominal): array
    {
        $lembagaId = $this->lembagaId($invoice);

        try {
            $this->periodeTutup->assertTerbuka(Carbon::now(), $lembagaId);
        } catch (\Throwable $e) {
            return $this->tidakSiap(self::ALASAN_PERIODE_TUTUP, $e->getMessage());
        }

        $akrual = $this->jurnalAkrual($invoice);
        if (! $akrual) {
            return $this->tidakSiap(
                'akrual_tidak_ada',
                'Invoice ini belum punya jurnal pengakuan pendapatan, jadi piutang usaha belum tercatat di buku besar.'
            );
        }

        $settlement = $this->jurnalSettlement($invoice);
        if (! $settlement) {
            return $this->tidakSiap(
                'settlement_tidak_ada',
                'Invoice ini belum punya jurnal penerimaan kas yang sudah posted.'
            );
        }

        $akun = $this->akunTujuan($akrual, $settlement);
        if ($akun === null) {
            return $this->tidakSiap(
                'pasangan_akun_tidak_sesuai',
                'Jurnal penerimaan kas invoice ini bukan pasangan kas–piutang tunggal, jadi perlakuan pembalikannya belum disetujui.'
            );
        }

        [$kasCoaId, $piutangCoaId] = $akun;

        // Nominal pengembalian tidak boleh melebihi kas yang benar-benar
        // diterima invoice itu — uang yang dikembalikan harus berasal dari
        // penerimaan yang tercatat, bukan dari piutang yang belum pernah
        // dibayar.
        $kasDiterima = $invoice->settlementRingkasan()['kas'];
        if (Desimal::lebihBesar($nominal, $kasDiterima)) {
            return $this->tidakSiap(
                'nominal_melebihi_kas_diterima',
                sprintf(
                    'Nominal pengembalian (%s) melebihi kas yang diterima invoice (%s).',
                    $nominal,
                    $kasDiterima
                )
            );
        }

        return [
            'siap' => true,
            'kode_alasan' => null,
            'alasan' => null,
            'piutang_coa_id' => $piutangCoaId,
            'kas_coa_id' => $kasCoaId,
        ];
    }

    /**
     * Catat jurnal pengembalian.
     *
     * Mengembalikan `null` bila kasusnya tidak didukung — jurnal yang tidak
     * ada lebih jujur daripada jurnal yang tidak bisa dipertanggungjawabkan.
     * Alasannya dicatat di jejak audit supaya celah akuntansi tidak
     * disappears tanpa jejak.
     */
    public function catat(
        Invoice $invoice,
        RefundRequest $refund,
        string $nominal,
        ?string $lembagaId,
        ?string $userId,
    ): ?JurnalUmum {
        $cek = $this->cekSiapDibukukan($invoice, $nominal);

        if (! $cek['siap']) {
            Log::warning('refund.invoice.tanpa_jurnal', [
                'refund_id' => $refund->id,
                'invoice_id' => $invoice->id,
                'nominal' => $nominal,
                'kode_alasan' => $cek['kode_alasan'],
                'alasan' => $cek['alasan'],
            ]);

            return null;
        }

        $amount = (float) $nominal;
        $nomorInvoice = (string) ($invoice->nomor_invoice ?? '-');

        return $this->journals->createBalancedJurnal(
            tanggal: Carbon::now(),
            kategoriJenis: KategoriJurnal::JENIS_BKK,
            keterangan: sprintf('Pengembalian dana — Invoice %s', $nomorInvoice),
            refType: self::REF_REFUND_INVOICE,
            refId: (string) $refund->id,
            lembagaId: $lembagaId,
            userId: $userId,
            details: [
                [
                    'coa_id' => $cek['piutang_coa_id'],
                    'debit' => $amount,
                    'kredit' => 0,
                    'keterangan' => 'Piutang Usaha — pengembalian invoice '.$nomorInvoice,
                ],
                [
                    'coa_id' => $cek['kas_coa_id'],
                    'debit' => 0,
                    'kredit' => $amount,
                    'keterangan' => 'Kas/Bank — pengembalian invoice '.$nomorInvoice,
                ],
            ],
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * @return array{siap: bool, kode_alasan: ?string, alasan: ?string, piutang_coa_id: ?null, kas_coa_id: ?null}
     */
    private function tidakSiap(string $kode, string $alasan): array
    {
        return [
            'siap' => false,
            'kode_alasan' => $kode,
            'alasan' => $alasan,
            'piutang_coa_id' => null,
            'kas_coa_id' => null,
        ];
    }

    /**
     * Jurnal akrual pendapatan invoice — bukti bahwa piutang usaha ada.
     */
    private function jurnalAkrual(Invoice $invoice): ?JurnalUmum
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', (string) $invoice->id)
            ->with('details')
            ->first();
    }

    /**
     * Jurnal penerimaan kas invoice — bukti pembayaran aslinya.
     */
    private function jurnalSettlement(Invoice $invoice): ?JurnalUmum
    {
        $buktiIds = BuktiPembayaran::withoutGlobalScope('lembaga')
            ->where('invoice_id', (string) $invoice->id)
            ->where('status_verifikasi', BuktiPembayaran::STATUS_DITERIMA)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        if ($buktiIds === []) {
            return null;
        }

        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
            ->whereIn('ref_id', $buktiIds)
            ->with('details')
            ->orderBy('tanggal')
            ->first();
    }

    /**
     * Pasangan akun kas dan piutang dari jurnal yang sudah posted.
     *
     * Jurnal akrual harus persis satu baris debit (piutang) dan satu baris
     * kredit (pendapatan); jurnal penerimaan kas harus persis satu baris
     * debit (kas) dan satu baris kredit (piutang). Baris lain — misalnya
     * pajak — berarti perlakuan pembalikannya belum disetujui.
     *
     * @return array{0: string, 1: string}|null [kas_coa_id, piutang_coa_id]
     */
    private function akunTujuan(JurnalUmum $akrual, JurnalUmum $settlement): ?array
    {
        $barisAkrual = $akrual->details;
        $barisSettlement = $settlement->details;

        if ($barisAkrual->count() !== 2 || $barisSettlement->count() !== 2) {
            return null;
        }

        $piutangAkrual = $barisAkrual->first(fn (JurnalUmumDetail $d) => (float) $d->debit > 0);
        $kasSettlement = $barisSettlement->first(fn (JurnalUmumDetail $d) => (float) $d->debit > 0);
        $piutangSettlement = $barisSettlement->first(fn (JurnalUmumDetail $d) => (float) $d->kredit > 0);

        if (! $piutangAkrual || ! $kasSettlement || ! $piutangSettlement) {
            return null;
        }

        // Akun piutang di akrual dan di penerimaan kas harus sama; kalau
        // berbeda, yang mana yang benar tidak bisa dipastikan dari bukti.
        if ((string) $piutangAkrual->coa_id !== (string) $piutangSettlement->coa_id) {
            return null;
        }

        return [(string) $kasSettlement->coa_id, (string) $piutangSettlement->coa_id];
    }

    private function lembagaId(Invoice $invoice): ?string
    {
        $siklus = $invoice->relationLoaded('siklus')
            ? $invoice->siklus
            : $invoice->siklus()->withoutGlobalScope('lembaga')->first();

        return $siklus?->lembaga_id ? (string) $siklus->lembaga_id : session('lembaga_id');
    }
}
