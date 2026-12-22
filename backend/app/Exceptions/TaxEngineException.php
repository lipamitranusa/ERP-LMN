<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Basis untuk seluruh kegagalan mesin pajak terpadu.
 *
 * Kegagalan mesin pajak tidak pernah "ditoleransi" dengan nilai
 * pengganti: tidak ada tarif default, tidak ada pembulatan diam-diam,
 * dan tidak ada fallback ke aturan lain. Semua kondisi yang tidak
 * boleh terjadi pada perhitungan pajak dilempar sebagai exception
 * dengan jenis yang bisa dibedakan pemanggilnya.
 */
class TaxEngineException extends RuntimeException {}
