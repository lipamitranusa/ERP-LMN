<?php

namespace App\Exceptions;

/**
 * Otorisasi gagal pada jalur customer credit.
 *
 * Berbeda dengan `CustomerCreditBlockedException` (kebijakan belum diputuskan),
 * exception ini berarti **kebijakan sudah ada** tetapi pemanggil tidak
 * berhak: izin tidak dimiliki, pemohon tidak boleh menyetujui permintaannya
 * sendiri, akun bukan anggota tenant, atau sumber daya milik tenant lain.
 *
 * Semua penolakan bersifat **default deny**: tidak ada izin yang diberikan
 * hanya karena tidak diperiksa.
 */
class CustomerCreditAuthorizationException extends CustomerCreditException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
