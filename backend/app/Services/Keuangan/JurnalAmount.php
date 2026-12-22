<?php

namespace App\Services\Keuangan;

/**
 * JurnalAmount — normalisasi & validasi nominal jurnal umum.
 *
 * Tiga aturan yang ditegakkan di semua jalur penulisan jurnal (manual,
 * settlement, dan akrual):
 *
 *  1. Setiap baris detail hanya boleh punya satu sisi: debit ATAU kredit.
 *     Baris 0/0 dan baris debit+kredit sekaligus ditolak.
 *  2. Nominal dinormalisasi ke 2 desimal (rupiah tidak punya subunit).
 *     Total header dihitung dari nilai yang sudah dinormalisasi sehingga
 *     header selalu identik dengan jumlah baris detail.
 *  3. Bila pembulatan per-baris mengubah total (drift), jurnal ditolak.
 *     Nilai yang tidak bisa direpresentasikan pada 2 desimal tidak boleh
 *     disimpan diam-diam — selisihnya akan muncul sebagai selisih antara
 *     header dan jumlah detail.
 */
final class JurnalAmount
{
    public const SCALA = 2;

    /**
     * Normalisasi baris detail dan hitung totalnya.
     *
     * @param  array<int, array{coa_id?: mixed, debit?: mixed, kredit?: mixed, keterangan?: mixed}>  $details
     * @return array{baris: array<int, array{coa_id: mixed, debit: float, kredit: float, keterangan: mixed}>, total_debit: float, total_kredit: float}
     */
    public static function normalize(array $details): array
    {
        $baris = [];
        $totalDebit = 0.0;
        $totalKredit = 0.0;

        foreach ($details as $d) {
            $debit = round((float) ($d['debit'] ?? 0), self::SCALA);
            $kredit = round((float) ($d['kredit'] ?? 0), self::SCALA);

            $baris[] = [
                'coa_id' => $d['coa_id'] ?? null,
                'debit' => $debit,
                'kredit' => $kredit,
                'keterangan' => $d['keterangan'] ?? null,
            ];

            $totalDebit += $debit;
            $totalKredit += $kredit;
        }

        return [
            'baris' => $baris,
            'total_debit' => round($totalDebit, self::SCALA),
            'total_kredit' => round($totalKredit, self::SCALA),
        ];
    }

    /**
     * Apakah nilai nominal bisa dipakai sebagai nominal jurnal.
     *
     * Diterima: null/kosong (berarti nol), integer, float berhingga, dan
     * string numerik ("100", "100.50"). Pemisah ribuan Indonesia bukan
     * pemisah desimal, jadi "1.234,50" ditolak.
     *
     * Ditolak: nilai yang tidak bisa direpresentasikan sebagai angka
     * berhingga. Termasuk "abc", "12abc", "1e999" (melewati rentang float),
     * NAN, INF, boolean, array, dan objek. Tanpa validasi ini, konversi
     * `(float)` diam-diam menghasilkan 0 atau INF, dan INF membuat
     * perbandingan BCMath melempar ValueError — jurnal gagal dengan galat
     * 500, bukan penolakan yang bisa dijelaskan.
     */
    public static function nominalValid(mixed $nilai): bool
    {
        if ($nilai === null || $nilai === '') {
            return true;
        }

        if (is_bool($nilai) || is_array($nilai) || is_object($nilai)) {
            return false;
        }

        if (is_int($nilai)) {
            return true;
        }

        if (is_float($nilai)) {
            return is_finite($nilai);
        }

        if (is_string($nilai)) {
            $potongan = trim($nilai);
            if ($potongan === '') {
                return true;
            }

            if (! is_numeric($potongan)) {
                return false;
            }

            return is_finite((float) $potongan);
        }

        return false;
    }

    /**
     * Nomor baris (1-based) dengan nominal yang tidak bisa dipakai.
     *
     * Baris dianggap tidak valid bila debit atau kreditnya bukan angka
     * berhingga, atau bernilai negatif. Nilai negatif tidak pernah punya
     * makna akuntansi pada satu baris — pembalikan selalu ditulis sebagai
     * jurnal baru dengan sisi yang tertukar, bukan sebagai nominal minus.
     *
     * @param  array<int, array{debit?: mixed, kredit?: mixed}>  $details
     */
    public static function barisNominalTidakValid(array $details): ?int
    {
        foreach ($details as $index => $d) {
            foreach (['debit', 'kredit'] as $sisi) {
                $nilai = $d[$sisi] ?? null;

                if (! self::nominalValid($nilai)) {
                    return $index + 1;
                }

                if (is_numeric($nilai) && (float) $nilai < 0) {
                    return $index + 1;
                }
            }
        }

        return null;
    }

    /**
     * Nomor baris (1-based) yang tidak valid: punya debit dan kredit
     * sekaligus, atau bernilai 0/0.
     */
    public static function barisTidakValid(array $baris): ?int
    {
        foreach ($baris as $index => $b) {
            if (($b['debit'] > 0) === ($b['kredit'] > 0)) {
                return $index + 1;
            }
        }

        return null;
    }

    /**
     * True bila pembulatan per-baris mengubah total jurnal.
     *
     * Contoh: debit 333,335 + 333,335 + 333,33 → jumlah baris 1.000,01
     * sementara total bulat 1.000,00. Selisih satu sen ini tidak boleh
     * hilang begitu saja.
     *
     * @param  array<int, array{debit?: mixed, kredit?: mixed}>  $details
     */
    public static function adaDriftPembulatan(array $details, float $totalDebit, float $totalKredit): bool
    {
        $rawDebit = 0.0;
        $rawKredit = 0.0;

        foreach ($details as $d) {
            $rawDebit += (float) ($d['debit'] ?? 0);
            $rawKredit += (float) ($d['kredit'] ?? 0);
        }

        return ! self::seimbang(round($rawDebit, self::SCALA), $totalDebit)
            || ! self::seimbang(round($rawKredit, self::SCALA), $totalKredit);
    }

    /**
     * Perbandingan nilai uang pada presisi 2 desimal (bukan pembulatan).
     */
    public static function seimbang(float $a, float $b): bool
    {
        return bccomp(self::uang($a), self::uang($b), self::SCALA) === 0;
    }

    /**
     * Format nilai uang untuk perbandingan BCMath — menghindari notasi
     * eksponensial pada nominal besar.
     */
    public static function uang(float $nilai): string
    {
        return number_format($nilai, self::SCALA, '.', '');
    }
}
