<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Tanggal transaksi bank tidak bisa dipastikan.
 *
 * Dipakai ketika bukti tanggal tidak ada, tidak bisa dibaca, saling
 * bertentangan, atau menunjuk ke masa depan yang tidak didukung bukti.
 * Semua pemanggil wajib gagal tertutup: jurnal tidak boleh dicatat dengan
 * tanggal yang tidak bisa dipertanggungjawabkan.
 */
class TanggalTransaksiBankException extends RuntimeException {}
