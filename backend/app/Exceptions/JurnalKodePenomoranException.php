<?php

namespace App\Exceptions;

/**
 * Kode penomoran jurnal tenant belum dikonfigurasi, tidak valid, atau
 * mencoba diubah setelah assignment.
 *
 * Jurnal baru gagal closed (ditolak) selama kode belum ada — tidak ada
 * fallback ke nama tenant maupun ke kode tenant lain.
 */
class JurnalKodePenomoranException extends JurnalNomorException {}
