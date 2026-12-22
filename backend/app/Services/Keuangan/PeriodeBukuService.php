<?php

namespace App\Services\Keuangan;

use App\Models\JurnalUmum;
use App\Models\PeriodeTutup;
use Carbon\Carbon;

/**
 * PeriodeBukuService — arah kalender tahun buku dan kelayakannya.
 *
 * Arah Product Owner (disetujui): tahun buku berjalan **1 Januari sampai
 * 31 Desember**. Arah itu diterapkan sebagai **default** dan divalidasi,
 * bukan diasumsikan diam-diam:
 *
 *   - bila pemanggil menyebut periode sendiri, periode itu dipakai apa
 *     adanya dan perbedaan terhadap tahun buku kalender **diumumkan**
 *     sebagai peringatan;
 *   - kelayakan per lembaga dan tahun buku historis dicek dari bukti
 *     yang ada (riwayat penutupan tahunan, dan kapan data lembaga
 *     pertama kali muncul);
 *   - saldo dan hasil tahun historis **tidak pernah** diubah, di-backfill,
 *     atau ditafsir ulang karena arah kalender baru.
 */
class PeriodeBukuService
{
    /** Bulan pertama tahun buku menurut arah kalender. */
    public const BULAN_AWAL = 1;

    /** Bulan terakhir tahun buku menurut arah kalender. */
    public const BULAN_AKHIR = 12;

    /**
     * Window kalender penuh untuk satu tahun buku.
     *
     * @return array{periode_awal: string, periode_akhir: string, tanggal: string}
     */
    public function windowKalender(int $tahun): array
    {
        return [
            'periode_awal' => $tahun.'-'.sprintf('%02d', self::BULAN_AWAL).'-01',
            'periode_akhir' => $tahun.'-'.sprintf('%02d', self::BULAN_AKHIR).'-31',
            'tanggal' => $tahun.'-'.sprintf('%02d', self::BULAN_AKHIR).'-31',
        ];
    }

    /**
     * Window efektif untuk satu penutupan tahun buku.
     *
     * Parameter pemanggil dipakai apa adanya. Yang tidak disebut diisi
     * dari arah kalender Product Owner — pemanggil tidak perlu tahu
     * kalender, dan kalender tidak perlu diasumsikan pemanggil.
     *
     * @param  array<string, mixed>  $params
     * @return array{periode_awal: string, periode_akhir: string, tanggal: string, sumber: string}
     */
    public function windowEfektif(int $tahun, array $params = []): array
    {
        $kalender = $this->windowKalender($tahun);

        $awal = $this->isi($params['periode_awal'] ?? null);
        $akhir = $this->isi($params['periode_akhir'] ?? null);
        $tanggal = $this->isi($params['tanggal'] ?? null);

        $sumber = 'panggil';

        if ($awal === null || $akhir === null) {
            $awal = $awal ?? $kalender['periode_awal'];
            $akhir = $akhir ?? $kalender['periode_akhir'];
            $sumber = 'kalender_po';
        }

        // Tanggal penutupan default-nya akhir periode yang diminta.
        if ($tanggal === null) {
            $tanggal = $akhir;
        }

        return [
            'periode_awal' => $awal,
            'periode_akhir' => $akhir,
            'tanggal' => $tanggal,
            'sumber' => $sumber,
        ];
    }

    /**
     * Kelayakan arah kalender untuk satu lembaga dan satu tahun buku.
     *
     * Tidak ada yang diubah di sini: hasilnya hanya laporan. Blocker
     * dikembalikan terpisah karena pemisahan "tahun buku" yang tidak
     * sesuai arah kalender tidak otomatis membatalkan periode yang
     * diminta pemanggil.
     *
     * @param  array{periode_awal: string, periode_akhir: string, tanggal: string, sumber?: string}  $window
     * @return array{blocker: array<int, string>, peringatan: array<int, string>}
     */
    public function kelayakan(?string $lembagaId, int $tahun, array $window): array
    {
        $blocker = [];
        $peringatan = [];

        $kalender = $this->windowKalender($tahun);

        // ── Periode yang diminta vs arah kalender ──────────────────────
        if (($window['periode_awal'] ?? null) !== $kalender['periode_awal']
            || ($window['periode_akhir'] ?? null) !== $kalender['periode_akhir']) {
            $peringatan[] = 'Periode yang diminta ('.$window['periode_awal'].' – '.$window['periode_akhir'].') '
                .'bukan tahun buku kalender penuh (1 Januari – 31 Desember) sesuai arah Product Owner. '
                .'Periode tersebut tetap diproses apa adanya; hasil tahun historis tidak diubah.';
        }

        if (! $lembagaId) {
            return ['blocker' => $blocker, 'peringatan' => $peringatan];
        }

        // ── Riwayat penutupan tahunan yang tidak sesuai arah kalender ──
        foreach ($this->riwayatTidakSelaras($lembagaId) as $riwayat) {
            $peringatan[] = 'Tahun buku '.$riwayat['tahun'].' sebelumnya ditutup pada tanggal '
                .$riwayat['tanggal'].', bukan 31 Desember. Periode historis itu tidak diubah otomatis; '
                .'pemisahan laba berjalan memakai arah kalender 1 Januari – 31 Desember.';
        }

        // ── Data lembaga yang belum mencakup tahun buku penuh ──────────
        $awalData = $this->awalTransaksi($lembagaId);

        if ($awalData !== null && $awalData->gt(Carbon::create($tahun, self::BULAN_AWAL, 1)->startOfDay())) {
            $peringatan[] = 'Transaksi pertama lembaga ini tercatat pada '.$awalData->toDateString()
                .', sehingga tahun buku kalender penuh '.$tahun.' tidak seluruhnya tercakup. '
                .'Periode tidak diisi ulang; selisih periode yang tidak terlayani ditampilkan apa adanya.';
        }

        return ['blocker' => $blocker, 'peringatan' => $peringatan];
    }

    /**
     * Tahun buku yang ditutup dengan tanggal bukan 31 Desember.
     *
     * Dua bukti sah, sama seperti yang dipakai `PeriodeTutupService`:
     * jurnal penutup tahunan, dan bulan penutup yang terkunci dengan
     * catatan penutupan tahun buku (untuk tahun tanpa hasil, yang tidak
     * menghasilkan jurnal).
     *
     * @return array<int, array{tahun: int, tanggal: string}>
     */
    public function riwayatTidakSelaras(string $lembagaId): array
    {
        $hasil = [];

        $jurnals = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('ref_type', PenutupanTahunService::REF_JURNAL_PENUTUP)
            ->orderBy('tanggal')
            ->get(['tanggal']);

        foreach ($jurnals as $jurnal) {
            $tanggal = Carbon::parse($jurnal->tanggal);
            $tahun = (int) $tanggal->year;

            if ($tanggal->month !== self::BULAN_AKHIR || $tanggal->day !== 31) {
                $hasil[] = ['tahun' => $tahun, 'tanggal' => $tanggal->toDateString()];
            }
        }

        // Tahun buku tanpa hasil: tidak ada jurnal penutup, tapi bulan
        // penutupnya terkunci dengan catatan penutupan tahun buku.
        $periodes = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('catatan', 'like', 'Penutupan tahun buku %')
            ->get(['tahun', 'bulan']);

        foreach ($periodes as $periode) {
            $tahun = (int) $periode->tahun;
            $bulan = (int) $periode->bulan;

            if ($bulan === self::BULAN_AKHIR) {
                continue;
            }

            // Tahun yang sama sudah punya bukti jurnal — jangan diulang.
            if (collect($hasil)->contains(fn (array $r): bool => $r['tahun'] === $tahun)) {
                continue;
            }

            $hasil[] = [
                'tahun' => $tahun,
                'tanggal' => Carbon::create($tahun, $bulan, 1)->endOfMonth()->toDateString(),
            ];
        }

        return $hasil;
    }

    /**
     * Tanggal transaksi pertama milik satu lembaga.
     */
    private function awalTransaksi(string $lembagaId): ?Carbon
    {
        $tanggal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->min('tanggal');

        return $tanggal === null ? null : Carbon::parse($tanggal);
    }

    private function isi(mixed $nilai): ?string
    {
        if (! is_string($nilai)) {
            return null;
        }

        $nilai = trim($nilai);

        return $nilai === '' ? null : $nilai;
    }
}
