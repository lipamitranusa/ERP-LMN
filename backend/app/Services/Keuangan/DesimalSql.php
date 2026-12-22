<?php

namespace App\Services\Keuangan;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Penjumlahan uang yang eksak di sisi database.
 *
 * `SUM()` pada kolom `decimal` tidak selalu mengembalikan string desimal:
 * driver bisa mengirimkannya sebagai `float`, dan `float` 64-bit tidak
 * merepresentasikan semua nilai dua desimal secara tepat. `Desimal::dari`
 * menolak `float` dengan sengaja, jadi agregasi harus mengembalikan
 * bentuk kanonik sejak awal.
 *
 * Solusinya: bungkus hasil agregasi dengan `CAST` ke `DECIMAL(30,2)`
 * (MySQL) atau `::numeric(30,2)` (PostgreSQL). Keduanya menghasilkan
 * string desimal presisi tetap yang bisa langsung dipakai `Desimal`.
 */
final class DesimalSql
{
    /**
     * Jumlah beberapa kolom dari sebuah query, presisi tetap.
     *
     * @param  string  ...$kolom  Nama kolom yang dijumlahkan.
     * @return array<string, string> Peta kolom ke jumlah kanonik 2 desimal.
     */
    public static function jumlah(Builder $query, string ...$kolom): array
    {
        if ($kolom === []) {
            return [];
        }

        $driver = DB::connection()->getDriverName();

        $pilih = [];

        foreach ($kolom as $k) {
            $pilih[] = match ($driver) {
                'pgsql' => "COALESCE(SUM({$k})::numeric(30,2), 0) as j_{$k}",
                default => "CAST(COALESCE(SUM({$k}), 0) AS DECIMAL(30,2)) as j_{$k}",
            };
        }

        $baris = $query->selectRaw(implode(', ', $pilih))->first();

        $hasil = [];

        foreach ($kolom as $k) {
            $nilai = $baris->{'j_'.$k} ?? '0';
            $hasil[$k] = Desimal::dari((string) $nilai, "jumlah {$k}");
        }

        return $hasil;
    }
}
