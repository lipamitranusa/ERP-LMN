<?php

namespace Tests\Fixtures;

use App\Models\HutangPajak;
use App\Services\Keuangan\TaxRemittanceEvidenceService;
use App\Services\Keuangan\TaxRemittanceProof;
use Illuminate\Support\Str;

/**
 * Fixture bukti setor pajak terverifikasi.
 *
 * Dipisah supaya test yang butuh "setor sudah diverifikasi" tidak
 * mengulang-ulang pemanggilan service bukti.
 */
trait TaxRemittanceFixtures
{
    /**
     * Daftarkan bukti setor yang terverifikasi untuk satu kewajiban.
     *
     * Parameter `$hutang` boleh berupa model `HutangPajak` maupun baris
     * polos dari query builder — beberapa test mengambil kewajiban lewat
     * `DB::table()` supaya tidak tersentuh global scope.
     *
     * @param  string|null  $nominal  default: nilai kewajiban itu sendiri
     * @param  string|null  $referensi  default: nomor acak yang unik
     * @param  string|null  $tanggal  default: hari ini
     */
    protected function verifikasiBuktiSetor(
        mixed $hutang,
        string $verifierId,
        ?string $nominal = null,
        ?string $referensi = null,
        ?string $tanggal = null,
        string $jenisBukti = TaxRemittanceProof::JENIS_BUKTI_BANK,
    ): TaxRemittanceProof {
        $model = $hutang instanceof HutangPajak
            ? $hutang
            : HutangPajak::withoutGlobalScope('lembaga')->find(
                is_object($hutang) ? (string) $hutang->id : (string) $hutang
            );

        if ($model === null) {
            throw new \RuntimeException('Kewajiban pajak untuk bukti setor tidak ditemukan.');
        }

        return app(TaxRemittanceEvidenceService::class)->verifikasi(
            $model,
            [
                'nominal_setor' => $nominal ?? (string) $model->jumlah_pajak,
                'nomor_referensi' => $referensi ?? 'REF-'.strtoupper(Str::random(10)),
                'tanggal_setor' => $tanggal ?? now()->toDateString(),
                'jenis_bukti' => $jenisBukti,
            ],
            $verifierId,
        );
    }
}
