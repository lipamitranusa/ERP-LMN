<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditException;
use App\Models\CustomerCredit;

/**
 * Protokol kunci baris header kewajiban kredit pelanggan.
 *
 * ## Kenapa hanya satu jalur index
 *
 * InnoDB menyimpan baris `customer_credit` di dua index: primary key
 * (`id`) dan index unik `(lembaga_id, faskes_id)`. `SELECT ... FOR UPDATE`
 * lewat primary key mengunci catatan *clustered*; lewat index unik ia
 * mengunci catatan index unik **lebih dahulu**, baru catatan *clustered*.
 *
 * Kalau satu transaksi mengunci baris itu lewat primary key dan transaksi
 * lain lewat index unik, keduanya memegang catatan berbeda untuk baris yang
 * sama — lalu masing-masing menunggu catatan yang dipegang yang lain.
 * Hasilnya deadlock, bukan sekadar penantian: siklusnya tertutup dan
 * InnoDB memutar balik salah satu transaksi.
 *
 * Jadi jalur index harus **satu** untuk semua jalur yang mengunci header.
 * Yang dipakai adalah index unik `(lembaga_id, faskes_id)` — sama dengan
 * yang dipakai `CustomerCreditPostingService`, jadi posting dan jalur lain
 * tidak pernah memegang dua catatan berbeda untuk baris yang sama.
 *
 * ## Urutan kunci
 *
 * Header → invoice → reservasi. Semua jalur yang menyentuh ketiga baris
 * itu memakai urutan tersebut, supaya tidak ada inversi
 * header→invoice vs invoice→header.
 *
 * ## Faskes belum teridentifikasi
 *
 * Header tanpa `faskes_id` ("dana belum teridentifikasi") tidak punya
 * pasangan index unik yang bisa dipakai — `NULL` tidak dianggap sama oleh
 * index unik MySQL. Header seperti itu dikunci lewat primary key. Jalur
 * yang boleh menangani dana seperti itu diblokir lebih dulu, jadi tidak ada
 * jalur lain yang akan mengunci index uniknya.
 */
class CustomerCreditLockService
{
    /**
     * Pelanggan pemilik header — dibaca **di luar** transaksi.
     *
     * Nilainya dipakai sebagai kunci index unik saat header dikunci.
     * `faskes_id` tidak pernah berubah setelah header dibuat, jadi dibaca
     * di luar transaksi tetap aman.
     */
    public function faskesId(string $lembagaId, string $customerCreditId): ?string
    {
        $faskesId = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereKey($customerCreditId)
            ->value('faskes_id');

        return $faskesId === null ? null : (string) $faskesId;
    }

    /**
     * Kunci baris header dan pastikan baris itu milik pelanggan yang
     * diminta.
     *
     * @param  string|null  $faskesId  hasil `faskesId()`, dibaca di luar transaksi
     *
     * @throws CustomerCreditException
     */
    public function kunci(
        string $lembagaId,
        string $customerCreditId,
        ?string $faskesId,
    ): CustomerCredit {
        $header = ($faskesId === null || $faskesId === '')
            ? CustomerCredit::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->whereKey($customerCreditId)
                ->lockForUpdate()
                ->first()
            : CustomerCredit::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->where('faskes_id', $faskesId)
                ->lockForUpdate()
                ->first();

        if (! $header || (string) $header->id !== $customerCreditId) {
            throw new CustomerCreditException(
                'Saldo kewajiban kredit pelanggan tidak ditemukan pada tenant yang diminta.'
            );
        }

        return $header;
    }

    /**
     * Kunci baris header berdasarkan pelanggan (faskes).
     *
     * Dipakai jalur settlement: settlement tidak selalu tahu *header*
     * pelanggan mana yang terbuka, dan membukanya di sini akan melanggar
     * aturan "header tidak dibuat di jalur selain posting".
     *
     * Kalau baris belum ada, tidak dikunci apa pun — belum ada alokasi
     * kredit pelanggan yang bisa menunjuk pelanggan itu, jadi tidak ada
     * jalur lain yang mengunci header yang sama sebelum mengunci invoice.
     */
    public function kunciPelanggan(string $lembagaId, string $faskesId): ?CustomerCredit
    {
        if ($faskesId === '') {
            return null;
        }

        return CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('faskes_id', $faskesId)
            ->lockForUpdate()
            ->first();
    }
}
