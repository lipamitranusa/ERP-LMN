<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Kegagalan pada pembuatan nomor jurnal baru.
 *
 * Terpisah dari RuntimeException umum agar hanya kegagalan domain penomoran
 * yang dikonversi menjadi pesan 422. Kegagalan tak terduga (mis. insert detail
 * gagal karena constraint database) harus tetap meneruskan exception-nya.
 */
class JurnalNomorException extends RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
