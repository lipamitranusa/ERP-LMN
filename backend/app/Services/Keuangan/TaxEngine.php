<?php

namespace App\Services\Keuangan;

use App\Exceptions\TaxEngineException;
use App\Exceptions\TaxRuleNotActiveException;

/**
 * Mesin pajak terpadu — satu kontrak kalkulasi deterministik dan murni.
 *
 * Sifat:
 *
 *   - **Murni.** Tidak ada query, tidak ada side effect, tidak ada jam
 *     sistem, tidak ada session. Semua masukan datang lewat
 *     {@see TaxCalculationRequest}, aturan datang lewat
 *     {@see TaxRule}. Masukan sama -> keluaran sama.
 *   - **Eksak.** Seluruh aritmetika lewat BCMath pada string desimal;
 *     `float` ditolak di gerbang.
 *   - **Tanpa fallback.** Tidak ada tarif bawaan, tidak ada aturan
 *     global. Aturan yang dipakai adalah objek yang diteruskan pemanggil.
 *   - **Bermakna eksplisit.** Hasil memuat DPP, jumlah pajak, tarif
 *     efektif yang diberi label *informational*, jejak pembulatan,
 *     bracket yang terpakai, versi aturan, dan rujukan bukti.
 *
 * Penting: tarif efektif pada hasil bersifat **informational**. Angka
 * itu tidak pernah boleh dipakai menghitung ulang pajak — memakainya
 * berarti Taxes yang dibulatkan dua kali.
 */
final class TaxEngine
{
    /**
     * Hitung pajak memakai aturan yang diberikan.
     *
     * @throws TaxRuleNotActiveException bila aturan tidak berstatus aktif.
     * @throws TaxEngineException bila masukan tidak valid.
     */
    public function hitung(TaxCalculationRequest $request, TaxRule $rule): TaxCalculationResult
    {
        if ($rule->status !== TaxRule::STATUS_ACTIVE) {
            throw TaxRuleNotActiveException::status($rule->id, $rule->status);
        }

        if ($request->versiKebijakan !== null && $request->versiKebijakan !== $rule->versi) {
            throw new TaxEngineException(sprintf(
                'Versi kebijakan yang diminta (%d) tidak cocok dengan versi aturan yang berlaku (%d). '
                .'Perhitungan dibatalkan agar tidak ada hasil yang berasal dari versi yang tidak diminta.',
                $request->versiKebijakan,
                $rule->versi,
            ));
        }

        if ($request->tenantId !== $rule->tenantId) {
            throw new TaxEngineException(sprintf(
                'Aturan %s milik tenant %s tidak boleh dipakai menghitung pajak tenant %s.',
                $rule->id,
                $rule->tenantId,
                $request->tenantId,
            ));
        }

        if ($request->jenisPajak !== $rule->jenisPajak
            || $request->kategoriPajak !== $rule->kategoriPajak) {
            throw new TaxEngineException(sprintf(
                'Aturan %s berlaku untuk %s/%s, bukan %s/%s.',
                $rule->id,
                $rule->jenisPajak,
                $rule->kategoriPajak,
                $request->jenisPajak,
                $request->kategoriPajak,
            ));
        }

        if ($request->mataUang !== $rule->mataUang) {
            throw new TaxEngineException(sprintf(
                'Mata uang permintaan (%s) tidak sama dengan mata uang aturan (%s).',
                $request->mataUang,
                $rule->mataUang,
            ));
        }

        $jejak = [];

        // ── Langkah 1: dasar kena pajak (DPP) ─────────────────────────
        $dppMentah = TaxAngka::kaliPersenMentah($request->nilaiDasar, $rule->dasarPersen);
        $dpp = TaxAngka::bulat($dppMentah, $rule->skalaPembulatan, $rule->modePembulatan);

        $jejak[] = [
            'langkah' => 'dasar_kena_pajak',
            'nilai_dasar' => $request->nilaiDasar,
            'persen_dasar' => $rule->dasarPersen,
            'nilai_mentah' => $dppMentah,
            'nilai_akhir' => $dpp,
            'mode_pembulatan' => $rule->modePembulatan,
            'skala' => $rule->skalaPembulatan,
        ];

        // ── Langkah 2: bracket marginal ────────────────────────────────
        [$totalMentah, $bracketTerpakai, $jejakBracket] = $this->hitungBracket($dpp, $rule);

        $jejak = array_merge($jejak, $jejakBracket);

        // ── Langkah 3: pembulatan akhir ───────────────────────────────
        $jumlahPajak = $rule->lingkupPembulatan === TaxRule::LINGKUP_PEMBULATAN_PER_KOMPONEN
            ? $this->jumlahDariKomponen($bracketTerpakai, $rule)
            : TaxAngka::bulat($totalMentah, $rule->skalaPembulatan, $rule->modePembulatan);

        $jejak[] = [
            'langkah' => 'pembulatan_akhir',
            'lingkup' => $rule->lingkupPembulatan,
            'nilai_mentah' => $totalMentah,
            'nilai_akhir' => $jumlahPajak,
            'mode_pembulatan' => $rule->modePembulatan,
            'skala' => $rule->skalaPembulatan,
        ];

        // ── Tarif efektif: informasional, tidak boleh dipakai menghitung ─
        $tarifEfektif = $request->nilaiDasar === '0.00'
            ? '0.'.str_repeat('0', TaxAngka::SCALA_TARIF)
            : TaxAngka::bagi(
                bcmul($jumlahPajak, '100', TaxAngka::SCALA_MENTAH),
                $request->nilaiDasar,
                TaxAngka::SCALA_TARIF,
            );

        return new TaxCalculationResult(
            dpp: $dpp,
            jumlahPajak: $jumlahPajak,
            tarifEfektifPersen: $tarifEfektif,
            jejakPembulatan: $jejak,
            bracketTerpakai: $bracketTerpakai,
            mataUang: $rule->mataUang,
            ruleId: $rule->id,
            versiRule: $rule->versi,
            statusRule: $rule->status,
            evidenceReference: $rule->evidenceReference,
            tanggalEkonomi: $request->tanggalEkonomi,
            metadataAudit: [
                'tenant_id' => $request->tenantId,
                'event_id' => $request->eventId,
                'jenis_pajak' => $request->jenisPajak,
                'kategori_pajak' => $request->kategoriPajak,
                'nilai_dasar' => $request->nilaiDasar,
                'dihitung_pada' => $request->dihitungPada,
                'konteks_agregasi' => $request->konteksAgregasi,
                'semantik_tarif_efektif' => 'informational_over_nilai_dasar',
            ],
        );
    }

    /**
     * Hitung pajak marginal atas DPP pada tiap bracket.
     *
     * @return array{0: string, 1: array<int, array<string, mixed>>, 2: array<int, array<string, mixed>>}
     */
    private function hitungBracket(string $dpp, TaxRule $rule): array
    {
        $totalMentah = '0';
        $terpakai = [];
        $jejak = [];

        $bawah = '0';

        foreach ($rule->brackets as $bracket) {
            if ($bracket->batasAtas === null) {
                $atas = $dpp;
            } elseif (bccomp($dpp, $bracket->batasAtas, TaxAngka::SCALA_MENTAH) <= 0) {
                $atas = $dpp;
            } else {
                $atas = $bracket->batasAtas;
            }

            $potongan = bcsub($atas, $bawah, TaxAngka::SCALA_MENTAH);

            if (bccomp($potongan, '0', TaxAngka::SCALA_MENTAH) <= 0) {
                if ($bracket->batasAtas !== null
                    && bccomp($dpp, $bracket->batasAtas, TaxAngka::SCALA_MENTAH) > 0) {
                    $bawah = $bracket->batasAtas;

                    continue;
                }

                break;
            }

            $komponenMentah = TaxAngka::kaliPersenMentah($potongan, $bracket->tarifPersen);
            $totalMentah = bcadd($totalMentah, $komponenMentah, TaxAngka::SCALA_MENTAH);

            $terpakai[] = [
                'batas_atas' => $bracket->batasAtasString(),
                'tarif_persen' => $bracket->tarifPersen,
                'basis_bracket' => TaxAngka::bulat($potongan, TaxAngka::SCALA_UANG, TaxAngka::MOD_DOWN),
                'pajak_komponen_mentah' => $komponenMentah,
                'pajak_komponen' => TaxAngka::bulat(
                    $komponenMentah,
                    $rule->skalaPembulatan,
                    $rule->modePembulatan,
                ),
            ];

            $jejak[] = [
                'langkah' => 'bracket',
                'batas_atas' => $bracket->batasAtasString(),
                'tarif_persen' => $bracket->tarifPersen,
                'basis_bracket' => $potongan,
                'pajak_komponen_mentah' => $komponenMentah,
            ];

            if ($bracket->batasAtas === null) {
                break;
            }

            $bawah = $bracket->batasAtas;

            if (bccomp($dpp, $bracket->batasAtas, TaxAngka::SCALA_MENTAH) <= 0) {
                break;
            }
        }

        return [$totalMentah, $terpakai, $jejak];
    }

    /**
     * Jumlahkan komponen bracket yang sudah dibulatkan.
     *
     * @param  array<int, array<string, mixed>>  $terpakai
     */
    private function jumlahDariKomponen(array $terpakai, TaxRule $rule): string
    {
        $total = '0';

        foreach ($terpakai as $bracket) {
            $total = bcadd($total, $bracket['pajak_komponen'], TaxAngka::SCALA_MENTAH);
        }

        return TaxAngka::bulat($total, $rule->skalaPembulatan, $rule->modePembulatan);
    }
}
