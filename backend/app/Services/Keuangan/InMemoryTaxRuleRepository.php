<?php

namespace App\Services\Keuangan;

use App\Exceptions\TaxRuleOverlapException;

/**
 * Implementasi in-memory `TaxRuleRepository`.
 *
 * Dipakai pada batch ini sebagai implementasi domain yang bisa diuji
 * tanpa database, sekaligus sebagai tempat aturan "tidak boleh
 * tumpang tindih" ditegakkan. Penyimpanan persisten (tabel tersendiri
 * dengan status siklus hidup, versi, kategori, dan rujukan bukti) hanya
 * **diproporsikan** di `UNIFIED_TAX_ENGINE_AND_CONFIGURATION_REPORT.md` —
 * tidak ada migrasi baru yang dibuat pada batch ini.
 */
final class InMemoryTaxRuleRepository implements TaxRuleRepository
{
    /** @var array<string, TaxRule> */
    private array $rules = [];

    public function simpan(TaxRule $rule): void
    {
        foreach ($this->rules as $ada) {
            if ($ada->id === $rule->id) {
                continue;
            }

            if ($ada->status === TaxRule::STATUS_RETIRED || $rule->status === TaxRule::STATUS_RETIRED) {
                continue;
            }

            if ($ada->tenantId !== $rule->tenantId
                || $ada->jenisPajak !== $rule->jenisPajak
                || $ada->kategoriPajak !== $rule->kategoriPajak) {
                continue;
            }

            $rentang = $this->rentangTumpangTindih($ada, $rule);

            if ($rentang !== null) {
                throw TaxRuleOverlapException::tumpangTindih(
                    $rule->tenantId,
                    $rule->jenisPajak,
                    $rule->kategoriPajak,
                    $rule->id,
                    $ada->id,
                    $rentang,
                );
            }
        }

        $this->rules[$rule->id] = $rule;
    }

    public function cari(string $ruleId): ?TaxRule
    {
        return $this->rules[$ruleId] ?? null;
    }

    public function untuk(string $tenantId, string $jenisPajak, string $kategoriPajak): array
    {
        $hasil = [];

        foreach ($this->rules as $rule) {
            if ($rule->tenantId === $tenantId
                && $rule->jenisPajak === $jenisPajak
                && $rule->kategoriPajak === $kategoriPajak) {
                $hasil[] = $rule;
            }
        }

        usort(
            $hasil,
            static fn (TaxRule $a, TaxRule $b): int => $a->versi <=> $b->versi,
        );

        return $hasil;
    }

    /**
     * Periode tumpang tindih antara dua aturan, atau `null` bila tidak
     * tumpang tindih.
     *
     * @return array<int, string>|null
     */
    private function rentangTumpangTindih(TaxRule $a, TaxRule $b): ?array
    {
        $mulai = max($a->berlakuSejak, $b->berlakuSejak);
        $selesai = min(
            $a->berlakuSAMPAI ?? '9999-12-31',
            $b->berlakuSAMPAI ?? '9999-12-31',
        );

        if ($mulai > $selesai) {
            return null;
        }

        return [$mulai.' s/d '.$selesai];
    }
}
