<?php

namespace App\Exceptions;

/**
 * Aturan pajak yang dibutuhkan tidak ditemukan untuk tenant, jenis, dan
 * kategori yang diminta pada tanggal ekonomi tertentu.
 *
 * Penting: tidak ada fallback global. Aturan milik tenant lain, atau
 * aturan tanpa tanggal berlaku, **tidak** boleh dipakai sebagai pengganti.
 */
class TaxRuleNotFoundException extends TaxEngineException
{
    public static function untuk(
        string $tenantId,
        string $jenisPajak,
        string $kategoriPajak,
        string $tanggal,
    ): self {
        return new self(sprintf(
            'Tidak ada aturan pajak %s/%s yang berlaku untuk tenant %s pada %s. '
            .'Mesin pajak tidak memakai fallback global.',
            $jenisPajak,
            $kategoriPajak,
            $tenantId,
            $tanggal,
        ));
    }

    public static function tidakAktif(
        string $tenantId,
        string $jenisPajak,
        string $kategoriPajak,
        string $tanggal,
    ): self {
        return new self(sprintf(
            'Aturan pajak %s/%s untuk tenant %s memang ada, tetapi tidak berstatus aktif pada %s. '
            .'Aturan draft, terverifikasi, atau sudah ditarik tidak boleh dipakai untuk menghitung pajak.',
            $jenisPajak,
            $kategoriPajak,
            $tenantId,
            $tanggal,
        ));
    }
}
