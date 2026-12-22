<?php

namespace App\Services\Keuangan;

use App\Exceptions\TaxRuleActivationException;
use InvalidArgumentException;

/**
 * Satu versi aturan pajak milik satu tenant.
 *
 * Aturan bersifat **immutable**: perubahan tarif, rentang tanggal, atau
 * status menghasilkan objek baru. Riwayat versi yang sudah pernah
 * dipakai tidak pernah ditulis ulang, sehingga hasil pajak yang sudah
 * diposting tetap bisa ditelusuri ke aturan yang memproduksinya.
 *
 * Siklus hidup:
 *
 *   draft    → usulan; belum ada bukti yang diinspeksi.
 *   verified → bukti sudah diinspeksi; belum ada otorisasi aktivasi.
 *   active   → boleh dipakai menghitung pajak.
 *   retired  → tidak berlaku lagi; disimpan untuk jejak audit.
 *
 * Tidak ada tarif bawaan di kelas ini. Aturan selalu datang dari
 * luar (repository) lengkap dengan bukti dan otorisasinya.
 */
final class TaxRule
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_RETIRED = 'retired';

    /** Pembulatan dilakukan sekali pada total, bukan per komponen bracket. */
    public const LINGKUP_PEMBULATAN_TOTAL = 'total';

    /** Setiap komponen bracket dibulatkan sendiri lalu dijumlahkan. */
    public const LINGKUP_PEMBULATAN_PER_KOMPONEN = 'per_komponen';

    /**
     * Persentase basis kena pajak (mis. 50 berarti 50% dari nilai dasar).
     * Dinormalisasi ke skala tarif supaya perbandingan selalu eksak.
     */
    public readonly string $dasarPersen;

    /**
     * @param  array<int, TaxBracket>  $brackets
     */
    public function __construct(
        public readonly string $id,
        public readonly string $tenantId,
        public readonly string $jenisPajak,
        public readonly string $kategoriPajak,
        public readonly int $versi,
        public readonly string $status,
        public readonly string $berlakuSejak,
        public readonly ?string $berlakuSAMPAI,
        public readonly array $brackets,
        string $dasarPersen,
        public readonly string $modePembulatan,
        public readonly int $skalaPembulatan,
        public readonly string $lingkupPembulatan,
        public readonly string $mataUang,
        public readonly ?string $evidenceReference,
        public readonly ?string $authorizedBy,
        public readonly ?string $authorizedAt,
        public readonly ?string $catatan = null,
    ) {
        if (trim($this->id) === '') {
            throw new InvalidArgumentException('Id aturan pajak tidak boleh kosong.');
        }

        if (trim($this->tenantId) === '') {
            throw new InvalidArgumentException('Tenant aturan pajak tidak boleh kosong.');
        }

        if (trim($this->jenisPajak) === '') {
            throw new InvalidArgumentException('Jenis pajak tidak boleh kosong.');
        }

        if (trim($this->kategoriPajak) === '') {
            throw new InvalidArgumentException('Kategori pajak tidak boleh kosong.');
        }

        if ($this->versi < 1) {
            throw new InvalidArgumentException('Versi aturan pajak minimal 1.');
        }

        if (! in_array($this->status, [
            self::STATUS_DRAFT,
            self::STATUS_VERIFIED,
            self::STATUS_ACTIVE,
            self::STATUS_RETIRED,
        ], true)) {
            throw new InvalidArgumentException(sprintf('Status aturan pajak "%s" tidak dikenal.', $this->status));
        }

        self::assertTanggal($this->berlakuSejak, 'berlaku sejak');

        if ($this->berlakuSAMPAI !== null) {
            self::assertTanggal($this->berlakuSAMPAI, 'berlaku sampai');

            if (self::bandingTanggal($this->berlakuSAMPAI, $this->berlakuSejak) < 0) {
                throw new InvalidArgumentException('Tanggal berakhir tidak boleh lebih awal dari tanggal mulai.');
            }
        }

        if ($this->brackets === []) {
            throw new InvalidArgumentException('Aturan pajak wajib punya minimal satu bracket.');
        }

        if (! in_array($this->lingkupPembulatan, [
            self::LINGKUP_PEMBULATAN_TOTAL,
            self::LINGKUP_PEMBULATAN_PER_KOMPONEN,
        ], true)) {
            throw new InvalidArgumentException(sprintf(
                'Lingkup pembulatan "%s" tidak dikenal.',
                $this->lingkupPembulatan,
            ));
        }

        if (! in_array($this->modePembulatan, [
            TaxAngka::MOD_HALF_UP,
            TaxAngka::MOD_HALF_EVEN,
            TaxAngka::MOD_DOWN,
            TaxAngka::MOD_UP,
        ], true)) {
            throw new InvalidArgumentException(sprintf(
                'Mode pembulatan "%s" tidak dikenal.',
                $this->modePembulatan,
            ));
        }

        if ($this->skalaPembulatan < 0 || $this->skalaPembulatan > TaxAngka::SCALA_TARIF) {
            throw new InvalidArgumentException(sprintf(
                'Skala pembulatan %d di luar rentang yang didukung (0-%d).',
                $this->skalaPembulatan,
                TaxAngka::SCALA_TARIF,
            ));
        }

        if (trim($this->mataUang) === '') {
            throw new InvalidArgumentException('Mata uang aturan pajak tidak boleh kosong.');
        }

        // Normalisasi basis persentase supaya perbandingan selalu eksak.
        $this->dasarPersen = TaxAngka::tarif($dasarPersen, 'dasar pajak');
    }

    /**
     * Apakah aturan ini berlaku pada tanggal tertentu.
     */
    public function berlakuPada(string $tanggal): bool
    {
        self::assertTanggal($tanggal, 'tanggal');

        if (self::bandingTanggal($tanggal, $this->berlakuSejak) < 0) {
            return false;
        }

        if ($this->berlakuSAMPAI === null) {
            return true;
        }

        return self::bandingTanggal($tanggal, $this->berlakuSAMPAI) <= 0;
    }

    /**
     * Kembalikan salinan aturan dengan status baru.
     */
    public function denganStatus(string $status): self
    {
        return new self(
            $this->id,
            $this->tenantId,
            $this->jenisPajak,
            $this->kategoriPajak,
            $this->versi,
            $status,
            $this->berlakuSejak,
            $this->berlakuSAMPAI,
            $this->brackets,
            $this->dasarPersen,
            $this->modePembulatan,
            $this->skalaPembulatan,
            $this->lingkupPembulatan,
            $this->mataUang,
            $this->evidenceReference,
            $this->authorizedBy,
            $this->authorizedAt,
            $this->catatan,
        );
    }

    /**
     * Kembalikan salinan aturan dengan bukti dan otorisasi yang diisi.
     */
    public function denganOtorisasi(string $evidenceReference, string $authorizedBy, string $authorizedAt): self
    {
        return new self(
            $this->id,
            $this->tenantId,
            $this->jenisPajak,
            $this->kategoriPajak,
            $this->versi,
            $this->status,
            $this->berlakuSejak,
            $this->berlakuSAMPAI,
            $this->brackets,
            $this->dasarPersen,
            $this->modePembulatan,
            $this->skalaPembulatan,
            $this->lingkupPembulatan,
            $this->mataUang,
            $evidenceReference,
            $authorizedBy,
            $authorizedAt,
            $this->catatan,
        );
    }

    /**
     * Aktivasi aturan setelah prasyaratnya terpenuhi.
     *
     * @throws TaxRuleActivationException bila prasyarat belum lengkap.
     */
    public function aktifkan(): self
    {
        if ($this->status !== self::STATUS_VERIFIED) {
            throw TaxRuleActivationException::alasan(
                $this->id,
                sprintf('hanya aturan berstatus "verified" yang boleh diaktifkan (saat ini "%s").', $this->status),
            );
        }

        if (trim((string) $this->evidenceReference) === '') {
            throw TaxRuleActivationException::alasan(
                $this->id,
                'referensi bukti belum diisi; aturan tidak boleh diaktifkan tanpa sumber yang bisa ditelusuri.',
            );
        }

        if (trim((string) $this->authorizedBy) === '') {
            throw TaxRuleActivationException::alasan(
                $this->id,
                'otorisasi belum diisi; aturan tidak boleh diaktifkan tanpa otorisasi yang tercatat.',
            );
        }

        if (trim((string) $this->authorizedAt) === '') {
            throw TaxRuleActivationException::alasan(
                $this->id,
                'waktu otorisasi belum diisi.',
            );
        }

        return $this->denganStatus(self::STATUS_ACTIVE);
    }

    /**
     * Tarik aturan. Aturan yang ditarik tidak lagi boleh dipakai, tetapi
     * tetap disimpan untuk jejak audit.
     */
    public function tarik(): self
    {
        return $this->denganStatus(self::STATUS_RETIRED);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenantId,
            'jenis_pajak' => $this->jenisPajak,
            'kategori_pajak' => $this->kategoriPajak,
            'versi' => $this->versi,
            'status' => $this->status,
            'berlaku_sejak' => $this->berlakuSejak,
            'berlaku_sampai' => $this->berlakuSAMPAI,
            'brackets' => array_map(
                static fn (TaxBracket $b): array => [
                    'batas_atas' => $b->batasAtas,
                    'tarif_persen' => $b->tarifPersen,
                ],
                $this->brackets,
            ),
            'dasar_persen' => $this->dasarPersen,
            'mode_pembulatan' => $this->modePembulatan,
            'skala_pembulatan' => $this->skalaPembulatan,
            'lingkup_pembulatan' => $this->lingkupPembulatan,
            'mata_uang' => $this->mataUang,
            'evidence_reference' => $this->evidenceReference,
            'authorized_by' => $this->authorizedBy,
            'authorized_at' => $this->authorizedAt,
            'catatan' => $this->catatan,
        ];
    }

    private static function assertTanggal(string $tanggal, string $label): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            throw new InvalidArgumentException(sprintf(
                '%s harus berformat YYYY-MM-DD, "%s" diberikan.',
                $label,
                $tanggal,
            ));
        }
    }

    /**
     * Bandingkan dua tanggal `YYYY-MM-DD`.
     *
     * Formatnya sudah tetap dan zero-padded, jadi urutan leksikografis
     * sama dengan urutan kalender. Tanggal bukan angka desimal —
     * memperlakukannya sebagai angka akan gagal parsing.
     */
    private static function bandingTanggal(string $a, string $b): int
    {
        return strcmp($a, $b) <=> 0;
    }
}
