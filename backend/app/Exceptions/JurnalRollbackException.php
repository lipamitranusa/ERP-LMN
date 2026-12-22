<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Rollback migrasi ditolak karena akan merusak konsistensi skema dan data.
 *
 * Dilempar **sebelum** DDL apa pun dieksekusi — karena itu pesan
 * exception ini adalah bukti bahwa skema, counter, dan data jurnal
 * masih utuh saat penolakan terjadi.
 */
class JurnalRollbackException extends RuntimeException {}
