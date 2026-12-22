<?php

namespace App\Services\Keuangan;

use App\Exceptions\TaxRemittanceEvidenceException;

/**
 * Bukti setor pajak yang sudah diverifikasi.
 *
 * Objek ini merepresentasikan satu bukti setor yang **sudah diperiksa**
 * oleh verifikator yang berwenang. Immutable: kalau ada perubahan data,
 * itu adalah bukti baru (danielutz) yang harus diverifikasi ulang —
 * bukan objek yang dimodifikasi diam-diam.
 *
 * Yang **tidak** ada di sini:
 *
 * - status setor — status bisnis pistol ada di `hutang_pajak`, bukan di
 *   bukti;
 * - jurnal settlement — jurnal adalah konsekuensi akuntansi, dibuat
 *   terpisah dan hanya setelah bukti diterima.
 *
 * Yang wajib ada (menurut persetujuan PO C3B):
 *
 * - nominal yang benar-benar disetor;
 * - kewajiban dan tenant yang punya kewajiban itu;
 * - nomor referensi transaksi;
 * - tanggal setor aktual yang sudah diverifikasi;
 * - jenis bukti;
 * - verifikator yang berwenang.
 */
final class TaxRemittanceProof
{
    public const JENIS_BUKTI_BANK = 'bukti_setor_bank';

    public const JENIS_BUKTI_POTONG = 'bukti_potong';

    public const JENIS_BUKTI_REKONSILIASI = 'rekonsiliasi_bank';

    /**
     * Jenis bukti yang diterima sistem.
     *
     * Daftar ini adalah **kontrol ketat**, bukan entitlements pajak.
     * Daftar yang sah menurut ketentuan resmi belum tersedia (lihat
     * `QA/TAX_POLICY_VALIDATION_MATRIX.md`, RULE-PPH21-REMITPROOF), jadi
     * sistem hanya menerima jenis bukti yang generik dan tidak
     * mengarang jenis baru.
     *
     * @var array<int, string>
     */
    public const JENIS_BUKTI_TERSEDIA = [
        self::JENIS_BUKTI_BANK,
        self::JENIS_BUKTI_POTONG,
        self::JENIS_BUKTI_REKONSILIASI,
    ];

    /** Nominal yang benar-benar disetor, sebagai string desimal. */
    public readonly string $nominalSetor;

    /** Tanggal setor aktual yang sudah diverifikasi (YYYY-MM-DD). */
    public readonly string $tanggalSetor;

    public function __construct(
        public readonly string $hutangId,
        public readonly string $tenantId,
        string $nominalSetor,
        public readonly string $nomorReferensi,
        string $tanggalSetor,
        public readonly string $jenisBukti,
        public readonly string $verifierId,
        public readonly ?string $pathBukti = null,
        public readonly ?string $diverifikasiPada = null,
    ) {
        if (trim($this->hutangId) === '') {
            throw TaxRemittanceEvidenceException::alasan('id kewajiban tidak boleh kosong.');
        }

        if (trim($this->tenantId) === '') {
            throw TaxRemittanceEvidenceException::alasan(
                'tenant pemilik kewajiban tidak boleh kosong.',
                $this->hutangId,
            );
        }

        if (trim($this->nomorReferensi) === '') {
            throw TaxRemittanceEvidenceException::alasan(
                'nomor referensi transaksi setor wajib diisi.',
                $this->hutangId,
            );
        }

        if (mb_strlen($this->nomorReferensi) > 120) {
            throw TaxRemittanceEvidenceException::alasan(
                'nomor referensi transaksi setor terlalu panjang (maksimal 120 karakter).',
                $this->hutangId,
            );
        }

        if (! in_array($this->jenisBukti, self::JENIS_BUKTI_TERSEDIA, true)) {
            throw TaxRemittanceEvidenceException::alasan(
                sprintf(
                    'jenis bukti "%s" tidak dikenal; jenis yang diterima: %s.',
                    $this->jenisBukti,
                    implode(', ', self::JENIS_BUKTI_TERSEDIA),
                ),
                $this->hutangId,
            );
        }

        if (trim($this->verifierId) === '') {
            throw TaxRemittanceEvidenceException::alasan(
                'verifikator yang berwenang wajib dicatat.',
                $this->hutangId,
            );
        }

        $this->nominalSetor = TaxAngka::uang($nominalSetor, 'nominal setor');

        if (bccomp($this->nominalSetor, '0', TaxAngka::SCALA_UANG) <= 0) {
            throw TaxRemittanceEvidenceException::alasan(
                'nominal setor harus lebih besar dari nol.',
                $this->hutangId,
            );
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalSetor)) {
            throw TaxRemittanceEvidenceException::alasan(
                sprintf('tanggal setor aktual harus berformat YYYY-MM-DD, "%s" diberikan.', $tanggalSetor),
                $this->hutangId,
            );
        }

        if ($tanggalSetor > date('Y-m-d')) {
            throw TaxRemittanceEvidenceException::alasan(
                sprintf('tanggal setor aktual "%s" tidak boleh berada di masa depan.', $tanggalSetor),
                $this->hutangId,
            );
        }

        $this->tanggalSetor = $tanggalSetor;
    }

    /**
     * Apakah bukti ini identik dengan bukti lain.
     *
     * Dipakai untuk retry idempotent: pengiriman ulang bukti yang sama
     * tidak boleh membuat verifikasi kedua.
     */
    public function samaDengan(self $lain): bool
    {
        return $this->hutangId === $lain->hutangId
            && $this->tenantId === $lain->tenantId
            && bccomp($this->nominalSetor, $lain->nominalSetor, TaxAngka::SCALA_UANG) === 0
            && $this->nomorReferensi === $lain->nomorReferensi
            && $this->tanggalSetor === $lain->tanggalSetor
            && $this->jenisBukti === $lain->jenisBukti;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'hutang_id' => $this->hutangId,
            'tenant_id' => $this->tenantId,
            'nominal_setor' => $this->nominalSetor,
            'nomor_referensi' => $this->nomorReferensi,
            'tanggal_setor' => $this->tanggalSetor,
            'jenis_bukti' => $this->jenisBukti,
            'verifier_id' => $this->verifierId,
            'path_bukti' => $this->pathBukti,
            'diverifikasi_pada' => $this->diverifikasiPada,
        ];
    }

    /**
     * Bangun kembali bukti dari payload yang tersimpan.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function dariArray(array $payload): ?self
    {
        foreach (['hutang_id', 'tenant_id', 'nominal_setor', 'nomor_referensi', 'tanggal_setor', 'jenis_bukti', 'verifier_id'] as $wajib) {
            if (! isset($payload[$wajib]) || (string) $payload[$wajib] === '') {
                return null;
            }
        }

        return new self(
            hutangId: (string) $payload['hutang_id'],
            tenantId: (string) $payload['tenant_id'],
            nominalSetor: (string) $payload['nominal_setor'],
            nomorReferensi: (string) $payload['nomor_referensi'],
            tanggalSetor: (string) $payload['tanggal_setor'],
            jenisBukti: (string) $payload['jenis_bukti'],
            verifierId: (string) $payload['verifier_id'],
            pathBukti: isset($payload['path_bukti']) ? (string) $payload['path_bukti'] : null,
            diverifikasiPada: isset($payload['diverifikasi_pada']) ? (string) $payload['diverifikasi_pada'] : null,
        );
    }
}
