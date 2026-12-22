<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Kegagalan pada jalur pengembalian dana (refund).
 *
 * Semua kegagalan bersifat **fail-closed**: operasi dibatalkan dan tidak ada
 * efek keuangan atau jejak audit yang boleh diteruskan sebagian.
 *
 * Pemetaan ke status HTTP dilakukan di controller:
 *
 *   - `RefundAuthorizationException` → 403
 *   - `RefundException` (selain itu)   → 409
 */
class RefundException extends RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
