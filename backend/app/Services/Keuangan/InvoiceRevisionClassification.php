<?php

namespace App\Services\Keuangan;

/**
 * Klasifikasi revisi invoice.
 *
 * ADR-19 membedakan tiga jenis revisi, dan tiap jenis punya perlakuan
 * keuangan yang **berbeda**:
 *
 * | Klasifikasi | Arti | Perlakuan keuangan | Status |
 * |---|---|---|---|
 * | `ekonomi` | Kewajiban ekonomi pelanggan berubah atau dihapus | Pengakuan pendapatan dibalik penuh, dana yang diterima direklasifikasi ke kewajiban kredit pelanggan | **Dipepost** (E3 + E6) |
 * | `monetari` | Kewajiban ekonomi tetap tapi nominalnya berubah | Selisih dikoreksi lewat jurnal delta | **BLOCKED** — klasifikasi dan cara hitung selisih belum disetujui akuntan (ADR-19, E4) |
 * | `administratif` | Hanya dokumen yang dikoreksi; kewajiban ekonomi tidak berubah | **Tanpa jurnal sama sekali**; invoice tetap aktif dan layanan tetap diberikan (E5) | **Dipepost** (tanpa jurnal) |
 *
 * Klasifikasi `null` berarti pemanggil tidak menyatakan klasifikasi —
 * perlakuannya adalah pembatalan ekonomi, sama seperti perilaku yang
 * sudah berjalan sebelum klasifikasi ini ada. Tidak ada perubahan diam-diam
 * pada semantik operasi.
 *
 * Bukti klasifikasi wajib disertakan: klasifikasi tanpa bukti adalah
 * keputusan yang tidak bisa diaudit.
 */
final class InvoiceRevisionClassification
{
    /** Pembatalan ekonomi — kewajiban pelanggan berubah atau dihapus. */
    public const EKONOMI = 'ekonomi';

    /** Koreksi nominal — kewajiban tetap, nominal berubah. */
    public const MONETARI = 'monetari';

    /** Revisi dokumen — tidak ada perubahan ekonomi. */
    public const ADMINISTRATIF = 'administratif';

    /** Seluruh klasifikasi yang sah. */
    public const SEMUA = [self::EKONOMI, self::MONETARI, self::ADMINISTRATIF];

    /**
     * Klasifikasi monetary correction belum diputuskan akuntan.
     *
     * ADR-19 masih terbuka: belum ada keputusan tentang bagaimana selisih
     * dihitung dan dari evidence mana. Mengimplementasikannya berarti
     * membuat keputusan akuntansi atas nama akuntan, jadi jalurnya
     * **ditolak secara terbuka**.
     */
    public const PESAN_MONETARI_DIBLOKIR =
        'Koreksi moneter belum diputuskan akuntan. '
        .'ADR-19 dan skenario E4 (koreksi moneter / selisih nominal) masih terbuka: '
        .'belum ada keputusan tentang bagaimana selisih dihitung maupun dari evidence pembukuan '
        .'mana selisih itu diturunkan. Operasi ditolak dan tidak ada catatan keuangan yang dibuat. '
        .'Perbaiki PKS agar selisih tarif nol, atau koreksi moneter diblokir sampai '
        .'akuntan menyetujui kebijakan koreksi moneter.';

    public static function sah(?string $klasifikasi): bool
    {
        return $klasifikasi === null || in_array($klasifikasi, self::SEMUA, true);
    }
}
