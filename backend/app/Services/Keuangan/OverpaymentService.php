<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditCoaMappingException;
use App\Models\BuktiPembayaran;
use App\Models\CustomerCreditMutation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Reklasifikasi kelebihan bayar menjadi kewajiban kredit pelanggan (ACC-12).
 *
 * ## Yang terjadi
 *
 * Pelanggan membayar **lebih besar** dari piutang yang tercatat. Kas yang
 * masuk dicatat utuh ke piutang usaha, sehingga piutang berakhir bernilai
 * negatif — neraca menampilkan angka yang tidak mungkin, dan tidak ada akun
 * liabilitas yang menampung kelebihan tersebut.
 *
 * ```
 *   Settlement   Dr Kas/Bank        120.000.000
 *                   Cr Piutang Usaha 120.000.000
 *   Reklasifikasi Dr Piutang Usaha   20.000.000
 *                   Cr Kewajiban Kredit Pelanggan 20.000.000
 * ```
 *
 * Sesudahnya piutang = 0, kas tetap 120.000.000, dan kewajiban kredit
 * pelanggan 20.000.000 — dana yang benar-benar diterima pelanggan dan
 * belum kembali ke sana (ADR-14).
 *
 * ## Batas yang dijaga
 *
 *   - **Kewajiban harus punya akun.** Akun kendali ditentukan per tenant
 *     lewat `lembaga.customer_credit_liability_coa_id` (M-12). Pemetaan yang
 *     hilang, tidak aktif, lintas tenant, atau salah klasifikasi **menolak**
 *     operasi — tidak ada fallback ke `2106`/`2109` maupun ke akun lain.
 *   - **Tanpa pengakuan pendapatan.** Kelebihan bayar bukan pendapatan:
 *     tidak ada jurnal pendapatan, tidak ada pengakuan sisa periode.
 *   - **Tanpa kas kedua.** Reklasifikasi hanya memindahkan saldo piutang ke
 *     kewajiban; kas masuk tetap satu kali.
 *   - **Tanpa piutang negatif.** Bila kelebihan tidak bisa direklasifikasi,
 *     settlement **tidak** diposting — piutang negatif lebih buruk daripada
 *     kas yang belum tercatat.
 *   - **Hanya kalau ada piutang tercatat.** Kelebihan dihitung terhadap
 *     piutang yang **tercatat di buku besar**. Invoice yang belum punya
 *     jurnal pengakuan tidak punya piutang yang bisa dibandingkan, dan
 *     skenario itu bukan kelebihan bayar — ia ditangani sebagai temuan
 *     akrual (ACC-11), bukan di sini.
 */
class OverpaymentService
{
    /**
     * Prefix kunci idempotensi reklasifikasi kelebihan bayar.
     *
     * Satu bukti pembayaran menghasilkan paling banyak satu reklasifikasi.
     */
    public const PREFIX_KUNCI = 'cc:kelebihan:';

    public function __construct(
        private InvoiceArService $invoiceAr,
        private CustomerCreditPostingService $posting,
        private CustomerCreditCoaResolver $coaResolver,
        private JurnalRefService $jurnalRef,
    ) {}

    /**
     * Kelebihan bayar yang **menjadi** tanggung jawab bukti pembayaran ini.
     *
     * Angka ini dihitung dari saldo piutang invoice **sebelum** kas dari bukti ini
     * masuk, lalu dikurangi kelebihan yang sudah direklasifikasi untuk
     * invoice yang sama. Jadi nilainya:     *
     *   - tidak berubah ketika pemanggilan diulang (settlement-nya sudah
     *     terposting atau belum);
     *   - hanya sebesar kelebihan **bertambah**, bukan seluruh akumulasi —
     *     supaya dua bukti pembayaran tidak mereklasifikasi kelebihan yang
     *     sama dua kali.
     *
     * @return array{ada: bool, nominal: string}
     */
    public function hitungKelebihan(Invoice $invoice, BuktiPembayaran $bukti, string $nominalDiterima): array
    {
        $lembagaId = $this->lembagaId($invoice);

        if ($lembagaId === null) {
            return ['ada' => false, 'nominal' => Desimal::nol()];
        }

        // Tanpa pengakuan piutang, tidak ada piutang tercatat yang bisa
        // dibandingkan — bukan kelebihan bayar.
        if (! $this->jurnalAkrual($lembagaId, $invoice)) {
            return ['ada' => false, 'nominal' => Desimal::nol()];
        }

        // Invoice yang pengakuannya sudah dibalik (supersede) ditangani
        // oleh jalur pembatalan, bukan oleh jalur kelebihan bayar.
        if ($this->jurnalPembalik($lembagaId, $invoice)) {
            return ['ada' => false, 'nominal' => Desimal::nol()];
        }

        $coaPiutangId = $this->invoiceAr->coaPiutangId($lembagaId, $invoice);

        if (! $coaPiutangId) {
            return ['ada' => false, 'nominal' => Desimal::nol()];
        }

        $saldo = $this->invoiceAr->saldoPiutang($lembagaId, $invoice, $coaPiutangId);

        // Kredit settlement milik bukti ini dikembalikan ke saldo supaya
        // perhitungan tidak berubah antara pemanggilan pertama dan ulang.
        $kreditBuktiIni = $this->kreditSettlementBukti($lembagaId, $bukti->id, $coaPiutangId);

        // Reklasifikasi yang sudah pernah dibuat menambah saldo piutang
        // (Dr Piutang), jadi dikurangi agar piutang murni yang dihitung.
        $sudahDireklasifikasi = $this->kelebihanSudahDireklasifikasi($lembagaId, $invoice);

        $piutangMurni = Desimal::kurang(
            Desimal::tambah($saldo, $kreditBuktiIni),
            $sudahDireklasifikasi,
        );

        $piutangSetelahMasuk = Desimal::kurang($piutangMurni, $nominalDiterima);

        if (! Desimal::lebihKecil($piutangSetelahMasuk, Desimal::nol())) {
            return ['ada' => false, 'nominal' => Desimal::nol()];
        }

        $kelebihanTotal = Desimal::kurang(Desimal::nol(), $piutangSetelahMasuk);

        $kelebihanBaru = Desimal::kurang($kelebihanTotal, $sudahDireklasifikasi);

        if (! Desimal::lebihBesar($kelebihanBaru, Desimal::nol())) {
            return ['ada' => false, 'nominal' => Desimal::nol()];
        }

        return ['ada' => true, 'nominal' => $kelebihanBaru];
    }

    /**
     * Pastikan kelebihan **bisa** direklasifikasi sebelum kas dicatat.
     *
     * Pemeriksaan dilakukan lebih dulu supaya kas tidak pernah masuk ke
     * buku besar tanpa liabilitas penyeimbingnya.
     *
     * @throws CustomerCreditBlockedException
     * @throws CustomerCreditCoaMappingException
     */
    public function assertSiapMencatat(Invoice $invoice, string $lembagaId): void
    {
        $siklus = $invoice->relationLoaded('siklus') ? $invoice->siklus : $invoice->siklus()->first();

        if (empty($siklus?->faskes_id)) {
            throw new CustomerCreditBlockedException(
                'Pelanggan atas dana ini belum dapat ditentukan, sehingga kelebihan bayar tidak dapat '
                .'direklasifikasi menjadi kewajiban kredit pelanggan. Dana belum teridentifikasi belum '
                .'diputusan, settlement diblokir.'
            );
        }

        // Fail-closed: pemetaan yang hilang atau tidak valid menolak operasi.
        $this->coaResolver->resolve($lembagaId);
    }

    /**
     * Reklasifikasi kelebihan bayar menjadi kewajiban kredit pelanggan.
     *
     * ```
     *   Dr Piutang Usaha             X
     *      Cr Kewajiban Kredit Pelanggan  X
     * ```
     */
    public function reclassify(
        Invoice $invoice,
        BuktiPembayaran $bukti,
        string $nominal,
        Carbon $tanggal,
        ?string $userId = null,
    ): ?CustomerCreditMutation {
        $lembagaId = $this->lembagaId($invoice);

        if ($lembagaId === null) {
            throw new CustomerCreditBlockedException(
                'Konteks lembaga invoice tidak dapat ditentukan, reklasifikasi kelebihan bayar diblokir.'
            );
        }

        $siklus = $invoice->relationLoaded('siklus') ? $invoice->siklus : $invoice->siklus()->first();
        $faskesId = (string) ($siklus?->faskes_id ?? '');

        if ($faskesId === '') {
            throw new CustomerCreditBlockedException(
                'Pelanggan atas dana ini belum dapat ditentukan, sehingga kelebihan bayar tidak dapat '
                .'direklasifikasi menjadi kewajiban kredit pelanggan.'
            );
        }

        $coaPiutangId = $this->invoiceAr->coaPiutangId($lembagaId, $invoice);

        if (! $coaPiutangId) {
            throw new CustomerCreditBlockedException(
                'Akun piutang yang dipakai untuk invoice ini tidak dapat ditentukan secara unik dari '
                .'jurnal yang tercatat. Reklasifikasi kelebihan bayar diblokir sampai akun piutang '
                .'dapat dipastikan.'
            );
        }

        $coaKewajiban = $this->coaResolver->resolve($lembagaId);

        $hasil = $this->posting->posting(
            lembagaId: $lembagaId,
            tipe: CustomerCreditMutation::TIPE_TERIMA,
            arah: CustomerCreditMutation::ARAH_TAMBAH,
            nominal: $nominal,
            idempotencyKey: self::PREFIX_KUNCI.$bukti->id,
            sourceType: CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN,
            sourceId: (string) $bukti->id,
            barisJurnal: [
                [
                    'coa_id' => $coaPiutangId,
                    'debit' => $nominal,
                    'kredit' => Desimal::nol(),
                    'keterangan' => 'Piutang usaha — reclass kelebihan bayar',
                ],
                [
                    'coa_id' => $coaKewajiban->id,
                    'debit' => Desimal::nol(),
                    'kredit' => $nominal,
                    'keterangan' => 'Kewajiban kredit pelanggan — '.$coaKewajiban->nama,
                ],
            ],
            faskesId: $faskesId,
            invoiceId: (string) $invoice->id,
            userId: $userId,
            catatan: sprintf(
                'Reklasifikasi kelebihan bayar invoice %s menjadi kewajiban kredit pelanggan',
                (string) ($invoice->nomor_invoice ?? $invoice->id),
            ),
            tanggal: $tanggal,
        );

        Log::info('customer_credit.kelebihan_bayar_direklasifikasi', [
            'invoice_id' => $invoice->id,
            'bukti_id' => $bukti->id,
            'lembaga_id' => $lembagaId,
            'nominal' => $nominal,
            'mutasi_id' => $hasil['mutasi']->id,
            'jurnal_id' => $hasil['jurnal']->id ?? null,
            'dibuat' => $hasil['dibuat'],
        ]);

        return $hasil['mutasi'];
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    private function lembagaId(Invoice $invoice): ?string
    {
        $siklus = $invoice->relationLoaded('siklus') ? $invoice->siklus : $invoice->siklus()->first();
        $lembagaId = $siklus?->lembaga_id;

        return is_string($lembagaId) && $lembagaId !== '' ? $lembagaId : null;
    }

    private function jurnalAkrual(string $lembagaId, Invoice $invoice): ?JurnalUmum
    {
        return $this->jurnalRef->existingJurnal(
            AccrualJournalService::REF_PENDAPATAN_INVOICE,
            (string) $invoice->id,
            $lembagaId,
        );
    }

    private function jurnalPembalik(string $lembagaId, Invoice $invoice): ?JurnalUmum
    {
        return $this->jurnalRef->existingJurnal(
            AccrualJournalService::REF_PENDAPATAN_REVERSAL,
            (string) $invoice->id,
            $lembagaId,
        );
    }

    /**
     * Kredit piutang dari jurnal settlement milik satu bukti pembayaran.
     */
    private function kreditSettlementBukti(string $lembagaId, string $buktiId, string $coaPiutangId): string
    {
        $jurnal = $this->jurnalRef->existingJurnal(
            SettlementJournalService::REF_PIUTANG_SETTLEMENT,
            $buktiId,
            $lembagaId,
        );

        if (! $jurnal) {
            return Desimal::nol();
        }

        $total = Desimal::nol();

        foreach ($jurnal->details()->where('coa_id', $coaPiutangId)->get() as $baris) {
            $total = Desimal::tambah($total, Desimal::dari($baris->kredit, 'kredit piutang settlement'));
        }

        return $total;
    }

    /**
     * Kelebihan yang **sudah** direklasifikasi menjadi kewajiban untuk
     * invoice ini.
     */
    public function kelebihanSudahDireklasifikasi(string $lembagaId, Invoice $invoice): string
    {
        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('invoice_id', $invoice->id)
            ->where('tipe', CustomerCreditMutation::TIPE_TERIMA)
            ->where('source_type', CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN)
            ->get();

        $total = Desimal::nol();

        foreach ($mutasi as $m) {
            $total = Desimal::tambah($total, Desimal::dari($m->nominal, 'nominal reklasifikasi'));
        }

        return $total;
    }
}
