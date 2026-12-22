<?php

namespace App\Services\Keuangan;

use App\Models\JurnalUmum;

/**
 * Pencarian jurnal umum berdasarkan pasangan `ref_type` + `ref_id`.
 *
 * Lookup ini dipisah dari `SettlementJournalService` karena dipakai oleh
 * layanan yang **tidak boleh** bergantung pada layanan settlement:
 *
 *   - `InvoiceArService` menghitung saldo piutang dari jurnal yang
 *     terposting;
 *   - `OverpaymentService` memeriksa kelebihan bayar pada invoice yang
 *     settlement-nya baru saja diposting.
 *
 * `SettlementJournalService` sendiri bergantung pada `InvoiceArService`,
 * jadi bila pencarian jurnal tetap menempel di sana, kedua layanan itu
 * saling membentuk lingkaran ketergantungan yang tidak bisa diselesaikan
 * container.
 *
 * Idempotensi settlement memakai pasangan `ref_type` + `ref_id` yang sama,
 * jadi hasil lookup di kedua tempat selalu konsisten.
 */
class JurnalRefService
{
    /**
     * Lookup jurnal yang sudah ada untuk ref tertentu.
     *
     * @param  string|null  $lembagaId  tenant pemilik jurnal. Null berarti
     *                                  pakai session — pemanggil yang tahu
     *                                  tenant-nya wajib menymentionkan
     *                                  secara eksplisit.
     * @param  bool  $lock  ambil kunci baris (SELECT ... FOR UPDATE).
     *
     * Kunci diperlukan setelah pelanggaran unique key: pada MySQL
     * repeatable-read, pembacaan biasa di dalam transaksi masih melihat
     * snapshot lama, sehingga jurnal yang baru saja di-commit proses lain
     * tidak terlihat dan penanganan balapan gagal. Pembacaan berkunci
     * selalu melihat versi terbaru yang sudah di-commit.
     */
    public function existingJurnal(string $refType, string $refId, ?string $lembagaId = null, bool $lock = false): ?JurnalUmum
    {
        $lembagaId = $lembagaId ?: session('lembaga_id');

        $q = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', $refType)
            ->where('ref_id', $refId);

        if ($lembagaId) {
            // Jurnal milik lembaga lain bukan milik proses ini — journal
            // yang belum ter-scope (lembaga_id NULL) tetap ikut supaya
            // idempotensi tidak bocor ke tenant lain.
            $q->where(function ($w) use ($lembagaId) {
                $w->where('lembaga_id', $lembagaId)->orWhereNull('lembaga_id');
            });
        }

        if ($lock) {
            $q->lockForUpdate();
        }

        return $q->first();
    }
}
