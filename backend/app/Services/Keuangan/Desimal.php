<?php

namespace App\Services\Keuangan;

use InvalidArgumentException;

/**
 * Aritmetika uang eksak (BCMath) untuk jalur customer credit.
 *
 * Seluruh perhitungan nominal customer credit **wajib** melewati kelas
 * ini. Alasannya: nilai uang disimpan di `decimal(15,2)` dan setiap
 * penyimpangan satu sen sudah bisa membuat saldo piutang dan kewajiban
 * pelanggan tidak cocok — dan mismatch seperti itu tidak boleh "diperbaiki"
 * diam-diam oleh pembulatan.
 *
 * Aturan yang dipegang:
 *
 *   - **Tidak ada `float` yang diterima.** Input_float ditolak, bukan
 *     dikonversi. `float` 64-bit tidak dapat merepresentasikan semua nilai
 *     2 desimal secara tepat, jadi menerima float berarti membuka celah
 *     pembulatan tepat di gerbang yang paling seharusnya ketat.
 *   - Input diterima sebagai `int` atau `string` desimal. String dari
 *     database (`decimal:2`) sudah berbentuk kanonik.
 *   - Presisi lebih dari 2 desimal **ditolak**, bukan dibulatkan. Membulatkan
 *     input yang tidak disetujui berarti membuat angka yang tidak pernah ada.
 *   - Nilai di luar rentang `decimal(15,2)` ditolak agar tidak terjadi
 *     overflow yang terpotong diam-diam oleh database.
 */
final class Desimal
{
    /** Jumlah desimal yang diizinkan. */
    public const SCALA = 2;

    /** Batas atas `decimal(15,2)`. */
    public const MAKS = '9999999999999.99';

    /**
     * Ubah input menjadi string desimal kanonik 2 desimal.
     *
     * @throws InvalidArgumentException bila input bukan angka, memakai
     *                                  float, atau punya presisi melebihi 2 desimal.
     */
    public static function dari(mixed $nilai, string $label = 'nilai'): string
    {
        if (is_int($nilai)) {
            $teks = (string) $nilai;
        } elseif (is_float($nilai)) {
            throw new InvalidArgumentException(sprintf(
                '%s tidak boleh berupa float pada perhitungan uang. Berikan string desimal agar hasil tidak kehilangan presisi.',
                $label,
            ));
        } elseif (is_string($nilai) || $nilai instanceof \Stringable) {
            $teks = trim((string) $nilai);
        } else {
            throw new InvalidArgumentException(sprintf(
                '%s harus berupa string desimal atau integer, %s diberikan.',
                $label,
                get_debug_type($nilai),
            ));
        }

        if ($teks === '') {
            throw new InvalidArgumentException(sprintf('%s tidak boleh kosong.', $label));
        }

        if (! preg_match('/^[+-]?\d+(\.\d+)?$/', $teks)) {
            throw new InvalidArgumentException(sprintf(
                '%s bukan angka desimal yang valid: "%s".',
                $label,
                $teks,
            ));
        }

        $negatif = str_starts_with($teks, '-');
        $teks = ltrim($teks, '+-');

        [$bulat, $pecahan] = array_pad(explode('.', $teks, 2), 2, '');

        if (strlen($pecahan) > self::SCALA) {
            throw new InvalidArgumentException(sprintf(
                '%s memiliki presisi lebih dari %d desimal: "%s". Presisi yang lebih tinggi tidak didukung.',
                $label,
                self::SCALA,
                $teks,
            ));
        }

        $pecahan = str_pad($pecahan, self::SCALA, '0');
        $hasil = bcadd(($negatif ? '-' : '').$bulat.'.'.$pecahan, '0', self::SCALA);

        if (bccomp($hasil, self::MAKS, self::SCALA) > 0 || bccomp($hasil, '-'.self::MAKS, self::SCALA) < 0) {
            throw new InvalidArgumentException(sprintf(
                '%s di luar rentang nilai yang didukung (%s): "%s".',
                $label,
                self::MAKS,
                $teks,
            ));
        }

        if (bccomp($hasil, '0', self::SCALA) === 0) {
            return '0.00';
        }

        return $hasil;
    }

    /** Penjumlahan eksak. */
    public static function tambah(string $a, string $b): string
    {
        return bcadd(self::dari($a, 'nilai a'), self::dari($b, 'nilai b'), self::SCALA);
    }

    /** Pengurangan eksak. */
    public static function kurang(string $a, string $b): string
    {
        return bcsub(self::dari($a, 'nilai a'), self::dari($b, 'nilai b'), self::SCALA);
    }

    /** Perbandingan: -1, 0, atau 1. */
    public static function bandingkan(string $a, string $b): int
    {
        return bccomp(self::dari($a, 'nilai a'), self::dari($b, 'nilai b'), self::SCALA);
    }

    /** Kedua nilai sama persis pada skala 2 desimal. */
    public static function samaDengan(string $a, string $b): bool
    {
        return self::bandingkan($a, $b) === 0;
    }

    /** Nilai apakah `a` lebih besar dari `b`. */
    public static function lebihBesar(string $a, string $b): bool
    {
        return self::bandingkan($a, $b) > 0;
    }

    /** Nilai apakah `a` lebih kecil dari `b`. */
    public static function lebihKecil(string $a, string $b): bool
    {
        return self::bandingkan($a, $b) < 0;
    }

    /** Nol dalam skala kanonik. */
    public static function nol(): string
    {
        return '0.00';
    }

    /**
     * Jumlahkan sekumpulan nilai desimal secara eksak.
     *
     * @param  iterable<int, string|int>  $angka
     */
    public static function jumlah(iterable $angka): string
    {
        $total = self::nol();

        foreach ($angka as $nilai) {
            $total = self::tambah($total, self::dari($nilai, 'nilai dalam daftar'));
        }

        return $total;
    }
}
