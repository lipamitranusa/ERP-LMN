<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Konteks lembaga tidak tersedia saat menulis jurnal.
 *
 * Terpisah dari RuntimeException umum agar hanya kegagalan domain ini yang
 * dikonversi menjadi pesan 422. Kegagalan tak terduga (mis. insert detail
 * gagal karena constraint database) harus tetap meneruskan exception-nya,
 * agar tidak salah dikira sebagai kesalahan validasi.
 */
class JurnalKonteksLembagaException extends RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
