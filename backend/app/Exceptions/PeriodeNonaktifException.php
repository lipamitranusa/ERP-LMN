<?php

namespace App\Exceptions;

/**
 * PeriodeNonaktifException — penolakan pencatatan pada periode yang
 * terdaftar di master periode akuntansi tetapi berstatus nonaktif.
 *
 * Turunan dari `PeriodeTutupException` supaya semua jalur pencatatan yang
 * sudah menangkap exception itu (dan perender 422) menanganinya tanpa
 * perubahan tambahan.
 */
class PeriodeNonaktifException extends PeriodeTutupException
{
    public function __construct(string $message, int $tahun, int $bulan)
    {
        parent::__construct($message, $tahun, $bulan);
    }
}
