<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Dilempar ketika kepemilikan tenant sebuah kewajiban pajak tidak dapat
 * dibuktikan, atau ketika dua sumber provenance menunjuk tenant berbeda.
 *
 * Kegagalan ini harus menggulung transaksi: kewajiban pajak tidak boleh
 * tercatat tanpa bukti kepemilikan tenant yang eksplisit.
 */
class TaxProvenanceException extends RuntimeException {}
