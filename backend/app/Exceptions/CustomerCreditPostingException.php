<?php

namespace App\Exceptions;

/**
 * Mutasi customer credit gagal diposting.
 *
 * Meliputi: idempotensi yang bentrok, saldo yang akan menjadi negatif,
 * baris jurnal yang tidak seimbang, tenant yang tidak konsisten, dan
 * kegagalan validasi nominal.
 */
class CustomerCreditPostingException extends CustomerCreditException {}
