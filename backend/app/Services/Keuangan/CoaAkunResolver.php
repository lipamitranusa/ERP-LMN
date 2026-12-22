<?php

namespace App\Services\Keuangan;

use App\Models\Coa;
use App\Models\Invoice;
use App\Models\PembayaranHonor;
use App\Models\SiklusAkreditasi;
use Illuminate\Support\Facades\DB;

/**
 * Resolver akun (COA) yang melihat konteks transaksi.
 *
 * Master `Daftar Kode Akun LMN` memisahkan beberapa pos yang tadinya satu
 * akun generik:
 *
 *   - piutang & pendapatan survei dipisah per jenis faskes
 *     (puskesmas / klinik);
 *   - utang & beban honor dipisah per peran (surveior / rekomendator /
 *     verifikator / narasumber).
 *
 * Pos yang menyebut kode akun saja (mis. `309` Utang PPh 21) tetap
 * ditangani melalui `getCoaByKode()` — lookup terkunci per lembaga, dengan
 * fallback ke master bersama (`lembaga_id` NULL).
 */
class CoaAkunResolver
{
    /**
     * Lookup COA berdasarkan kode akuntansi.
     *
     * Prioritas: COA dengan `lembaga_id` yang cocok → COA master bersama
     * (`lembaga_id` NULL). COA milik lembaga lain tidak pernah dipakai.
     */
    public function getCoaByKode(string $kode, ?string $lembagaId): ?Coa
    {
        $q = Coa::withoutGlobalScope('lembaga')
            ->where('kode', $kode)
            ->where('is_aktif', true);

        if ($lembagaId) {
            $coa = (clone $q)->where('lembaga_id', $lembagaId)->first();
            if ($coa) {
                return $coa;
            }
        }

        return $q->whereNull('lembaga_id')->first();
    }

    /**
     * Akun piutang survei sesuai jenis faskes.
     */
    public function piutangSurvey(?string $namaJenisFaskes, ?string $lembagaId): ?Coa
    {
        return $this->getCoaByKode(MasterCoaDaftar::kodePiutangSurvey($namaJenisFaskes), $lembagaId);
    }

    /**
     * Akun pendapatan survei sesuai jenis faskes.
     */
    public function pendapatanSurvey(?string $namaJenisFaskes, ?string $lembagaId): ?Coa
    {
        return $this->getCoaByKode(MasterCoaDaftar::kodePendapatanSurvey($namaJenisFaskes), $lembagaId);
    }

    /**
     * Akun utang honor sesuai peran.
     */
    public function utangHonor(string $tipe, ?string $lembagaId): ?Coa
    {
        return $this->getCoaByKode(MasterCoaDaftar::kodeUtangHonor($tipe), $lembagaId);
    }

    /**
     * Akun beban honor sesuai peran.
     */
    public function bebanHonor(string $tipe, ?string $lembagaId): ?Coa
    {
        return $this->getCoaByKode(MasterCoaDaftar::kodeBebanHonor($tipe), $lembagaId);
    }

    /**
     * Nama jenis faskes dari siklus — penentu akun piutang/pendapatan survei.
     *
     * Relasi dimuat eksplisit: pemanggil sering bekerja dengan model yang
     * relasinya belum di-load, dan lazy loading dimatikan di environment
     * non-produksi.
     */
    public function jenisFaskesDariSiklus(?SiklusAkreditasi $siklus): ?string
    {
        if (! $siklus) {
            return null;
        }

        $faskes = $siklus->relationLoaded('faskes')
            ? $siklus->faskes
            : $siklus->faskes()->first();

        return $faskes?->jenisFaskes?->nama;
    }

    /**
     * Nama jenis faskes dari invoice.
     */
    public function jenisFaskesDariInvoice(?Invoice $invoice): ?string
    {
        if (! $invoice) {
            return null;
        }

        $siklus = $invoice->relationLoaded('siklus')
            ? $invoice->siklus
            : $invoice->siklus()->first();

        return $this->jenisFaskesDariSiklus($siklus);
    }

    /**
     * Peran honor dari sebuah pembayaran — diambil dari ledger entry yang
     * dibayarkan.
     *
     * Pembayaran yang menanggung lebih dari satu peran **tidak** menghasilkan
     * peran tunggal: pemanggil tidak boleh memaksa satu akun utang honor
     * untuk semua peri-peran itu. Nilai `null` memaksa pemanggil memakai
     * akun default dan melaporkannya.
     */
    public function tipeHonorDariPembayaran(PembayaranHonor $pembayaran): ?string
    {
        $bagi = $this->bagiHonorPerPeran($pembayaran);

        if (count($bagi) !== 1) {
            return null;
        }

        return (string) array_key_first($bagi);
    }

    /**
     * Nominal pembayaran honor per peran honor.
     *
     * @return array<string, float> tipe ledger entry → nominal dibayar
     */
    public function bagiHonorPerPeran(PembayaranHonor $pembayaran): array
    {
        $rows = DB::table('pembayaran_honor_detail')
            ->join('ledger_entries', 'ledger_entries.id', '=', 'pembayaran_honor_detail.ledger_entry_id')
            ->where('pembayaran_honor_detail.pembayaran_honor_id', $pembayaran->id)
            ->whereNotNull('ledger_entries.tipe')
            ->groupBy('ledger_entries.tipe')
            ->selectRaw('ledger_entries.tipe as tipe, SUM(pembayaran_honor_detail.nominal_dibayar) as nominal')
            ->get();

        $bagi = [];

        foreach ($rows as $row) {
            $bagi[(string) $row->tipe] = (float) $row->nominal;
        }

        return $bagi;
    }
}
