<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditCoaMappingException;
use App\Models\Coa;
use App\Models\Lembaga;

/**
 * Resolver akun kendali kewajiban kredit pelanggan — **fail-closed**.
 *
 * Akun kendali customer credit ditentukan **per tenant** lewat
 * `lembaga.customer_credit_liability_coa_id` (M-12). Resolver ini adalah
 * satu-satunya jalan menuju akun tersebut, dan ia **tidak pernah**
 * fallback:
 *
 *   - tidak ada fallback ke `2106` (AC-3) maupun `2109` (AC-4);
 *   - tidak ada fallback ke akun kewajiban lain, ke akun bank's default,
 *     atau ke akun milik tenant lain;
 *   - tidak ada fallback ke `session('lembaga_id')` — tenant selalu
 *     disebutkan eksplisit oleh pemanggil. Resolver yang diam-diam memakai
 *     session akan menulis kewajiban pelanggan ke tenant yang salah.
 *
 * Pemetaan yang hilang, tidak aktif, lintas tenant, atau salah klasifikasi
 * **menolak** operasi, bukan mencari akun pengganti (AC-9).
 *
 * ## Batas pemetaan terhadap riwayat
 *
 * Resolver ini hanya dipakai ketika jurnal **baru** dibuat. Mutasi lama
 * merujuk ke jurnal masing-masing, dan jurnal merujuk ke `coa_id` saat
 * ditulis. Maka memetakan ulang akun kendali **tidak** mengubah
 * interpretasi akuntansi mutasi yang sudah diposting — saldo historis
 * tetap terikat pada akun yang dipakai saat itu.
 *
 * Aturan yang berlaku untuk pemetaan ulang:
 *
 *   - Akun baru harus tetap milik tenant yang sama, aktif, ber`jenis`
 *     kewajiban lancar, dan ber`kelompok` kredit.
 *   - Akun `2106` dan `2109` tetap dilarang.
 *   - Pemetaan ulang **tidak boleh** dilakukan pada periode yang sudah
 *     tutup tanpa persetujuan akuntan (ADR-20) — di luar cakupan batch ini.
 *   - Setelah pemetaan diubah, selisih antara saldo subledger lama dan
 *     saldo akun kendali baru adalah **temuan rekonsiliasi** yang harus
 *     diinvestigasi, bukan hal yang boleh ditimpa otomatis.
 */
class CustomerCreditCoaResolver
{
    /**
     * Kode akun yang dilarang dipakai untuk kewajiban kredit pelanggan.
     *
     * `307` (Utang Operasional) punya arti lain dalam master akuntansi —
     * memakainya otomatis berarti membukukan kewajiban pelanggan ke akun
     * yang tidak dipilih akuntan. Kode lama `2106` (Pendapatan Diterima
     * Dimuka) juga dilarang karena posnya sudah tidak ada di master baru.
     */
    public const KODE_DILARANG = ['307', '2106', '2109'];

    /** Klasifikasi akun kendali yang disetujui. */
    public const JENIS_WAJIB = Coa::JENIS_KEWAJIBAN_LANCAR;

    /** Kelompok saldo normal yang disetujui. */
    public const KELOMPOK_WAJIB = Coa::KELOMPOK_KREDIT;

    /**
     * Akun kendali untuk satu tenant.
     *
     * @throws CustomerCreditCoaMappingException bila pemetaan tidak ada
     *                                           atau tidak bisa dipakai.
     */
    public function resolve(string $lembagaId): Coa
    {
        if (trim($lembagaId) === '') {
            throw new CustomerCreditCoaMappingException(
                'Konteks lembaga tidak dapat ditentukan, akun kewajiban kredit pelanggan tidak dapat dipakai. '
                .'Tenant wajib disebutkan eksplisit.'
            );
        }

        $lembaga = Lembaga::find($lembagaId);

        if (! $lembaga) {
            throw new CustomerCreditCoaMappingException(
                'Lembaga tidak ditemukan, akun kewajiban kredit pelanggan tidak dapat dipakai.'
            );
        }

        return $this->resolveFromLembaga($lembaga);
    }

    /**
     * Akun kendali dari objek lembaga yang sudah dimuat.
     *
     * @throws CustomerCreditCoaMappingException
     */
    public function resolveFromLembaga(Lembaga $lembaga): Coa
    {
        $coaId = $lembaga->customer_credit_liability_coa_id;

        if (empty($coaId)) {
            throw new CustomerCreditCoaMappingException(
                'Akun kewajiban kredit pelanggan belum dipetakan untuk lembaga ini. '
                .'Tentukan akun kendali pada pengaturan lembaga terlebih dahulu. '
                .'Tidak ada akun pengganti yang dipakai otomatis.'
            );
        }

        $coa = Coa::withoutGlobalScope('lembaga')->find($coaId);

        if (! $coa) {
            throw new CustomerCreditCoaMappingException(
                'Akun kendali kewajiban kredit pelanggan yang dipetakan tidak ditemukan. '
                .'Operasi ditolak sampai pemetaan diperbaiki.'
            );
        }

        if (! $coa->is_aktif) {
            throw new CustomerCreditCoaMappingException(sprintf(
                'Akun %s (%s) yang dipetakan sebagai akun kewajiban kredit pelanggan tidak aktif. '
                .'Operasi ditolak sampai pemetaan diperbaiki.',
                $coa->kode,
                $coa->nama,
            ));
        }

        if ($coa->lembaga_id === null || (string) $coa->lembaga_id !== (string) $lembaga->id) {
            throw new CustomerCreditCoaMappingException(
                'Akun yang dipetakan sebagai akun kewajiban kredit pelanggan bukan milik lembaga ini. '
                .'Operasi ditolak sampai pemetaan diperbaiki.'
            );
        }

        if ($coa->jenis !== self::JENIS_WAJIB) {
            throw new CustomerCreditCoaMappingException(sprintf(
                'Akun %s (%s) yang dipetakan sebagai akun kewajiban kredit pelanggan ber`jenis` "%s", '
                .'bukan "%s". Operasi ditolak sampai pemetaan diperbaiki.',
                $coa->kode,
                $coa->nama,
                (string) $coa->jenis,
                self::JENIS_WAJIB,
            ));
        }

        if ($coa->kelompok !== self::KELOMPOK_WAJIB) {
            throw new CustomerCreditCoaMappingException(sprintf(
                'Akun %s (%s) yang dipetakan sebagai akun kewajiban kredit pelanggan ber`kelompok` "%s", '
                .'bukan "%s". Operasi ditolak sampai pemetaan diperbaiki.',
                $coa->kode,
                $coa->nama,
                (string) $coa->kelompok,
                self::KELOMPOK_WAJIB,
            ));
        }

        if (in_array((string) $coa->kode, self::KODE_DILARANG, true)) {
            throw new CustomerCreditCoaMappingException(sprintf(
                'Kode akun %s dilarang dipakai sebagai akun kewajiban kredit pelanggan. '
                .'Operasi ditolak.',
                (string) $coa->kode,
            ));
        }

        return $coa;
    }

    /**
     * Apakah pemetaan tenant bisa dipakai — untuk tampilan, bukan untuk
     * pencatatan. Tidak melempar exception.
     */
    public function pemetaanValid(string $lembagaId): bool
    {
        try {
            $this->resolve($lembagaId);

            return true;
        } catch (CustomerCreditCoaMappingException) {
            return false;
        }
    }
}
