<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Kegagalan umum pada jalur customer credit.
 *
 * Semua kegagalan customer credit bersifat **fail-closed**: operasi
 * dibatalkan, tidak ada pencatatan yang boleh diteruskan sebagian.
 * Karena itu exception ini dilempar, bukan ditelan — pemanggil wajib
 * diberi tahu dan transaksi dibatalkan oleh rollback.
 */
class CustomerCreditException extends RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
