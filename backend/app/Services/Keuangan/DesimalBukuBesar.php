<?php

namespace App\Services\Keuangan;

use InvalidArgumentException;

/**
 * Aritmetika uang eksak (BCMath) untuk sisi **buku besar**.
 *
 * `Desimal` menjaga nilai domain `decimal(15,2)` — nilai yang boleh
 * diminta ke pelanggan dan ke akun. Buku besar punya kolom
 * `decimal(20,2)`: satu tenant bisa lewat dari sepadan piutang yang
 * melebihi batas domain, dan nilai seperti itu **tetap valid secara
 * akuntansi**. Jadi sisi buku besar tidak boleh memakai helper
 * domain — memakainya berarti rekonsiliasi melempar exception pada
 * data yang justru benar.
 *
 * Aturan yang sama berlaku: tidak ada `float`, presisi lebih dari 2
 * desimal ditolak, dan nilai di luar rentang `decimal(20,2)` ditolak
 * alih-alih dipotong diam-diam.
 *
 * Rentang `decimal(20,2)` = 18 digit bulat + 2 desimal.
 */
final class DesimalBukuBesar
{
    /** Jumlah desimal yang diizinkan. */
    public const SCALA = 2;

    /** Batas atas `decimal(20,2)`. */
    public const MAKS = '999999999999999999.99';

    /**
     * Ubah input menjadi string desimal kanonik 2 desimal.
     *
     * @throws InvalidArgumentException bila input bukan angka, memakai
     *                                  float, atau di luar rentang GL.
     */
    public static function dari(mixed $nilai, string $label = 'nilai'): string
    {
        if (is_int($nilai)) {
            $teks = (string) $nilai;
        } elseif (is_float($nilai)) {
            throw new InvalidArgumentException(sprintf(
                '%s tidak boleh berupa float pada perhitungan buku besar. Berikan string desimal agar hasil tidak kehilangan presisi.',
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
                '%s di luar rentang nilai buku besar (%s): "%s".',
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
