<?php

namespace App\Exceptions;

/**
 * Dua versi aturan pajak dengan rentang tanggal berlaku yang saling
 * tumpang tindih untuk kombinasi tenant + jenis pajak + kategori yang sama.
 *
 * Aturan yang tumpang tindih membuat "aturan mana yang berlaku pada
 * tanggal X" ambigu, sehingga hasil pajak bisa berubah hanya karena
 * urutan pembacaan basis data. Keduanya ditolak saat pendaftaran.
 */
class TaxRuleOverlapException extends TaxEngineException
{
    /**
     * @param  array<int, string>  $rentangTumpangTindih
     */
    public static function tumpangTindih(
        string $tenantId,
        string $jenisPajak,
        string $kategoriPajak,
        string $ruleId,
        string $ruleIdLain,
        array $rentangTumpangTindih,
    ): self {
        return new self(sprintf(
            'Aturan %s dan aturan %s tumpang tindih pada periode %s untuk tenant %s, pajak %s/%s. '
            .'Versi aturan untuk satu periode tidak boleh tumpang tindih.',
            $ruleId,
            $ruleIdLain,
            implode(', ', $rentangTumpangTindih),
            $tenantId,
            $jenisPajak,
            $kategoriPajak,
        ));
    }
}
