<?php

namespace App\Exceptions;

/**
 * Aturan pajak yang akan dipakai tidak berada pada status yang
 * mengizinkan perhitungan (`active`).
 *
 * Status `draft`, `verified`, dan `retired` **tidak** boleh menghasilkan
 * angka pajak. `verified` berarti bukti sudah ada tetapi aktivasi belum
 * diotorisasi; `draft` berarti masih usulan.
 */
class TaxRuleNotActiveException extends TaxEngineException
{
    public static function status(string $ruleId, string $status): self
    {
        return new self(sprintf(
            'Aturan pajak %s berstatus "%s". Hanya aturan berstatus "active" yang boleh dipakai menghitung pajak.',
            $ruleId,
            $status,
        ));
    }
}
