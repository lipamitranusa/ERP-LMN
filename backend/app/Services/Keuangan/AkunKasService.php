<?php

namespace App\Services\Keuangan;

use App\Models\Coa;
use App\Models\Lembaga;
use Illuminate\Database\Eloquent\Collection;

/**
 * Resolver akun kas & bank untuk satu lembaga.
 *
 * Arah Product Owner: pemetaan kas dan ekuivalen kas harus **eksplisit
 * per lembaga** — bukan prefix kode, bukan fallback global. Skema pemetaan
 * eksplisit yang persisten belum ada (butuh migrasi; lihat Batch AF-07),
 * jadi selama ini sumber yang bisa dibuktikan hanya dua:
 *
 *   1. `lembaga.default_bank_coa_id` — penunjuk eksplisit milik lembaga.
 *   2. Konvensi kode 1101-1104 — warisan, **hanya** untuk akun milik
 *      lembaga itu sendiri, dan **diumumkan** sebagai keterbatasan pada
 *      laporan arus kas.
 *
 * Setiap akun yang lolos divalidasi lebih dulu: milik lembaga yang
 * ditanyakan, jenis aktiva lancar, dan kelompok debit (atau debit-kredit
 * untuk perkiraan kas/bank yang dipakai dua sisi). Akun yang tidak
 * memenuhi syarat itu tidak pernah diklasifikasikan sebagai kas, dan
 * alasannya dilaporkan — bukan dibuang diam-diam.
 *
 * Tidak ada nama akun yang dicocokkan: akun non-kas yang namanya
 * mengandung "Kas" (misalnya "Kasbon Piutang") tidak ikut terhitung.
 */
class AkunKasService
{
    /** Kode kas/bank warisan — sumber klasifikasi sementara, bukan fallback global. */
    public const KODE_KAS_BANK_WARISAN = ['1101', '1102', '1103', '1104'];

    public const SUMBER_TENANT_EKSLISIT = 'tenant_eksplisit';

    public const SUMBER_KODE_WARISAN = 'kode_warisan';

    public const SUMBER_TAK_ADA = 'tidak_ada';

    /**
     * Akun kas/bank milik satu lembaga, sudah divalidasi.
     *
     * @return Collection<int, Coa>
     */
    public function akunKasBank(?string $lembagaId = null): Collection
    {
        $lembagaId = $lembagaId ?: session('lembaga_id');

        if (! $lembagaId) {
            return new Collection;
        }

        $sumber = $this->sumberKlasifikasi($lembagaId);
        $ids = array_values(array_unique(array_merge($sumber['akun_eksplisit'], $sumber['akun_warisan'])));

        if ($ids === []) {
            return new Collection;
        }

        return Coa::withoutGlobalScope('lembaga')
            ->whereIn('id', $ids)
            ->where('jenis', Coa::JENIS_AKTIVA_LANCAR)
            ->whereIn('kelompok', [Coa::KELOMPOK_DEBIT, Coa::KELOMPOK_DEBIT_KREDIT])
            ->orderBy('kode')
            ->get();
    }

    /**
     * Asal klasifikasi kas/bank untuk satu lembaga.
     *
     * `akun_eksplisit` = akun yang ditunjuk sendiri oleh lemma.
     * `akun_warisan`   = akun yang hanya cocok karena konvensi kode.
     * `akun_ditolak`  = akun yang ditunjuk tetapi tidak memenuhi syarat
     *                    kelayakan kas (jenis atau kelompok akun).
     *
     * @return array{sumber: string, akun_eksplisit: array<int, string>, akun_warisan: array<int, string>, akun_ditolak: array<int, array{coa_id: string, kode: string, alasan: string}>}
     */
    public function sumberKlasifikasi(?string $lembagaId = null): array
    {
        $lembagaId = $lembagaId ?: session('lembaga_id');

        $hasil = [
            'sumber' => self::SUMBER_TAK_ADA,
            'akun_eksplisit' => [],
            'akun_warisan' => [],
            'akun_ditolak' => [],
        ];

        if (! $lembagaId) {
            return $hasil;
        }

        // ── 1. Penunjuk eksplisit milik lembaga ────────────────────────
        $defaultBank = Lembaga::withoutGlobalScope('lembaga')
            ->find($lembagaId)?->default_bank_coa_id;

        if ($defaultBank) {
            $coa = Coa::withoutGlobalScope('lembaga')->find($defaultBank);

            if (! $coa) {
                $hasil['akun_ditolak'][] = [
                    'coa_id' => $defaultBank,
                    'kode' => '-',
                    'alasan' => 'Akun kas/bank default lembaga tidak ditemukan.',
                ];
            } elseif (! $this->milikLembaga($coa, $lembagaId)) {
                $hasil['akun_ditolak'][] = [
                    'coa_id' => $coa->id,
                    'kode' => $coa->kode,
                    'alasan' => 'Akun kas/bank default milik lembaga lain.',
                ];
            } elseif ($alasan = $this->alasanTidakLayak($coa)) {
                $hasil['akun_ditolak'][] = [
                    'coa_id' => $coa->id,
                    'kode' => $coa->kode,
                    'alasan' => $alasan,
                ];
            } else {
                $hasil['akun_eksplisit'][] = $coa->id;
            }
        }

        // ── 2. Konvensi kode warisan — hanya akun milik lembaga ini ────
        $warisan = Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereIn('kode', self::KODE_KAS_BANK_WARISAN)
            ->get();

        foreach ($warisan as $coa) {
            if (in_array($coa->id, $hasil['akun_eksplisit'], true)) {
                continue;
            }

            if ($alasan = $this->alasanTidakLayak($coa)) {
                $hasil['akun_ditolak'][] = [
                    'coa_id' => $coa->id,
                    'kode' => $coa->kode,
                    'alasan' => $alasan,
                ];

                continue;
            }

            $hasil['akun_warisan'][] = $coa->id;
        }

        if ($hasil['akun_warisan'] !== []) {
            $hasil['sumber'] = self::SUMBER_KODE_WARISAN;
        } elseif ($hasil['akun_eksplisit'] !== []) {
            $hasil['sumber'] = self::SUMBER_TENANT_EKSLISIT;
        }

        return $hasil;
    }

    /**
     * Keterbatasan klasifikasi kas/bank yang harus ikut dilaporkan.
     *
     * Kosong ketika seluruh akun kas/bank berasal dari penunjuk eksplisit
     * milik lembaga. Ada isinya selama konvensi kode warisan masih
     * menyumbang akun atau ada akun yang ditunjuk tetapi tidak layak.
     */
    public function keterbatasan(?string $lembagaId = null): array
    {
        $sumber = $this->sumberKlasifikasi($lembagaId);
        $catatan = [];

        if ($sumber['akun_warisan'] !== []) {
            $catatan[] = 'Sebagian akun kas/bank diklasifikasikan lewat konvensi kode '
                .implode(', ', self::KODE_KAS_BANK_WARISAN).'. Pemetaan kas eksplisit per lembaga belum tersedia.';
        }

        foreach ($sumber['akun_ditolak'] as $ditolak) {
            $catatan[] = 'Akun kas/bank '.$ditolak['kode'].' tidak dihitung: '.$ditolak['alasan'];
        }

        return $catatan;
    }

    /**
     * Alasan akun tidak boleh dianggap kas, atau null bila layak.
     */
    private function alasanTidakLayak(Coa $coa): ?string
    {
        if ($coa->jenis !== Coa::JENIS_AKTIVA_LANCAR) {
            return 'jenis akun bukan aktiva lancar.';
        }

        if (! in_array($coa->kelompok, [Coa::KELOMPOK_DEBIT, Coa::KELOMPOK_DEBIT_KREDIT], true)) {
            return 'kelompok akun bukan debit.';
        }

        return null;
    }

    private function milikLembaga(Coa $coa, string $lembagaId): bool
    {
        return (string) $coa->lembaga_id === (string) $lembagaId;
    }
}
