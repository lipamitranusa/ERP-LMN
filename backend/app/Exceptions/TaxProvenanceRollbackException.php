<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Rollback migrasi provenance pajak ditolak karena akan merusak data keuangan.
 *
 * Dilempar **sebelum** DDL apa pun dieksekusi — karena itu pesan
 * exception ini adalah bukti bahwa skema dan data kewajiban pajak
 * masih utuh saat penolakan terjadi.
 */
class TaxProvenanceRollbackException extends RuntimeException {}
