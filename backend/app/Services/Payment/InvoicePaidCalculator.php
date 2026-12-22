<?php

namespace App\Services\Payment;

use App\Models\BuktiPembayaran;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Services\AuditService;
use App\Services\Keuangan\Desimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FR-2.5: Invoice marked Paid only when accumulated accepted payments
 * reach full total_tagihan. AC-5: partial payment MUST NOT mark Paid.
 *
 * Called every time a BuktiPembayaran transitions to "diterima".
 */
class InvoicePaidCalculator
{
    public function __construct(private AuditService $audit) {}

    /**
     * Recalculate the invoice status and create a Ledger Entry if it
     * just became fully paid. Returns the resulting status.
     *
     * ## Penyelesaian = kas + alokasi kredit pelanggan
     *
     * Status invoice mencerminkan **penyelesaian piutang yang sebenarnya**:
     * kas yang sudah diterima ditambah alokasi kredit pelanggan yang sudah
     * diterapkan ke invoice tersebut. Alokasi kredit sudah mengurangi
     * piutang invoice di buku besar, jadi piutang yang tertutup tanpa kas
     * baru tetap berarti invoice sudah lunas.
     *
     * Pemisahan kas vs kredit **dipertahankan**: entri `piutang_lunas`
     * (penanda pemasukan kas) hanya memuat bagian kas. Alokasi kredit tidak
     * pernah dihitung sebagai penerimaan kas, sehingga tidak ada pengakuan
     * kas tambahan yang tidak terjadi.
     */
    public function recalculate(Invoice $invoice): string
    {
        return DB::transaction(function () use ($invoice) {
            $invoice->refresh();

            $settlement = $invoice->settlementRingkasan();

            $totalDiterima = (float) $settlement['kas'];
            $totalPenyelesaian = (float) $settlement['total'];
            $totalKredit = (float) $settlement['kredit'];
            $totalTagihan = (float) $settlement['tagihan'];

            $previousStatus = $invoice->status;

            // Invoice yang sudah superseded tidak boleh dipulihkan menjadi
            // aktif. Pengakuan pendapatannya sudah dibalik saat supersede,
            // jadi status 'lunas'/'sebagian' di sini akan membuat buku besar
            // dan subledger piutang tidak sinkron dengan status invoice.
            // Bukti pembayaran yang masuk belakangan tetap tercatat pada
            // invoice-nya — yang tidak boleh terjadi adalah status invoice
            // dipulihkan.
            if ($previousStatus === Invoice::STATUS_SUPERSEDED) {
                Log::info('invoice.superseded_tidak_dipulihkan', [
                    'invoice_id' => $invoice->id,
                    'total_diterima' => $totalDiterima,
                    'total_penyelesaian' => $totalPenyelesaian,
                    'total_tagihan' => $totalTagihan,
                ]);

                return $previousStatus;
            }

            if ($this->terpenuhi($settlement['total'], $settlement['tagihan']) && $totalTagihan > 0) {
                $invoice->status = Invoice::STATUS_LUNAS;
                $invoice->tanggal_lunas = $invoice->tanggal_lunas ?? now();
            } elseif ($totalPenyelesaian > 0) {
                $invoice->status = Invoice::STATUS_SEBAGIAN;
            } else {
                $invoice->status = Invoice::STATUS_BELUM_BAYAR;
            }

            $invoice->save();

            if ($invoice->status === Invoice::STATUS_LUNAS && $previousStatus !== Invoice::STATUS_LUNAS) {
                // Entri `piutang_lunas` adalah penanda **pemasukan kas**.
                // Invoice yang dilunasi sepenuhnya dengan kredit pelanggan
                // tidak punya kas masuk, jadi entri ini tidak boleh dibuat —
                // kalau dibuat, pemasukan pada rekonsiliasi akan bertambah
                // tanpa ada uang yang masuk.
                if ($totalDiterima > 0) {
                    $this->createPiutangLunasEntry($invoice, $totalDiterima);
                }

                $this->audit->log('invoice.paid', 'invoice', $invoice->id, [
                    'nomor_invoice' => $invoice->nomor_invoice,
                    'total_tagihan' => $totalTagihan,
                    'total_diterima' => $totalDiterima,
                    'total_kredit_dialokasikan' => $totalKredit,
                    'total_penyelesaian' => $totalPenyelesaian,
                ]);
                Log::info('invoice.lunas', [
                    'invoice_id' => $invoice->id,
                    'total_diterima' => $totalDiterima,
                    'total_kredit_dialokasikan' => $totalKredit,
                ]);

                $this->syncSiklusStatus($invoice, Invoice::STATUS_LUNAS);
            } elseif ($invoice->status !== $previousStatus) {
                // Pembayaran mundur (bukti ditolak/dibatalkan) → status siklus
                // kembali ke tahap menunggu pembayaran.
                $this->revertSiklusStatus($invoice);
            }

            return $invoice->status;
        });
    }

    /**
     * Apakah penyelesaian sudah menutup tagihan — dibandingkan **tepat**.
     */
    private function terpenuhi(string $penyelesaian, string $tagihan): bool
    {
        return Desimal::lebihBesar($penyelesaian, $tagihan)
            || Desimal::samaDengan($penyelesaian, $tagihan);
    }

    /**
     * Sinkronkan status siklus dengan status pembayaran invoice.
     *
     * - Siklus masih di tahap pembayaran (tahapan < 5) → naik ke tahap 5
     *   (siap survei) dengan status 'aktif'.
     * - Siklus sudah lanjut ke tahap berikutnya tapi status-nya masih
     *   'menunggu_pembayaran' → samakan dengan status invoice ('lunas'),
     *   supaya daftar pendaftaran tidak menampilkan status pembayaran basi.
     */
    private function syncSiklusStatus(Invoice $invoice, string $statusInvoice): void
    {
        $siklus = $invoice->relationLoaded('siklus')
            ? $invoice->siklus
            : $invoice->siklus()->withoutGlobalScope('lembaga')->first();

        if (! $siklus) {
            return;
        }

        $update = [];
        if ((int) $siklus->tahapan < 5) {
            $update = ['tahapan' => 5, 'status' => 'aktif'];
        } elseif ($siklus->status === 'menunggu_pembayaran') {
            $update = ['status' => $statusInvoice];
        }

        if (! $update) {
            return;
        }

        $siklus->forceFill($update)->save();
        Log::info('siklus.promoted', [
            'siklus_id' => $siklus->id,
            'from_tahapan' => $siklus->getOriginal('tahapan'),
            'to_tahapan' => $siklus->tahapan,
            'status' => $siklus->status,
            'reason' => 'invoice_'.$statusInvoice,
        ]);
    }

    private function revertSiklusStatus(Invoice $invoice): void
    {
        $siklus = $invoice->relationLoaded('siklus')
            ? $invoice->siklus
            : $invoice->siklus()->withoutGlobalScope('lembaga')->first();

        if (! $siklus || $siklus->status !== 'lunas') {
            return;
        }

        $siklus->forceFill(['status' => 'menunggu_pembayaran'])->save();
        Log::info('siklus.status_reverted', [
            'siklus_id' => $siklus->id,
            'invoice_id' => $invoice->id,
            'reason' => 'invoice_not_lunas',
        ]);
    }

    /**
     * Entri subledger piutang lunas.
     *
     * Idempotent: satu invoice hanya boleh punya satu entri piutang_lunas.
     * Tanpa penjaga ini, bukti pembayaran yang ditolak lalu diterima ulang
     * membuat invoice berstatus 'lunas' untuk kedua kalinya dan entri
     * piutang_lunas kedua — yang membuat rekonsiliasi pemasukan dobel.
     */
    private function createPiutangLunasEntry(Invoice $invoice, float $amount): LedgerEntry
    {
        $sudahAda = LedgerEntry::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_PIUTANG_LUNAS)
            ->first();

        if ($sudahAda) {
            Log::info('invoice.piutang_lunas_sudah_ada', [
                'invoice_id' => $invoice->id,
                'entry_id' => $sudahAda->id,
            ]);

            return $sudahAda;
        }

        return LedgerEntry::create([
            'siklus_id' => $invoice->siklus_id,
            'invoice_id' => $invoice->id,
            'tipe' => LedgerEntry::TIPE_PIUTANG_LUNAS,
            'nominal_bruto' => $amount,
            'potongan_ppn' => 0,
            'potongan_pph' => 0,
            'nominal_neto' => $amount,
            'created_at' => now(),
        ]);
    }
}
