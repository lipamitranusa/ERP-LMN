<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditException;
use App\Models\BuktiPembayaran;
use App\Models\CustomerCreditMutation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saldo piutang dan pendapatan sebuah invoice, dihitung dari jurnal yang
 * benar-benar terposting.
 *
 * Angka tagihan (`invoice.total_tagihan`), jumlah diterima
 * (`invoice.totalDiterima()`), dan status `lunas` **tidak** dipakai sebagai
 * sumber kebenaran. Ketiganya berasal dari data operasional yang bisa
 * berbeda dari buku besar — misalnya invoice yang pembayarannya sudah
 * diterima tapi jurnalnya belum pernah terbit.
 *
 * Jurnal yang menyentuh piutang sebuah invoice:
 *
 *   1. Akrual pendapatan      (`akrual_pendapatan_invoice`)
 *   2. Pembalikan akrual      (`akrual_pendapatan_reversal`)
 *   3. Settlement kas         (`settlement_piutang`, per bukti pembayaran)
 *   4. Mutasi customer credit  (`customer_credit_mutation`, per mutasi invoice)
 *
 * Semua perhitungan memakai BCMath lewat `Desimal` — tidak ada `float`.
 */
class InvoiceArService
{
    public function __construct(
        private JurnalRefService $journals,
    ) {}

    /**
     * Invoice pada satu tenant.
     *
     * Invoice milik tenant lain **tidak boleh** Existence-nya bocor lewat
     * pesan error — karena itu hasilnya exception generik, sama seperti
     * invoice yang memang tidak ada.
     *
     * @throws CustomerCreditException
     */
    public function ambilInvoiceTenant(string $lembagaId, string $invoiceId): Invoice
    {
        $invoice = Invoice::withoutGlobalScope('lembaga')
            ->whereKey($invoiceId)
            ->first();

        // `siklus_akreditasi` punya scope global `lembaga` yang membaca
        // session. Ownership tenant dibaca langsung dari tabel supaya
        // penentuannya tidak bergantung pada session — supaya invoice yang
        // diminta tenant A tidak pernah terlihat bocor ke tenant lain
        // hanya karena session sedang berisi lemma lain.
        $lembagaInvoice = $invoice
            ? DB::table('siklus_akreditasi')->where('id', $invoice->siklus_id)->value('lembaga_id')
            : null;

        if (! $invoice || (string) $lembagaInvoice !== (string) $lembagaId) {
            throw new CustomerCreditException(
                'Invoice tidak ditemukan pada tenant yang diminta.'
            );
        }

        return $invoice;
    }

    /**
     * Jurnal **dasar** invoice: akrual, pembalikan, dan settlement.
     *
     * Tanpa jurnal customer credit. Pemakai jalur pembatalan butuh himpunan
     * ini: kalau jurnal customer credit ikut dihitung, reklasifikasi kedua
     * atas invoice yang sama akan melihat saldo piutang sudah nol dan
     * menyimpulkan tidak ada dana yang layak direklasifikasi — padahal
     * reklasifikasi pertama justru yang membuat saldo itu nol.
     *
     * @return Collection<int, JurnalUmum>
     */
    public function jurnalDasar(string $lembagaId, Invoice $invoice): Collection
    {
        $jurnal = collect();

        $akrual = $this->journals->existingJurnal(
            AccrualJournalService::REF_PENDAPATAN_INVOICE,
            (string) $invoice->id,
            $lembagaId,
        );

        if ($akrual) {
            $jurnal->push($akrual);
        }

        $pembalik = $this->journals->existingJurnal(
            AccrualJournalService::REF_PENDAPATAN_REVERSAL,
            (string) $invoice->id,
            $lembagaId,
        );

        if ($pembalik) {
            $jurnal->push($pembalik);
        }

        foreach ($this->jurnalSettlement($lembagaId, $invoice) as $j) {
            $jurnal->push($j);
        }

        return $jurnal->unique('id')->values();
    }

    /**
     * Semua jurnal yang menyentuh piutang sebuah invoice, termasuk mutasi
     * customer credit yang merujuk invoice tersebut.
     *
     * Dipakai untuk menghitung sisa piutang yang masih harus dilunasi:
     * alokasi kredit sebelumnya **sudah** mengurangi piutang invoice, jadi
     * ikut dihitung.
     *
     * @return Collection<int, JurnalUmum>
     */
    public function jurnal(string $lembagaId, Invoice $invoice): Collection
    {
        $jurnal = $this->jurnalDasar($lembagaId, $invoice);

        foreach ($this->jurnalCustomerCredit($lembagaId, $invoice) as $j) {
            $jurnal->push($j);
        }

        return $jurnal->unique('id')->values();
    }

    /**
     * Akun piutang yang dipakai invoice ini.
     *
     * Diturunkan dari jurnal yang benar-benar terposting: sisi debit jurnal
     * akrual dan sisi kredit jurnal settlement. Kalau keduanya menunjuk akun
     * yang sama, itu akun piutangnya. Kalau tidak dapat dipastikan secara
     * unik, dikembalikan `null` — pemanggil wajib memblokir, bukan menebak.
     */
    public function coaPiutangId(string $lembagaId, Invoice $invoice): ?string
    {
        $akrual = $this->journals->existingJurnal(
            AccrualJournalService::REF_PENDAPATAN_INVOICE,
            (string) $invoice->id,
            $lembagaId,
        );

        $settlement = $this->jurnalSettlement($lembagaId, $invoice);

        $kandidatDebit = $akrual
            ? $akrual->details()->get()
                ->filter(fn ($d) => Desimal::lebihBesar(Desimal::dari($d->debit), Desimal::nol()))
                ->pluck('coa_id')->unique()->values()
            : collect();

        $kandidatKredit = $settlement->flatMap(fn (JurnalUmum $j) => $j->details()->get())
            ->filter(fn ($d) => Desimal::lebihBesar(Desimal::dari($d->kredit), Desimal::nol()))
            ->pluck('coa_id')->unique()->values();

        $cocok = $kandidatDebit->intersect($kandidatKredit);

        if ($cocok->count() === 1) {
            return (string) $cocok->first();
        }

        if ($kandidatKredit->count() === 1 && $kandidatDebit->isEmpty()) {
            return (string) $kandidatKredit->first();
        }

        if ($kandidatDebit->count() === 1 && $kandidatKredit->isEmpty()) {
            return (string) $kandidatDebit->first();
        }

        // Akun piutang tidak dapat dipastikan secara unik — pemanggil
        // wajib memblokir, bukan menebak.
        return null;
    }

    /**
     * Saldo piutang invoice pada akun piutangnya — debit positif, kredit
     * negatif. Termasuk jurnal customer credit.
     */
    public function saldoPiutang(string $lembagaId, Invoice $invoice, ?string $coaPiutangId = null): string
    {
        return $this->hitungSaldoPiutang(
            $this->jurnal($lembagaId, $invoice),
            $coaPiutangId ?? $this->coaPiutangId($lembagaId, $invoice),
        );
    }

    /**
     * Saldo piutang invoice **tanpa** jurnal customer credit.
     *
     * Dipakai jalur pembatalan untuk menentukan dana pelanggan yang layak
     * direklasifikasi.
     */
    public function saldoPiutangDasar(string $lembagaId, Invoice $invoice, ?string $coaPiutangId = null): string
    {
        return $this->hitungSaldoPiutang(
            $this->jurnalDasar($lembagaId, $invoice),
            $coaPiutangId ?? $this->coaPiutangId($lembagaId, $invoice),
        );
    }

    /**
     * @param  Collection<int, JurnalUmum>  $jurnal
     */
    private function hitungSaldoPiutang(Collection $jurnal, ?string $coaPiutangId): string
    {
        if ($coaPiutangId === null) {
            return Desimal::nol();
        }

        $saldo = Desimal::nol();

        foreach ($jurnal as $j) {
            foreach ($j->details()->where('coa_id', $coaPiutangId)->get() as $d) {
                $saldo = Desimal::tambah($saldo, Desimal::dari($d->debit, 'debit piutang'));
                $saldo = Desimal::kurang($saldo, Desimal::dari($d->kredit, 'kredit piutang'));
            }
        }

        return $saldo;
    }

    /**
     * Saldo pendapatan yang diakui untuk invoice ini — kredit positif.
     */
    public function saldoPendapatan(string $lembagaId, Invoice $invoice): string
    {
        $coaPendapatanId = $this->coaPendapatanId($lembagaId, $invoice);

        if ($coaPendapatanId === null) {
            return Desimal::nol();
        }

        $saldo = Desimal::nol();

        foreach ($this->jurnalDasar($lembagaId, $invoice) as $j) {
            foreach ($j->details()->where('coa_id', $coaPendapatanId)->get() as $d) {
                $saldo = Desimal::tambah($saldo, Desimal::dari($d->kredit, 'kredit pendapatan'));
                $saldo = Desimal::kurang($saldo, Desimal::dari($d->debit, 'debit pendapatan'));
            }
        }

        return $saldo;
    }

    /**
     * Akun pendapatan yang dipakai invoice ini.
     */
    public function coaPendapatanId(string $lembagaId, Invoice $invoice): ?string
    {
        $akrual = $this->journals->existingJurnal(
            AccrualJournalService::REF_PENDAPATAN_INVOICE,
            (string) $invoice->id,
            $lembagaId,
        );

        if (! $akrual) {
            return null;
        }

        $kandidat = $akrual->details()->get()
            ->filter(fn ($d) => Desimal::lebihBesar(Desimal::dari($d->kredit), Desimal::nol()))
            ->pluck('coa_id')->unique()->values();

        return $kandidat->count() === 1 ? (string) $kandidat->first() : null;
    }

    /**
     * Tanggal penerimaan dana terakhir yang benar-benar terposting.
     *
     * Dipakai untuk memastikan kewajiban kredit pelanggan tidak pernah
     * dicatat **sebelum** uangnya benar-benar masuk.
     */
    public function tanggalPenerimaanDana(string $lembagaId, Invoice $invoice): ?Carbon
    {
        $tanggal = null;

        foreach ($this->jurnalSettlement($lembagaId, $invoice) as $j) {
            $t = Carbon::parse($j->tanggal);

            if ($tanggal === null || $t->gt($tanggal)) {
                $tanggal = $t;
            }
        }

        return $tanggal;
    }

    /**
     * Jurnal settlement untuk bukti pembayaran invoice ini.
     *
     * @return Collection<int, JurnalUmum>
     */
    private function jurnalSettlement(string $lembagaId, Invoice $invoice): Collection
    {
        $buktiIds = BuktiPembayaran::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->pluck('id');

        $jurnal = collect();

        foreach ($buktiIds as $buktiId) {
            $j = $this->journals->existingJurnal(
                SettlementJournalService::REF_PIUTANG_SETTLEMENT,
                (string) $buktiId,
                $lembagaId,
            );

            if ($j) {
                $jurnal->push($j);
            }
        }

        return $jurnal;
    }

    /**
     * Jurnal mutasi customer credit yang merujuk invoice ini.
     *
     * @return Collection<int, JurnalUmum>
     */
    private function jurnalCustomerCredit(string $lembagaId, Invoice $invoice): Collection
    {
        $mutasiIds = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('invoice_id', $invoice->id)
            ->pluck('id');

        $jurnal = collect();

        foreach ($mutasiIds as $mutasiId) {
            $j = $this->journals->existingJurnal(
                CustomerCreditPostingService::REF_TYPE_JURNAL,
                (string) $mutasiId,
                $lembagaId,
            );

            if ($j) {
                $jurnal->push($j);
            }
        }

        return $jurnal;
    }
}
