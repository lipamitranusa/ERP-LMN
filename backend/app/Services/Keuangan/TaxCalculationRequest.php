<?php

namespace App\Services\Keuangan;

use InvalidArgumentException;

/**
 * Masukan perhitungan pajak.
 *
 * Semua yang boleh memengaruhi hasil perhitungan **wajib** ada di sini:
 * tidak ada nilai yang diambil dari luar diam-diam (session, waktu
 * sistem, konfigurasi global). Karena itu mesinnya deterministik:
 * masukan sama -> keluaran sama.
 */
final class TaxCalculationRequest
{
    /** @var array<string, mixed> */
    public readonly array $konteksAgregasi;

    /** Nilai dasar pajak, dinormalisasi ke skala uang. */
    public readonly string $nilaiDasar;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $eventId,
        public readonly string $jenisPajak,
        public readonly string $kategoriPajak,
        mixed $nilaiDasar,
        public readonly string $tanggalEkonomi, public readonly string $dihitungPada,
        public readonly string $mataUang = 'IDR',
        public readonly ?int $versiKebijakan = null,
        array $konteksAgregasi = [],
    ) {
        foreach ([
            'tenant' => $this->tenantId,
            'event' => $this->eventId,
            'jenis pajak' => $this->jenisPajak,
            'kategori pajak' => $this->kategoriPajak,
        ] as $label => $nilai) {
            if (trim($nilai) === '') {
                throw new InvalidArgumentException(sprintf('Identitas %s tidak boleh kosong.', $label));
            }
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->tanggalEkonomi)) {
            throw new InvalidArgumentException(sprintf(
                'Tanggal ekonomi harus berformat YYYY-MM-DD, "%s" diberikan.',
                $this->tanggalEkonomi,
            ));
        }

        if (trim($this->dihitungPada) === '') {
            throw new InvalidArgumentException('Waktu perhitungan tidak boleh kosong.');
        }

        if (trim($this->mataUang) === '') {
            throw new InvalidArgumentException('Mata uang tidak boleh kosong.');
        }

        if ($this->versiKebijakan !== null && $this->versiKebijakan < 1) {
            throw new InvalidArgumentException('Versi kebijakan minimal 1.');
        }

        $this->nilaiDasar = TaxAngka::uang($nilaiDasar, 'nilai dasar pajak');
        $this->konteksAgregasi = $konteksAgregasi;
    }
}
