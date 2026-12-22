<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditPostingException;
use App\Models\BuktiPembayaran;
use App\Models\CustomerCreditMutation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Reklasifikasi sisa piutang menjadi kewajiban kredit pelanggan saat
 * invoice dibatalkan (supersede).
 *
 * ## Rantai akuntansi yang dihasilkan
 *
 * Untuk invoice 5.000.000 yang lunas dan dibayar penuh:
 *
 *   1. Pengakuan (ADR-01)  Dr Piutang Usaha   5.000.000 / Cr Pendapatan  5.000.000
 *   2. Settlement          Dr Kas/Bank        5.000.000 / Cr Piutang Usaha 5.000.000
 *   3. Pembatalan          Dr Pendapatan      5.000.000 / Cr Piutang Usaha 5.000.000
 *   4. Reklasifikasi       Dr Piutang Usaha   5.000.000 / Cr Kewajiban Kredit Pelanggan 5.000.000
 *
 * Setelah keempat langkah: piutang = 0, kas tidak berubah oleh
 * pembatalan, pendapatan kembali nol, dan kewajiban kredit pelanggan
 * sebesar 5.000.000 — dana yang benar-benar diterima pelanggan dan
 * belum kembali ke sana.
 *
 * ## Dana yang layak direklasifikasi
 *
 * Angka yang dipakai **tidak** berasal dari status pembayaran invoice,
 * melainkan dari saldo piutang yang benar-benar tercatat di buku
 * besar untuk invoice tersebut: pengakuan, pembalikan, dan settlement.
 *
 * Karena pembalikan membalik seluruh pengakuan, saldo piutang setelah
 * pembalikan bernilai negatif sebesar kas yang benar-benar masuk. Nilainya
 * negatif itulah yang direklasifikasi — bukan `invoice.total_tagihan`,
 * bukan `invoice.totalDiterima()`, dan bukan status `lunas`.
 *
 * Kalau settlement belum pernah diposting, saldo piutang berakhir di nol
 * sehingga tidak ada dana pelanggan yang direklasifikasi. Kredit pelanggan
 * tidak pernah dibuat dari status pembayaran saja.
 *
 * ## Yang tidak boleh terjadi di sini
 *
 *   - Tidak ada pengembalian dana otomatis (refund).
 *   - Tidak ada alokasi dana ke invoice pengganti.
 *   - Tidak ada pengakuan pendapatan tambahan.
 *   - Tidak ada kas yang diposting kedua kali.
 *   - Tidak ada penjadwalan piutang yang dipaksa menjadi nol — saldo
 *     negatif akibat pembatalan dipindahkan ke kewajiban, bukan
 *     dipotong paksa.
 */
class CustomerCreditCancellationService
{
    /**
     * Prefix kunci idempotensi reklasifikasi.
     *
     * Satu invoice menghasilkan paling banyak satu reklasifikasi, jadi
     * kuncinya diturunkan dari invoice itu sendiri.
     */
    public const PREFIX_KUNCI = 'cc:terima:settlement:';

    public function __construct(
        private CustomerCreditPostingService $posting,
        private CustomerCreditCoaResolver $coaResolver,
        private SettlementJournalService $journals,
        private InvoiceArService $invoiceAr,
        private OverpaymentService $overpayment,
    ) {}

    /**
     * Reklasifikasikan dana pelanggan yang tersisa setelah invoice
     * dibatalkan.
     *
     * Mengembalikan mutasi yang dibuat, atau `null` bila tidak ada dana
     * pelanggan yang layak direklasifikasi.
     *
     * @throws CustomerCreditBlockedException skenario yang belum diputuskan
     *                                        akuntan (refund tanpa jejak
     *                                        akuntansi, akrual hilang).
     * @throws CustomerCreditPostingException pemetaan akun atau jurnal
     *                                        tidak dapat dibuat.
     */
    public function reclassifyEligibleFunds(Invoice $invoice, ?string $userId = null): ?CustomerCreditMutation
    {
        $siklus = $invoice->relationLoaded('siklus') ? $invoice->siklus : $invoice->siklus()->first();

        if (! $siklus || ! $siklus->lembaga_id) {
            throw new CustomerCreditBlockedException(
                'Konteks lembaga invoice tidak dapat ditentukan, reklasifikasi kewajiban kredit pelanggan diblokir.'
            );
        }

        $lembagaId = (string) $siklus->lembaga_id;
        $faskesId = $siklus->faskes_id;

        if (empty($faskesId)) {
            throw new CustomerCreditBlockedException(
                'Pelanggan invoice tidak dapat ditentukan, dana belum teridentifikasi belum diputuskan '
                .'sehingga reklasifikasi diblokir.'
            );
        }

        $akrual = $this->journals->existingJurnal(
            AccrualJournalService::REF_PENDAPATAN_INVOICE,
            $invoice->id,
            $lembagaId,
        );

        $pembalik = $this->journals->existingJurnal(
            AccrualJournalService::REF_PENDAPATAN_REVERSAL,
            $invoice->id,
            $lembagaId,
        );

        $settlement = $this->jurnalSettlement($invoice, $lembagaId);

        // Tidak pernah ada pengakuan dan tidak pernah ada kas masuk → tidak
        // ada dana yang tertahan. Bukan kondisi yang perlu diblokir.
        if (! $akrual && $settlement->isEmpty()) {
            return null;
        }

        // Ada kas masuk tapi pengakuan pendapatan aslinya tidak ditemukan.
        // Eligible amount tidak dapat ditentukan tanpa akrual itu, jadi
        // skenarionya diblokir untuk investigasi — bukan dikira-kira.
        if (! $akrual) {
            throw new CustomerCreditBlockedException(
                'Jurnal akrual pendapatan untuk invoice ini tidak ditemukan sementara penerimaan kas untuk '
                .'invoice yang sama sudah terposting di buku besar. Dana pelanggan tidak dapat dihitung '
                .'tanpa pengakuan aslinya, reklasifikasi diblokir sampai jurnal asal ditemukan atau '
                .'kejadiannya diinvestigasi.'
            );
        }

        $this->assertTidakAdaRefundTanpaJejakAkuntansi($invoice, $lembagaId);

        $coaPiutangId = $this->invoiceAr->coaPiutangId($lembagaId, $invoice);

        if (! $coaPiutangId) {
            throw new CustomerCreditBlockedException(
                'Akun piutang yang dipakai untuk invoice ini tidak dapat ditentukan secara unik dari '
                .'jurnal yang tercatat. Reklasifikasi diblokir sampai akun piutang dapat dipastikan.'
            );
        }

        $saldoPiutang = $this->invoiceAr->saldoPiutangDasar($lembagaId, $invoice, $coaPiutangId);

        // Tidak ada piutang kredit → tidak ada dana pelanggan yang perlu
        // direklasifikasi. Invoice yang belum dibayar tidak menghasilkan
        // kredit pelanggan.
        if (! Desimal::lebihKecil($saldoPiutang, Desimal::nol())) {
            return null;
        }

        $eligible = Desimal::kurang(Desimal::nol(), $saldoPiutang);

        // Kelebihan bayar yang **sudah** direklasifikasi menjadi kewajiban
        // untuk invoice ini tidak boleh direklasifikasi dua kali. Tanpa
        // pengurangan ini, invoice yang kelebihan bayarnya lalu dibatalkan
        // akan menghasilkan kewajiban pelanggan melebihi kas yang benar-benar
        // diterima.
        $sudahDikreditkan = $this->overpayment->kelebihanSudahDireklasifikasi($lembagaId, $invoice);
        $eligible = Desimal::kurang($eligible, $sudahDikreditkan);

        if (! Desimal::lebihBesar($eligible, Desimal::nol())) {
            return null;
        }

        // Akun kendali kewajiban: fail-closed. Pemetaan yang hilang atau
        // tidak valid menolak operasi, tidak mencari akun pengganti.
        $coaKewajiban = $this->coaResolver->resolve($lembagaId);

        $tanggal = $this->tanggalPencatatanKewajiban($pembalik, $settlement);

        $hasil = $this->posting->posting(
            lembagaId: $lembagaId,
            tipe: CustomerCreditMutation::TIPE_TERIMA,
            arah: CustomerCreditMutation::ARAH_TAMBAH,
            nominal: $eligible,
            idempotencyKey: self::PREFIX_KUNCI.$invoice->id,
            sourceType: CustomerCreditMutation::SOURCE_SETTLEMENT,
            sourceId: $invoice->id,
            barisJurnal: [
                [
                    'coa_id' => $coaPiutangId,
                    'debit' => $eligible,
                    'kredit' => Desimal::nol(),
                    'keterangan' => 'Piutang usaha — reclass ke kewajiban kredit pelanggan',
                ],
                [
                    'coa_id' => $coaKewajiban->id,
                    'debit' => Desimal::nol(),
                    'kredit' => $eligible,
                    'keterangan' => 'Kewajiban kredit pelanggan — '.$coaKewajiban->nama,
                ],
            ],
            faskesId: (string) $faskesId,
            invoiceId: $invoice->id,
            userId: $userId,
            catatan: sprintf(
                'Reklasifikasi sisa piutang invoice %s menjadi kewajiban kredit pelanggan',
                (string) ($invoice->nomor_invoice ?? $invoice->id),
            ),
            tanggal: $tanggal,
        );

        Log::info('customer_credit.reklasifikasi_pembatalan', [
            'invoice_id' => $invoice->id,
            'lembaga_id' => $lembagaId,
            'nominal' => $eligible,
            'mutasi_id' => $hasil['mutasi']->id,
            'jurnal_id' => $hasil['jurnal']->id ?? null,
            'dibuat' => $hasil['dibuat'],
        ]);

        return $hasil['mutasi'];
    }

    /**
     * Mutasi kewajiban kredit pelanggan yang sudah tercatat untuk satu
     * invoice.
     */
    public function cariMutasiUntukInvoice(string $lembagaId, string $invoiceId): ?CustomerCreditMutation
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('invoice_id', $invoiceId)
            ->orderBy('created_at')
            ->first();
    }

    /**
     * Jurnal settlement (penerimaan kas) yang benar-benar terposting untuk
     * invoice ini.
     *
     * @return Collection<int, JurnalUmum>
     */
    private function jurnalSettlement(Invoice $invoice, string $lembagaId): Collection
    {
        $buktiIds = BuktiPembayaran::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->pluck('id');

        $jurnal = [];

        foreach ($buktiIds as $buktiId) {
            $j = $this->journals->existingJurnal(
                SettlementJournalService::REF_PIUTANG_SETTLEMENT,
                (string) $buktiId,
                $lembagaId,
            );

            if ($j) {
                $jurnal[] = $j;
            }
        }

        return collect($jurnal);
    }

    /**
     * Tanggal pencatatan kewajiban kredit pelanggan.
     *
     * Kewajiban lahir ketika **dua hal** benar-benar terjadi: dana masuk
     * (settlement terposting) dan kewajiban ekonomi dibatalkan (pembalik
     * terposting). Tanggal pencatatan adalah tanggal yang **paling akhir**
     * dari keduanya — kewajiban tidak boleh pernah dicatat lebih tua dari
     * penerimaan dananya, karena itu berarti mengarang kewajiban atas
     * dana yang belum pernah masuk.
     *
     * @param  Collection<int, JurnalUmum>  $settlement
     */
    private function tanggalPencatatanKewajiban(?JurnalUmum $pembalik, Collection $settlement): Carbon
    {
        $tanggal = $pembalik ? Carbon::parse($pembalik->tanggal) : null;

        foreach ($settlement as $j) {
            $t = Carbon::parse($j->tanggal);

            if ($tanggal === null || $t->gt($tanggal)) {
                $tanggal = $t;
            }
        }

        return $tanggal ?? now();
    }

    /**
     * Refund yang pernah tercatat untuk invoice ini.
     *
     * Jalur refund saat ini membuat entri subledger tanpa jurnal buku
     * besar (ACC-05) — jadi tidak ada jejak akuntansi yang menunjukkan
     * berapa dana yang sebenarnya sudah kembali ke pelanggan. Angka
     * eligible tidak boleh dikira-kira dari status entri refund.
     */
    private function assertTidakAdaRefundTanpaJejakAkuntansi(Invoice $invoice, string $lembagaId): void
    {
        $ada = LedgerEntry::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_REFUND)
            ->exists();

        if (! $ada) {
            return;
        }

        Log::warning('customer_credit.refund_tanpa_jejak_akuntansi', [
            'invoice_id' => $invoice->id,
            'lembaga_id' => $lembagaId,
            'reason' => 'Refund tercatat pada subledger tanpa jurnal buku besar',
        ]);

        throw new CustomerCreditBlockedException(
            'Invoice ini punya catatan pengembalian dana pada subledger, tetapi pengembalian tersebut '
            .'tidak punya jejak jurnal buku besar. Dana pelanggan tidak dapat dihitung tanpa jejak itu, '
            .'reklasifikasi diblokir sampai refund diinvestigasi.'
        );
    }
}
