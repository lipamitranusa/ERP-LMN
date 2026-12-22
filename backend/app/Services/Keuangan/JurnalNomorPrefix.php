<?php

namespace App\Services\Keuangan;

use App\Models\KategoriJurnal;

/**
 * Registry prefix nomor jurnal (Batch B).
 *
 * Registry ini adalah satu-satunya sumber kebenaran prefix yang sah.
 * Prefix hanya boleh dipilih lewat pemetaan `kategori_jenis` → prefix;
 * client tidak boleh mengirim prefix bebas ke generator.
 *
 * Pemetaan mempertahankan semantik transaksi yang sudah berjalan:
 * kas masuk, kas keluar, kas keluar non-kas, dan jurnal umum tetap
 * memakai prefix yang sama seperti sebelum Batch B. Prefix kandidat
 * JP/JR/JT sengaja TIDAK diadopsi karena memindahkannya akan mengubah
 * klasifikasi akuntansi transaksi yang sudah ada (lihat
 * QA/JOURNAL_NUMBERING_ARCHITECTURE.md §4).
 */
final class JurnalNomorPrefix
{
    public const JU = 'JU';

    public const BKM = 'BKM';

    public const BKK = 'BKK';

    public const KKM = 'KKM';

    public const KKK = 'KKK';

    public const JU_PM = 'JU-PM';

    public const JU_PK = 'JU-PK';

    /**
     * Pemetaan kategori jurnal → prefix nomor.
     *
     * @var array<string, string>
     */
    private const DARI_JENIS = [
        KategoriJurnal::JENIS_PEMASUKAN => self::JU_PM,
        KategoriJurnal::JENIS_PENGELUARAN => self::JU_PK,
        KategoriJurnal::JENIS_BKM => self::BKM,
        KategoriJurnal::JENIS_BKK => self::BKK,
        KategoriJurnal::JENIS_KKM => self::KKM,
        KategoriJurnal::JENIS_KKK => self::KKK,
        KategoriJurnal::JENIS_ADJUSTMENT => self::JU,
    ];

    /**
     * Prefix yang dipakai bila kategori tidak dikenali (jurnal umum).
     */
    public const DEFAULT = self::JU;

    /**
     * Prefix untuk `kategori_jenis` tertentu.
     */
    public static function dariJenis(?string $jenis): string
    {
        return self::DARI_JENIS[$jenis] ?? self::DEFAULT;
    }

    /**
     * Seluruh prefix yang sah.
     *
     * @return list<string>
     */
    public static function semua(): array
    {
        return array_values(self::DARI_JENIS);
    }

    /**
     * Normalisasi input prefix (huruf besar, tanpa spasi tepi).
     */
    public static function normalisasi(string $prefix): string
    {
        return strtoupper(trim($prefix));
    }

    /**
     * Apakah prefix merupakan prefix yang sah.
     */
    public static function valid(string $prefix): bool
    {
        return in_array(self::normalisasi($prefix), self::semua(), true);
    }
}
