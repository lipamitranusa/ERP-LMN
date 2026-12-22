<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Rollback migrasi customer credit ditolak karena akan merusak data keuangan.
 *
 * Dilempar **sebelum** DDL apa pun dieksekusi — karena itu pesan
 * exception ini adalah bukti bahwa skema dan data customer credit
 * masih utuh saat penolakan terjadi.
 */
class CustomerCreditRollbackException extends RuntimeException {}
