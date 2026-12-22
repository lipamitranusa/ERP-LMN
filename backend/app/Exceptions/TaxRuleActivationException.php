<?php

namespace App\Exceptions;

/**
 * Aktivasi aturan pajak ditolak karena prasyaratnya belum terpenuhi.
 *
 * Aktivasi mensyaratkan, minimal:
 *
 *   - aturan sudah berstatus `verified` (bukti sudah diinspeksi);
 *   - `evidenceReference` terisi (ada sumber yang bisa ditelusuri);
 *   - `authorizedBy` dan `authorizedAt` terisi (ada otorisasi atas nama);
 *   - rentang tanggal berlaku tidak tumpang tindih dengan versi lain.
 */
class TaxRuleActivationException extends TaxEngineException
{
    public static function alasan(string $ruleId, string $alasan): self
    {
        return new self(sprintf('Aktivasi aturan pajak %s ditolak: %s', $ruleId, $alasan));
    }
}
