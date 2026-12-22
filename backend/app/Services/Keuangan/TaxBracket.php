<?php

namespace App\Services\Keuangan;

use InvalidArgumentException;

/**
 * Satu bracket tarif marginal.
 *
 * `batasAtas` adalah batas atas **inklusif** dari basis kena pajak (DPP)
 * yang masih berada di dalam bracket ini, expressed sebagai string desimal.
 * `null` berarti bracket terakhir (tanpa batas atas).
 *
 * Bracket bersifat marginal: pajak dihitung atas bagian DPP yang berada
 * di dalam bracket, bukan atas seluruh DPP.
 */
final class TaxBracket
{
    public readonly ?string $batasAtas;

    public readonly string $tarifPersen;

    public function __construct(?string $batasAtas, string $tarifPersen)
    {
        $this->batasAtas = $batasAtas === null
            ? null
            : TaxAngka::uang($batasAtas, 'batas atas bracket');

        $this->tarifPersen = TaxAngka::tarif($tarifPersen, 'tarif bracket');
    }

    /**
     * @param  array<int, array{0: ?string, 1: string}>  $brackets
     * @return array<int, self>
     */
    public static function dariDaftar(array $brackets): array
    {
        if ($brackets === []) {
            throw new InvalidArgumentException('Daftar bracket pajak tidak boleh kosong.');
        }

        $hasil = [];
        $batasSebelumnya = null;
        $sudahAdaTerbuka = false;

        foreach ($brackets as $index => $bracket) {
            $item = new self($bracket[0], $bracket[1]);

            if ($item->batasAtas === null) {
                if ($sudahAdaTerbuka) {
                    throw new InvalidArgumentException(
                        'Hanya bracket terakhir yang boleh terbuka (tanpa batas atas).'
                    );
                }

                $sudahAdaTerbuka = true;
            }

            if ($batasSebelumnya !== null && $item->batasAtas !== null) {
                if (bccomp($item->batasAtas, $batasSebelumnya, TaxAngka::SCALA_UANG) <= 0) {
                    throw new InvalidArgumentException(
                        'Batas atas bracket harus meningkat dan tidak boleh tumpang tindih.'
                    );
                }
            }

            if ($item->batasAtas !== null) {
                $batasSebelumnya = $item->batasAtas;
            }

            $hasil[] = $item;
        }

        return $hasil;
    }

    public function batasAtasString(): string
    {
        return $this->batasAtas ?? 'tak_terbatas';
    }
}
