<?php

namespace App\Services\Keuangan;

use App\Models\HutangPajak;
use Illuminate\Support\Facades\DB;

/**
 * TaxProvenanceResolver — menentukan tenant dan sumber kewajiban pajak
 * dari bukti yang benar-benar ada, bukan dari tebakan.
 *
 * Aturan yang ditegakkan:
 *
 *   1. **Sumber eksplisit menang.** Kolom `lembaga_id` yang diisi kode
 *      adalah bukti ownership.
 *   2. **Baris legacy boleh dibaca** lewat relasi yang sudah terbukti:
 *      penanda akrual pada `catatan` → `ledger_entries` → `siklus`, atau
 *      rantai `pembayaran_honor` → detail → `ledger_entries` → `siklus`.
 *   3. **Konflik fail-closed.** Bila dua sumber menunjuk tenant berbeda,
 *      baris tidak diatribusikan ke siapa pun — bukan ke salah satunya.
 *   4. **Tidak ada fallback ke session maupun ke akun aktor.** Identitas
 *      aktor bukan bukti kepemilikan tenant.
 */
class TaxProvenanceResolver
{
    /**
     * @return array{tenant_id: ?string, sumber: string, konflik: bool, ledger_entry_id: ?string}
     */
    public function resolve(string $hutangId): array
    {
        $row = DB::table('hutang_pajak')->where('id', $hutangId)->first();

        if (! $row) {
            return [
                'tenant_id' => null,
                'sumber' => HutangPajak::SUMBER_TANPA_PROVENANCE,
                'konflik' => false,
                'ledger_entry_id' => null,
            ];
        }

        $entryId = $row->ledger_entry_id !== null && $row->ledger_entry_id !== ''
            ? (string) $row->ledger_entry_id
            : HutangPajak::ledgerEntryIdDariCatatan($row->catatan ?? null);

        $tenantAkrual = $this->tenantDariLedgerEntry($entryId);
        $tenantPembayaran = $this->tenantDariPembayaran(
            $row->pembayaran_honor_id !== null ? (string) $row->pembayaran_honor_id : null
        );

        $eksplisit = $row->lembaga_id !== null && $row->lembaga_id !== ''
            ? (string) $row->lembaga_id
            : null;

        $konflik = $this->adaKonflik($eksplisit, $tenantAkrual, $tenantPembayaran);

        $tenant = match (true) {
            $konflik => null,
            $eksplisit !== null => $eksplisit,
            $tenantAkrual !== null => $tenantAkrual,
            default => $tenantPembayaran,
        };

        return [
            'tenant_id' => $tenant,
            'sumber' => $this->klasifikasiSumber($row, $entryId),
            'konflik' => $konflik,
            'ledger_entry_id' => $entryId,
        ];
    }

    /**
     * Tenant pemilik sebuah ledger entry (entry → siklus → lembaga).
     */
    public function tenantDariLedgerEntry(?string $ledgerEntryId): ?string
    {
        if (! $ledgerEntryId) {
            return null;
        }

        $tenant = DB::table('ledger_entries')
            ->join('siklus_akreditasi', 'siklus_akreditasi.id', '=', 'ledger_entries.siklus_id')
            ->where('ledger_entries.id', $ledgerEntryId)
            ->value('siklus_akreditasi.lembaga_id');

        return $tenant !== null ? (string) $tenant : null;
    }

    /**
     * Tenant pemilik sebuah siklus akreditasi.
     */
    public function tenantDariSiklus(?string $siklusId): ?string
    {
        if (! $siklusId) {
            return null;
        }

        $tenant = DB::table('siklus_akreditasi')
            ->where('id', $siklusId)
            ->value('lembaga_id');

        return $tenant !== null ? (string) $tenant : null;
    }

    /**
     * Tenant pemilik sebuah pembayaran honor (detail → ledger entry → siklus).
     */
    public function tenantDariPembayaran(?string $pembayaranId): ?string
    {
        if (! $pembayaranId) {
            return null;
        }

        $tenant = DB::table('pembayaran_honor_detail')
            ->join('ledger_entries', 'ledger_entries.id', '=', 'pembayaran_honor_detail.ledger_entry_id')
            ->join('siklus_akreditasi', 'siklus_akreditasi.id', '=', 'ledger_entries.siklus_id')
            ->where('pembayaran_honor_detail.pembayaran_honor_id', $pembayaranId)
            ->value('siklus_akreditasi.lembaga_id');

        return $tenant !== null ? (string) $tenant : null;
    }

    /**
     * Konflik terjadi ketika dua sumber yang sama-sama sah menunjuk
     * tenant yang berbeda.
     *
     * @param  array<int, ?string>  $sumber
     */
    private function adaKonflik(?string ...$sumber): bool
    {
        $ada = array_values(array_filter($sumber, fn ($s) => $s !== null && $s !== ''));

        return count(array_unique($ada)) > 1;
    }

    /**
     * Klasifikasi sumber kewajiban tanpa menebak.
     */
    private function klasifikasiSumber(mixed $row, ?string $entryId): string
    {
        if (! empty($row->source_type)) {
            return (string) $row->source_type;
        }

        if ($entryId !== null) {
            return HutangPajak::SUMBER_AKRUAL;
        }

        if (! empty($row->pembayaran_honor_id)) {
            return HutangPajak::SUMBER_PEMBAYARAN;
        }

        return HutangPajak::SUMBER_TANPA_PROVENANCE;
    }
}
