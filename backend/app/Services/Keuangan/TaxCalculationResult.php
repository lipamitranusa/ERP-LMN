<?php

namespace App\Services\Keuangan;

/**
 * Keluaran perhitungan pajak.
 *
 * Berisi nilai yang siap dipakai ledger, buku besar, dan subledger:
 * seluruh konsumen **harus** memakai hasil yang sama, bukan menghitung
 * ulang sendiri. Karena itu hasil ini juga membawa jejak audit:
 * bracket yang dipakai, jejak pembulatan, identitas aturan, dan rujukan
 * bukti yang jadi dasar angka tersebut.
 */
final class TaxCalculationResult
{
    /**
     * @param  array<int, array<string, mixed>>  $jejakPembulatan
     * @param  array<int, array<string, mixed>>  $bracketTerpakai
     * @param  array<string, mixed>  $metadataAudit
     */
    public function __construct(
        public readonly string $dpp,
        public readonly string $jumlahPajak,
        public readonly string $tarifEfektifPersen,
        public readonly array $jejakPembulatan,
        public readonly array $bracketTerpakai,
        public readonly string $mataUang,
        public readonly string $ruleId,
        public readonly int $versiRule,
        public readonly string $statusRule,
        public readonly ?string $evidenceReference,
        public readonly string $tanggalEkonomi,
        public readonly array $metadataAudit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'dpp' => $this->dpp,
            'jumlah_pajak' => $this->jumlahPajak,
            'tarif_efektif_persen' => $this->tarifEfektifPersen,
            'jejak_pembulatan' => $this->jejakPembulatan,
            'bracket_terpakai' => $this->bracketTerpakai,
            'mata_uang' => $this->mataUang,
            'rule_id' => $this->ruleId,
            'versi_rule' => $this->versiRule,
            'status_rule' => $this->statusRule,
            'evidence_reference' => $this->evidenceReference,
            'tanggal_ekonomi' => $this->tanggalEkonomi,
            'metadata_audit' => $this->metadataAudit,
        ];
    }
}
