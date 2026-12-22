<?php

namespace App\Services\Keuangan;

use App\Exceptions\TaxRuleActivationException;
use App\Exceptions\TaxRuleNotFoundException;
use App\Exceptions\TaxRuleOverlapException;

/**
 * Resolusi dan siklus hidup konfigurasi pajak per tenant.
 *
 * Tanggung jawab:
 *
 *   - menyimpan aturan pada repository (dengan DETEKSI TUMPANG TINDIH);
 *   - **menyelesaikan** aturan yang berlaku pada tanggal ekonomi tertentu;
 *   - menegakkan gerbang aktivasi (bukti + otorisasi wajib ada).
 *
 * Prinsip yang dipegang:
 *
 *   - **Tidak ada fallback global.** Aturan yang tidak ada untuk tenant
 *     pada tanggal itu berarti perhitungan **tidak bisa dilakukan** —
 *     bukan berarti memakai tarif default.
 *   - **Tidak ada rekalkulasi retrospektif.** Aturan yang sudah dipakai
 *     untuk menghasilkan angka yang diposting tidak pernah ditulis ulang;
 *     perubahan konfigurasi hanya berlaku untuk tanggal ekonomi setelahnya.
 *   - **Status menentukan boleh/tidak.** Hanya `active` yang boleh
 *     dipakai menghitung pajak.
 */
final class TaxConfigurationService
{
    public function __construct(
        private readonly TaxRuleRepository $repository,
        private readonly TaxEngine $engine = new TaxEngine,
    ) {}

    /**
     * Daftarkan aturan baru.
     *
     * @throws TaxRuleOverlapException bila periodenya
     *                                 tumpang tindih.
     */
    public function daftarkan(TaxRule $rule): TaxRule
    {
        $this->repository->simpan($rule);

        return $rule;
    }

    /**
     * Aktifkan aturan yang sudah terverifikasi.
     *
     * @throws TaxRuleActivationException bila bukti atau
     *                                    otorisasi belum ada.
     * @throws TaxRuleOverlapException bila periodenya
     *                                 tumpang tindih.
     */
    public function aktifkan(TaxRule $rule): TaxRule
    {
        $aktif = $rule->aktifkan();

        $this->repository->simpan($aktif);

        return $aktif;
    }

    /**
     * Tarik aturan. Aturan yang ditarik berhenti berlaku.
     */
    public function tarik(TaxRule $rule): TaxRule
    {
        $ditarik = $rule->tarik();

        $this->repository->simpan($ditarik);

        return $ditarik;
    }

    /**
     * Resolve aturan yang berlaku untuk tenant + jenis + kategori pada
     * tanggal ekonomi tertentu.
     *
     * @throws TaxRuleNotFoundException bila tidak ada aturan yang berlaku.
     */
    public function resolve(
        string $tenantId,
        string $jenisPajak,
        string $kategoriPajak,
        string $tanggalEkonomi,
    ): TaxRule {
        $calon = [];

        foreach ($this->repository->untuk($tenantId, $jenisPajak, $kategoriPajak) as $rule) {
            if ($rule->status === TaxRule::STATUS_RETIRED) {
                continue;
            }

            if (! $rule->berlakuPada($tanggalEkonomi)) {
                continue;
            }

            $calon[] = $rule;
        }

        if ($calon === []) {
            throw TaxRuleNotFoundException::untuk(
                $tenantId,
                $jenisPajak,
                $kategoriPajak,
                $tanggalEkonomi,
            );
        }

        // Aturan non-aktif yang sebenarnya berlaku pada tanggal tersebut
        // dilaporkan apa adanya — bukan disamarkan sebagai "tidak ada".
        $aktif = array_values(array_filter(
            $calon,
            static fn (TaxRule $rule): bool => $rule->status === TaxRule::STATUS_ACTIVE,
        ));

        if ($aktif === []) {
            throw TaxRuleNotFoundException::tidakAktif(
                $tenantId,
                $jenisPajak,
                $kategoriPajak,
                $tanggalEkonomi,
            );
        }

        // Periodenya tidak tumpang tindih (dijamin repository), jadi yang
        // berlaku adalah yang mulai paling dekat dengan tanggal ekonomi.
        usort(
            $aktif,
            static fn (TaxRule $a, TaxRule $b): int => strcmp($b->berlakuSejak, $a->berlakuSejak),
        );

        return $aktif[0];
    }

    /**
     * Hitung pajak memakai aturan yang berlaku pada tanggal ekonomi.
     */
    public function hitung(TaxCalculationRequest $request): TaxCalculationResult
    {
        $rule = $this->resolve(
            $request->tenantId,
            $request->jenisPajak,
            $request->kategoriPajak,
            $request->tanggalEkonomi,
        );

        return $this->engine->hitung($request, $rule);
    }

    /**
     * @return array<int, TaxRule>
     */
    public function daftarAturan(string $tenantId, string $jenisPajak, string $kategoriPajak): array
    {
        return $this->repository->untuk($tenantId, $jenisPajak, $kategoriPajak);
    }
}
