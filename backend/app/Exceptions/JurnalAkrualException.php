<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Jurnal akrual (pengakuan pendapatan / pembalikan) tidak dapat dibuat.
 *
 * Berbeda dari jurnal settlement, kegagalan pada jalur akrual berarti
 * transaksi bisnis ikut gagal: invoice tidak boleh terbit tanpa pengakuan
 * pendapatan, dan invoice tidak boleh berstatus 'superseded' tanpa jurnal
 * pembalik. Karena itu exception ini dilempar (bukan ditelan) supaya
 * transaksi bisnis dibatalkan oleh rollback.
 *
 * Dirender sebagai 422 — permintaan valid, tetapi tidak bisa diproses
 * karena data akuntansi belum lengkap.
 */
class JurnalAkrualException extends RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
