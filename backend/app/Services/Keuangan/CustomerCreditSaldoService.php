<?php

namespace App\Services\Keuangan;

use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;

/**
 * Saldo kewajiban kredit pelanggan — posted / reserved / available.
 *
 * ```
 *   posted    = jumlah mutasi bertanda yang sudah diposting
 *   reserved  = jumlah reservasi berstatus `disetujui` (Opsi A)
 *   available = posted − reserved
 * ```
 *
 * `menunggu` tidak menahan dana, jadi tidak masuk `reserved`.
 * `dieksekusi` sudah menjadi mutasi, jadi tidak lagi menjadi penahan.
 *
 * Saldo negatif adalah **pelanggaran invarian** — nilai ini dilaporkan apa
 * adanya, tidak dijepitkan menjadi nol.
 */
class CustomerCreditSaldoService
{
    /**
     * @return array{posted: string, reserved: string, available: string}
     */
    public function saldo(string $lembagaId, string $customerCreditId): array
    {
        $posted = Desimal::nol();

        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('customer_credit_id', $customerCreditId)
            ->get();

        foreach ($mutasi as $m) {
            $posted = Desimal::tambah($posted, $m->nominalBertanda());
        }

        $reserved = Desimal::nol();

        $reservasi = CustomerCreditReservation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('customer_credit_id', $customerCreditId)
            ->where('status', CustomerCreditReservation::STATUS_DISETUJUI)
            ->get();

        foreach ($reservasi as $r) {
            $reserved = Desimal::tambah($reserved, (string) $r->nominal);
        }

        return [
            'posted' => $posted,
            'reserved' => $reserved,
            'available' => Desimal::kurang($posted, $reserved),
        ];
    }
}
