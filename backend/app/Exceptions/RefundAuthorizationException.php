<?php

namespace App\Exceptions;

/**
 * Otorisasi gagal pada jalur refund.
 *
 * Berbeda dengan `RefundException` (keadaan tidak cocok), exception ini
 * berarti pemanggil **tidak berhak**: izin tidak dimiliki, akun bukan
 * anggota tenant, pemohon memeriksa permintaannya sendiri, atau sumber daya
 * milik tenant lain.
 *
 * Semua penolakan bersifat **default deny** — tidak ada izin yang diberikan
 * hanya karena tidak diperiksa.
 */
class RefundAuthorizationException extends RefundException {}
