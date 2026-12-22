<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Migrasi skema pajak dibatalkan karena prasyarat material tidak terpenuhi.
 *
 * Dilempar **sebelum** DDL apa pun dieksekusi. Data tidak pernah diubah,
 * dihapus, atau di-backfill sebagai jalan keluar.
 */
class TaxSchemaMigrationException extends RuntimeException {}
