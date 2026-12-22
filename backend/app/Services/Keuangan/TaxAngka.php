<?php

namespace App\Services\Keuangan;

use InvalidArgumentException;

/**
 * Aritmetika desimal eksak untuk mesin pajak terpadu.
 *
 * Aturan yang dipegang:
 *
 *   - **Tidak ada `float`.** Input `float` ditolak, bukan dikonversi.
 *     `float` 64-bit tidak dapat merepresentasikan semua nilai 2 desimal
 *     secara tepat, dan pajak yang salah satu sen adalah pajak yang salah.
 *   - Uang bergerak pada skala 2 desimal; tarif pada skala 7 desimal.
 *   - Presisi lebih tinggi dari yang diizinkan **ditolak**, bukan
 *     dibulatkan. Membulatkan input membuat angka yang tidak pernah ada.
 *   - Nilai di luar rentang kolom uang yang sebenarnya (`decimal(20,2)`)
 *     ditolak agar tidak ada overflow yang terpotong diam-diam.
 *   - Pembulatan hanya terjadi satu kali, di titik yang ditentukan aturan,
 *     dan jejaknya dicatat.
 */
final class TaxAngka
{
    /** Skala nilai uang (sen). */
    public const SCALA_UANG = 2;

    /** Skala nilai tarif (persen). */
    public const SCALA_TARIF = 7;

    /** Batas atas nilai uang: `decimal(20,2)`. */
    public const MAKS_UANG = '99999999999999999999.99';

    /** Batas atas nilai tarif dalam persen. */
    public const MAKS_TARIF = '100.0000000';

    /** Skala kerja saat perkalian — cukup untuk hasil uang x tarif persis. */
    public const SCALA_MENTAH = 12;

    public const MOD_HALF_UP = 'half_up';

    public const MOD_HALF_EVEN = 'half_even';

    public const MOD_DOWN = 'down';

    public const MOD_UP = 'up';

    /**
     * Ubah input menjadi string desimal kanonik pada skala uang.
     *
     * @throws InvalidArgumentException bila input bukan angka desimal,
     *                                  negatif, melebihi presisi, atau
     *                                  melewati batas kolom.
     */
    public static function uang(mixed $nilai, string $label = 'nilai'): string
    {
        $teks = self::teksAngka($nilai, $label);

        if (str_starts_with($teks, '-')) {
            throw new InvalidArgumentException(sprintf('%s tidak boleh negatif.', $label));
        }

        $hasil = self::normalisasi($teks, self::SCALA_UANG, $label);

        if (bccomp($hasil, self::MAKS_UANG, self::SCALA_UANG) > 0) {
            throw new InvalidArgumentException(sprintf(
                '%s di luar rentang nilai uang yang didukung (%s): "%s".',
                $label,
                self::MAKS_UANG,
                $teks,
            ));
        }

        return $hasil;
    }

    /**
     * Ubah input menjadi string desimal kanonik pada skala tarif (persen).
     */
    public static function tarif(mixed $nilai, string $label = 'tarif'): string
    {
        $teks = self::teksAngka($nilai, $label);

        if (str_starts_with($teks, '-')) {
            throw new InvalidArgumentException(sprintf('%s tidak boleh negatif.', $label));
        }

        $hasil = self::normalisasi($teks, self::SCALA_TARIF, $label);

        if (bccomp($hasil, self::MAKS_TARIF, self::SCALA_TARIF) > 0) {
            throw new InvalidArgumentException(sprintf(
                '%s di luar rentang tarif yang masuk akal (maksimum %s%%): "%s".',
                $label,
                self::MAKS_TARIF,
                $teks,
            ));
        }

        return $hasil;
    }

    /**
     * Perkalian nilai uang dengan persentase, TANPA pembulatan.
     *
     * HasilReturned pada skala {@see self::SCALA_MENTAH} supaya pembulatan
     * bisa dilakukan sekali di akhir dengan mode dari aturan.
     */
    public static function kaliPersenMentah(string $uang, string $persen): string
    {
        return bcdiv(
            bcmul($uang, $persen, self::SCALA_MENTAH),
            '100',
            self::SCALA_MENTAH,
        );
    }

    /**
     * Pembagian dengan pembulatan setengah ke atas pada skala hasil.
     */
    public static function bagi(string $a, string $b, int $skala): string
    {
        if (bccomp($b, '0', self::SCALA_MENTAH) === 0) {
            throw new InvalidArgumentException('Pembagian dengan nol tidak diperbolehkan.');
        }

        return self::bulat(
            bcdiv($a, $b, self::SCALA_MENTAH),
            $skala,
            self::MOD_HALF_UP,
        );
    }

    /**
     * Bulatkan ke skala tertentu dengan mode yang ditentukan.
     *
     * BCMath memotong, bukan membulatkan, jadi pembulatan dilakukan
     * eksplisit di sini. Nilai masukan harus non-negatif.
     */
    public static function bulat(string $nilai, int $skala, string $mode): string
    {
        if (bccomp($nilai, '0', self::SCALA_MENTAH) < 0) {
            throw new InvalidArgumentException(sprintf(
                'Pembulatan hanya didukung untuk nilai non-negatif, diberikan "%s".',
                $nilai,
            ));
        }

        $dipotong = bcadd($nilai, '0', $skala);
        $pecahan = bcsub($nilai, $dipotong, self::SCALA_MENTAH);

        if (bccomp($pecahan, '0', self::SCALA_MENTAH) === 0) {
            return $dipotong;
        }

        // Setengah dari satuan terakhir pada skala ini: 0.005 untuk
        // skala 2, 0.05 untuk skala 1, 0.5 untuk skala 0.
        $seperempat = $skala > 0
            ? '0.'.str_repeat('0', $skala).'5'
            : '0.5';

        $banding = bccomp($pecahan, $seperempat, self::SCALA_MENTAH);

        $naikkan = match ($mode) {
            self::MOD_DOWN => false,
            self::MOD_UP => true,
            self::MOD_HALF_UP => $banding >= 0,
            self::MOD_HALF_EVEN => $banding > 0 || (
                $banding === 0 && (int) substr($dipotong, -1) % 2 === 1
            ),
            default => throw new InvalidArgumentException(sprintf(
                'Mode pembulatan "%s" tidak dikenal.',
                $mode,
            )),
        };

        if (! $naikkan) {
            return $dipotong;
        }

        // Naikkan satu satuan terkecil pada skala ini: 0.01 untuk skala
        // 2, 0.1 untuk skala 1, 1 untuk skala 0.
        $satuan = $skala > 0
            ? '0.'.str_repeat('0', $skala - 1).'1'
            : '1';

        return bcadd($dipotong, $satuan, $skala);
    }

    /**
     * Jumlahkan kumpulan nilai desimal secara eksak.
     *
     * @param  iterable<int, string|int>  $angka
     */
    public static function jumlah(iterable $angka, string $label = 'nilai'): string
    {
        $total = '0';

        foreach ($angka as $nilai) {
            $total = bcadd($total, self::uang($nilai, $label), self::SCALA_MENTAH);
        }

        return $total;
    }

    /**
     * Ambil teks angka mentah dan tolok yang bukan angka desimal.
     */
    private static function teksAngka(mixed $nilai, string $label): string
    {
        if (is_int($nilai)) {
            return (string) $nilai;
        }

        if (is_float($nilai)) {
            throw new InvalidArgumentException(sprintf(
                '%s tidak boleh berupa float pada perhitungan pajak. Berikan string desimal agar hasil tidak kehilangan presisi.',
                $label,
            ));
        }

        if (is_string($nilai) || $nilai instanceof \Stringable) {
            $teks = trim((string) $nilai);

            if ($teks === '') {
                throw new InvalidArgumentException(sprintf('%s tidak boleh kosong.', $label));
            }

            return $teks;
        }

        throw new InvalidArgumentException(sprintf(
            '%s harus berupa string desimal atau integer, %s diberikan.',
            $label,
            get_debug_type($nilai),
        ));
    }

    /**
     * Normalisasi ke string desimal kanonik pada skala tertentu.
     */
    private static function normalisasi(string $teks, int $skala, string $label): string
    {
        if (! preg_match('/^\d+(\.\d+)?$/', $teks)) {
            throw new InvalidArgumentException(sprintf(
                '%s bukan angka desimal yang valid: "%s".',
                $label,
                $teks,
            ));
        }

        [$bulat, $pecahan] = array_pad(explode('.', $teks, 2), 2, '');

        if (strlen($pecahan) > $skala) {
            throw new InvalidArgumentException(sprintf(
                '%s memiliki presisi lebih dari %d desimal: "%s". Presisi yang lebih tinggi tidak didukung.',
                $label,
                $skala,
                $teks,
            ));
        }

        $pecahan = str_pad($pecahan, $skala, '0');

        return bcadd($bulat.'.'.$pecahan, '0', $skala);
    }
}
