<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * PeriodeTutupException — penolakan pencatatan pada periode yang sudah ditutup.
 *
 * Terlempar dari PeriodeTutupService::assertTerbuka(). Dirender sebagai
 * 422 (Unprocessable Entity) supaya frontend menampilkan pesannya, bukan
 * generic 500.
 */
class PeriodeTutupException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $tahun,
        public readonly int $bulan,
    ) {
        parent::__construct($message);
    }
}
