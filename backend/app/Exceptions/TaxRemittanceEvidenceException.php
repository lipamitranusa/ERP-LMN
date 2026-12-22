<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Bukti setor pajak ditolak.
 *
 *_Setor pajak tidak boleh dinyatakan selesai tanpa bukti yang sudah
 * diverifikasi. Exception ini dipakai untuk menolak dengan alasan yang
 * bisa ditampilkan ke pengguna, dan untuk memastikan tidak ada efek
 * samping yang terjadi sebelum bukti diterima.
 */
class TaxRemittanceEvidenceException extends RuntimeException
{
    public static function alasan(string $alasan, ?string $hutangId = null): self
    {
        if ($hutangId !== null && $hutangId !== '') {
            return new self(sprintf(
                'Bukti setor pajak pada kewajiban #%s ditolak: %s',
                $hutangId,
                $alasan,
            ));
        }

        return new self(sprintf('Bukti setor pajak ditolak: %s', $alasan));
    }
}
