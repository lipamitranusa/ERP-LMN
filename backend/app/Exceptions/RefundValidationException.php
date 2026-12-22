<?php

namespace App\Exceptions;

/**
 * Masukan tidak valid pada jalur refund.
 *
 * Berbeda dengan `RefundException` (keadaan tidak cocok → 409), exception
 * ini berarti **nilainya salah** — misalnya nominal refund melebihi sisa
 * pembayaran yang diterima. Dipetakan ke 422.
 */
class RefundValidationException extends RefundException {}
