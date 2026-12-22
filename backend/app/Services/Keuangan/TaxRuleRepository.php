<?php

namespace App\Services\Keuangan;

use App\Exceptions\TaxRuleOverlapException;

/**
 * Penyimpanan aturan pajak.
 *
 * Kontrak ini sengaja **tidak** terikat ke database: mesin pajak yang
 * dipakai pada batch ini berjalan di atas implementasi in-memory, dan
 * penyimpanan persisten yang memadai hanya berupa **proposal** (lihat
 * `UNIFIED_TAX_ENGINE_AND_CONFIGURATION_REPORT.md`). Alasannya: tabel yang
 * ada (`konfigurasi_pajak`) tidak punya status siklus hidup, versi
 * aturan, kategori pajak, maupun rujukan bukti — memakainya sebagai
 * registry kebijakan pajak akan mengubah maknanya diam-diam.
 *
 * Implementasi harus menegakkan aturan berikut:
 *
 *   - satu tenant + jenis + kategori + satu periode = satu versi aturan;
 *   - aturan yang sudah `retired` tidak lagi menempati periodenya.
 */
interface TaxRuleRepository
{
    /**
     * Simpan (atau ganti) aturan.
     *
     * @throws TaxRuleOverlapException bila rentang tanggal
     *                                 berlaku tumpang tindih
     *                                 dengan versi lain yang
     *                                 masih hidup.
     */
    public function simpan(TaxRule $rule): void;

    public function cari(string $ruleId): ?TaxRule;

    /**
     * Semua aturan untuk kombinasi tenant + jenis + kategori tertentu,
     * apa pun statusnya.
     *
     * @return array<int, TaxRule>
     */
    public function untuk(string $tenantId, string $jenisPajak, string $kategoriPajak): array;
}
