<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditPostingException;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\JurnalUmum;
use App\Models\KategoriJurnal;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Posting mutasi kewajiban kredit pelanggan.
 *
 * Setiap mutasi yang diposting **wajib** punya satu jurnal umum yang
 * valid dan seimbang — termasuk mutasi yang hanya membawa saldo ke `0`.
 * Tidak ada mutasi "belum diposting" pada model ini: kolom
 * `jurnal_umum_id` tidak boleh NULL (M-7), dan layanan ini tidak pernah
 * membuat mutasi tanpa jurnal.
 *
 * ## Aturan yang dijaga
 *
 *   - **Tenant eksplisit.** Setiap panggilan menyebutkan `lembaga_id`.
 *     Tidak ada fallback ke session.
 *   - **Idempotensi per tenant.** Kunci idempotensi unik per
 *     `(lembaga_id, idempotency_key)`. Peristiwa yang sama yang diulang
 *     mengembalikan hasil yang sama; peristiwa yang sama dengan payload
 *     keuangan berbeda **ditolak**.
 *   - **Arsitektur uang eksak.** Seluruh nominal dihitung dengan BCMath
 *     dan disimpan sebagai string desimal. Tidak ada `float` di jalur ini.
 *   - **Satu transaksi.** Header saldo, jurnal, detail jurnal, mutasi, dan
 *     pembaruan saldo terjadi dalam satu transaksi. Kegagalan di satu
 *     langkah membatalkan semuanya.
 *   - **Saldo tidak boleh negatif.** Mutasi `arah = kurang` yang akan
 *     membuat saldo pelanggan negatif ditolak.
 *   - **Tidak ada saldo yang ditulis manual.** Saldo hanya boleh
 *     diperbarui oleh layanan ini, sebagai bagian dari mutasinya.
 *
 * ## Urutan kunci (dokumentasi)
 *
 * Agar dua posting bersamaan tidak saling menyalip, kunci diambil dalam
 * urutan yang tetap:
 *
 *   1. `customer_credit` — baris header pelanggan (kunci baris);
 *   2. `periode_tutup` — baris periode (kunci baris, lewat
 *      `PeriodeTutupService::assertTerbukaDenganLock()`);
 *   3. `jurnal_nomor_urut` — urutan nomor jurnal (dikelola
 *      `JurnalNomorService`).
 *
 * Langkah 2 dan 3 dijalankan `JurnalTepatService`, di dalam transaksi yang
 * sama.
 *
 * Urutan ini konsisten dengan jalur jurnal yang sudah ada (periode →
 * nomor), sehingga tidak ada siklus kunci antara posting customer credit
 * dan posting settlement/akrual.
 */
class CustomerCreditPostingService
{
    /**
     * `ref_type` jurnal mutasi customer credit.
     *
     * `ref_id` adalah id mutasi itu sendiri — bukan id invoice — supaya
     * pasangan `(ref_type, ref_id)` benar-benar mengidentifikasi satu
     * peristiwa ekonomi dan tidak bentrok dengan jurnal lain untuk
     * invoice yang sama.
     */
    public const REF_TYPE_JURNAL = 'customer_credit_mutation';

    /** Tipe mutasi yang diizinkan. */
    public const TIPE_TERIMA = CustomerCreditMutation::TIPE_TERIMA;

    public const TIPE_TAHAN = CustomerCreditMutation::TIPE_TAHAN;

    public const TIPE_ALOKASI = CustomerCreditMutation::TIPE_ALOKASI;

    public const TIPE_REFUND = CustomerCreditMutation::TIPE_REFUND;

    public const TIPE_KOREKSI = CustomerCreditMutation::TIPE_KOREKSI;

    public const TIPE_PEMBATALAN = CustomerCreditMutation::TIPE_PEMBATALAN;

    public function __construct(
        private JurnalTepatService $jurnalTepat,
    ) {}

    /**
     * Catat satu mutasi customer credit beserta jurnalnya.
     *
     * @param  array<int, array{coa_id: string, debit: string, kredit: string, keterangan?: string|null}>  $barisJurnal
     * @return array{mutasi: CustomerCreditMutation, jurnal: JurnalUmum, dibuat: bool}
     *
     * @throws CustomerCreditPostingException
     * @throws CustomerCreditBlockedException
     */
    public function posting(
        string $lembagaId,
        string $tipe,
        string $arah,
        string $nominal,
        string $idempotencyKey,
        string $sourceType,
        string $sourceId,
        array $barisJurnal,
        ?string $faskesId = null,
        ?string $invoiceId = null,
        ?string $userId = null,
        ?string $catatan = null,
        ?Carbon $tanggal = null,
    ): array {
        $lembagaId = trim($lembagaId);

        if ($lembagaId === '') {
            throw new CustomerCreditPostingException(
                'Tenant wajib disebutkan eksplisit, mutasi customer credit tidak dapat diposting.'
            );
        }

        if ($faskesId === null || trim($faskesId) === '') {
            throw new CustomerCreditBlockedException(
                'Dana belum teridentifikasi belum boleh diposting sebagai kewajiban kredit pelanggan. '
                .'Akun untuk dana belum teridentifikasi belum diputuskan, sehingga jalur ini diblokir.'
            );
        }

        $this->assertTipeValid($tipe);
        $this->assertArahValid($arah);
        $this->assertSourceTypeValid($sourceType);

        $nominal = Desimal::dari($nominal, 'nominal mutasi');

        if (! Desimal::lebihBesar($nominal, Desimal::nol())) {
            throw new CustomerCreditPostingException(
                'Nominal mutasi customer credit harus lebih besar dari nol.'
            );
        }

        if (trim($idempotencyKey) === '') {
            throw new CustomerCreditPostingException(
                'Kunci idempotensi mutasi customer credit tidak boleh kosong.'
            );
        }

        if (trim($sourceId) === '') {
            throw new CustomerCreditPostingException(
                'Peristiwa sumber mutasi customer credit wajib punya pengenal yang stabil.'
            );
        }

        $baris = $this->jurnalTepat->normalisasi($barisJurnal, 'mutasi customer credit');
        $totalDebit = $this->jurnalTepat->totalSisi($baris, 'debit');
        $totalKredit = $this->jurnalTepat->totalSisi($baris, 'kredit');

        if (! Desimal::samaDengan($totalDebit, $totalKredit)) {
            throw new CustomerCreditPostingException(sprintf(
                'Jurnal mutasi customer credit tidak seimbang: debit=%s kredit=%s.',
                $totalDebit,
                $totalKredit,
            ));
        }

        if (! Desimal::lebihBesar($totalDebit, Desimal::nol())) {
            throw new CustomerCreditPostingException(
                'Jurnal mutasi customer credit tidak boleh bernilai nol.'
            );
        }

        $tanggal = ($tanggal ?? now())->copy()->startOfDay();

        try {
            // Tiga percobaan. Deadlock dan serialization failure adalah
            // konflik sesaat antar proses — bukan kegagalan bisnis. MySQL
            // membatalkan seluruh transaksi ketika terjadi deadlock, jadi
            // percobaan ulang hanya mungkin di level transaksi terluar.
            return DB::transaction(function () use (
                $lembagaId, $faskesId, $tipe, $arah, $nominal, $idempotencyKey,
                $sourceType, $sourceId, $baris, $totalDebit, $totalKredit,
                $invoiceId, $userId, $catatan, $tanggal,
            ) {
                // Kunci header dulu, baru cek idempotensi.
                //
                // Urutannya penting. Kalau idempotensi dicek **sebelum**
                // kunci diambil, dua proses yang memposting peristiwa yang
                // sama bisa sama-sama melihat "belum ada" lalu sama-sama
                // membuat mutasi. Yang menang hanya index unique, dan itu
                // berakhir sebagai error database — bukan sebagai hasil
                // idempotent.
                //
                // Setelah kunci header diambil, semua posting untuk pelanggan
                // yang sama sudah terserialisasi, sehingga pemeriksaan
                // idempotensi di bawah ini melihat mutasi yang baru saja
                // di-commit proses lain.
                $header = $this->kunciHeader($lembagaId, $faskesId);

                // Idempotensi: peristiwa yang sama sudah pernah diposting?
                $ada = $this->cariMutasi($lembagaId, $idempotencyKey);

                if ($ada) {
                    $this->assertPayloadSama($ada, $tipe, $arah, $nominal, $sourceType, $sourceId, $totalDebit, $totalKredit);

                    return [
                        'mutasi' => $ada,
                        'jurnal' => $this->jurnalMilikMutasi($ada),
                        'dibuat' => false,
                    ];
                }

                $saldoSebelum = Desimal::dari((string) $header->saldo, 'saldo pelanggan');
                $saldoSesudah = $arah === CustomerCreditMutation::ARAH_TAMBAH
                    ? Desimal::tambah($saldoSebelum, $nominal)
                    : Desimal::kurang($saldoSebelum, $nominal);

                if (Desimal::lebihKecil($saldoSesudah, Desimal::nol())) {
                    throw new CustomerCreditPostingException(sprintf(
                        'Saldo kewajiban kredit pelanggan tidak cukup: tersedia %s, diminta %s. '
                        .'Saldo pelanggan tidak boleh menjadi negatif.',
                        $saldoSebelum,
                        $nominal,
                    ));
                }

                $mutasiId = (string) Str::uuid();

                $jurnal = $this->buatJurnal(
                    lembagaId: $lembagaId,
                    mutasiId: $mutasiId,
                    tanggal: $tanggal,
                    keterangan: $catatan ?: 'Mutasi kewajiban kredit pelanggan',
                    baris: $baris,
                    totalDebit: $totalDebit,
                    totalKredit: $totalKredit,
                    userId: $userId,
                );

                $mutasi = new CustomerCreditMutation;
                $mutasi->forceFill([
                    'id' => $mutasiId,
                    'lembaga_id' => $lembagaId,
                    'customer_credit_id' => $header->id,
                    'tipe' => $tipe,
                    'arah' => $arah,
                    'nominal' => $nominal,
                    'saldo_sebelum' => $saldoSebelum,
                    'saldo_setelah' => $saldoSesudah,
                    'idempotency_key' => $idempotencyKey,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'invoice_id' => $invoiceId,
                    'jurnal_umum_id' => $jurnal->id,
                    'catatan' => $catatan,
                ]);
                $mutasi->save();

                $header->forceFill([
                    'saldo' => $saldoSesudah,
                    'status' => Desimal::samaDengan($saldoSesudah, Desimal::nol())
                        ? CustomerCredit::STATUS_NOL
                        : CustomerCredit::STATUS_AKTIF,
                ])->save();

                Log::info('customer_credit.mutasi_diposting', [
                    'mutasi_id' => $mutasi->id,
                    'jurnal_id' => $jurnal->id,
                    'lembaga_id' => $lembagaId,
                    'tipe' => $tipe,
                    'arah' => $arah,
                    'nominal' => $nominal,
                    'saldo_setelah' => $saldoSesudah,
                ]);

                return [
                    'mutasi' => $mutasi,
                    'jurnal' => $jurnal,
                    'dibuat' => true,
                ];
            }, 3);
        } catch (QueryException $e) {
            // Balapan idempotensi: permintaan lain mem-posting peristiwa yang
            // sama lebih dulu dan unique index menolak insert ini. Yang
            // sebenarnya terjadi adalah "sudah dikerjakan" — bukan kegagalan.
            $ada = $this->cariMutasi($lembagaId, $idempotencyKey);

            if ($ada) {
                $this->assertPayloadSama($ada, $tipe, $arah, $nominal, $sourceType, $sourceId, $totalDebit, $totalKredit);

                return [
                    'mutasi' => $ada,
                    'jurnal' => $this->jurnalMilikMutasi($ada),
                    'dibuat' => false,
                ];
            }

            throw $e;
        }
    }

    /**
     * Jurnal milik sebuah mutasi.
     *
     * Global scope tenant pada `JurnalUmum` berbasis session, jadi pencarian
     * di sini harus tanpa scope — tenant yang benar sudah dijamin oleh
     * `lembaga_id` mutasi.
     */
    private function jurnalMilikMutasi(CustomerCreditMutation $mutasi): ?JurnalUmum
    {
        if (empty($mutasi->jurnal_umum_id)) {
            return null;
        }

        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('id', $mutasi->jurnal_umum_id)
            ->first();
    }

    /**
     * Mutasi dengan kunci idempotensi tertentu pada satu tenant.
     */
    public function cariMutasi(string $lembagaId, string $idempotencyKey): ?CustomerCreditMutation
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    /**
     * Kunci baris header saldo pelanggan — buat bila belum ada.
     *
     * Header dikunci **lebih dulu** (urutan kunci #1) sehingga perhitungan
     * saldo sebelum/sesudah tidak berlomba dengan posting lain untuk
     * pelanggan yang sama.
     */
    private function kunciHeader(string $lembagaId, string $faskesId): CustomerCredit
    {
        $header = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('faskes_id', $faskesId)
            ->lockForUpdate()
            ->first();

        if ($header) {
            return $header;
        }

        try {
            // Pembuatan header dijalankan di dalam transaksi **nested**.
            // Di PostgreSQL, error di dalam transaksi membuat seluruh
            // transaksi tidak bisa dipakai lagi; savepoint (yang dibuat
            // transaksi nested) mengembalikan transaksi ke keadaan yang
            // bisa dipakai, sehingga baris yang dibuat proses lain masih
            // bisa dibaca di bawah.
            $header = DB::transaction(function () use ($lembagaId, $faskesId) {
                $header = new CustomerCredit;
                $header->forceFill([
                    'lembaga_id' => $lembagaId,
                    'faskes_id' => $faskesId,
                    'saldo' => Desimal::nol(),
                    'status' => CustomerCredit::STATUS_AKTIF,
                ]);

                $header->save();

                return $header;
            });

            return $header;
        } catch (QueryException $e) {
            // Dua permintaan bersamaan membuat header yang sama; unique
            // index (lembaga_id, faskes_id) menolak yang kedua. Baris yang
            // dibuat permintaan lain dipakai setelah dikunci.
            $ada = CustomerCredit::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->where('faskes_id', $faskesId)
                ->lockForUpdate()
                ->first();

            if (! $ada) {
                throw $e;
            }

            return $ada;
        }
    }

    /**
     * Buat jurnal umum seimbang untuk mutasi.
     *
     * Nominal dihitung dan disimpan sebagai string desimal — tidak pernah
     * lewat `float`. Penomoran jurnal memakai `JurnalNomorService` sehingga
     * jaminan penomoran atomik Batch B tetap berlaku.
     *
     * @param  array<int, array{coa_id: string, debit: string, kredit: string, keterangan?: string|null}>  $baris
     */
    private function buatJurnal(
        string $lembagaId,
        string $mutasiId,
        Carbon $tanggal,
        string $keterangan,
        array $baris,
        string $totalDebit,
        string $totalKredit,
        ?string $userId,
    ): JurnalUmum {
        return $this->jurnalTepat->buat(
            lembagaId: $lembagaId,
            tanggal: $tanggal,
            kategoriJenis: KategoriJurnal::JENIS_ADJUSTMENT,
            keterangan: $keterangan,
            refType: self::REF_TYPE_JURNAL,
            refId: $mutasiId,
            userId: $userId,
            details: $baris,
            aksiAudit: 'customer_credit.jurnal_created',
            dataAudit: [
                'ref_type' => self::REF_TYPE_JURNAL,
                'ref_id' => $mutasiId,
                'total_debit' => $totalDebit,
                'total_kredit' => $totalKredit,
            ],
            label: 'mutasi customer credit',
        );
    }

    /**
     * Peristiwa yang sama dengan payload keuangan berbeda **ditolak**.
     *
     * Diam-diam mengembalikan hasil yang berbeda membuat pemanggil believes
     * pembayarannya sudah tercatat padahal tidak.
     */
    private function assertPayloadSama(
        CustomerCreditMutation $ada,
        string $tipe,
        string $arah,
        string $nominal,
        string $sourceType,
        string $sourceId,
        string $totalDebit,
        string $totalKredit,
    ): void {
        $bentrok = [];

        if ($ada->tipe !== $tipe) {
            $bentrok[] = sprintf('tipe "%s" vs "%s"', (string) $ada->tipe, $tipe);
        }

        if ($ada->arah !== $arah) {
            $bentrok[] = sprintf('arah "%s" vs "%s"', (string) $ada->arah, $arah);
        }

        if (! Desimal::samaDengan((string) $ada->nominal, $nominal)) {
            $bentrok[] = sprintf('nominal %s vs %s', (string) $ada->nominal, $nominal);
        }

        if ($ada->source_type !== $sourceType) {
            $bentrok[] = sprintf('source_type "%s" vs "%s"', (string) $ada->source_type, $sourceType);
        }

        if ((string) $ada->source_id !== (string) $sourceId) {
            $bentrok[] = sprintf('source_id "%s" vs "%s"', (string) $ada->source_id, $sourceId);
        }

        $jurnal = $this->jurnalMilikMutasi($ada);

        if ($jurnal && ! Desimal::samaDengan((string) $jurnal->total_debit, $totalDebit)) {
            $bentrok[] = sprintf('total debit jurnal %s vs %s', (string) $jurnal->total_debit, $totalDebit);
        }

        if ($bentrok !== []) {
            throw new CustomerCreditPostingException(
                'Peristiwa yang sama sudah pernah diposting dengan payload keuangan yang berbeda: '
                .implode('; ', $bentrok)
                .'. Posting kedua ditolak.'
            );
        }
    }

    private function assertTipeValid(string $tipe): void
    {
        $tipeValid = [
            self::TIPE_TERIMA,
            self::TIPE_TAHAN,
            self::TIPE_ALOKASI,
            self::TIPE_REFUND,
            self::TIPE_KOREKSI,
            self::TIPE_PEMBATALAN,
        ];

        if (! in_array($tipe, $tipeValid, true)) {
            throw new CustomerCreditPostingException(sprintf(
                'Tipe mutasi customer credit "%s" tidak dikenal.',
                $tipe,
            ));
        }
    }

    private function assertArahValid(string $arah): void
    {
        if (! in_array($arah, [CustomerCreditMutation::ARAH_TAMBAH, CustomerCreditMutation::ARAH_KURANG], true)) {
            throw new CustomerCreditPostingException(sprintf(
                'Arah mutasi customer credit "%s" tidak dikenal.',
                $arah,
            ));
        }
    }

    private function assertSourceTypeValid(string $sourceType): void
    {
        $sumberValid = [
            CustomerCreditMutation::SOURCE_INVOICE,
            CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN,
            CustomerCreditMutation::SOURCE_REFUND_REQUEST,
            CustomerCreditMutation::SOURCE_SETTLEMENT,
            CustomerCreditMutation::SOURCE_KOREKSI,
            CustomerCreditMutation::SOURCE_RESERVASI,
            CustomerCreditMutation::SOURCE_RESERVASI_REFUND,
        ];

        if (! in_array($sourceType, $sumberValid, true)) {
            throw new CustomerCreditPostingException(sprintf(
                'Sumber peristiwa mutasi customer credit "%s" tidak dikenal.',
                $sourceType,
            ));
        }
    }
}
