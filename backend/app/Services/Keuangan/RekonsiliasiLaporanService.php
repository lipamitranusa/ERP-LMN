<?php

namespace App\Services\Keuangan;

use App\Models\Coa;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * RekonsiliasiLaporanService — konsistensi antar-laporan akuntansi.
 *
 * Laporan akuntansi pada aplikasi ini saling merujuk sumber yang sama
 * (`jurnal_umum` + `jurnal_umum_detail`), tapi tidak selalu dihitung dengan
 * potongan yang sama. Service ini memeriksa apakah mereka konsisten
 * satu sama lain dan **melaporkan selisih apa adanya** — tidak pernah
 * membuat jurnal penyeimbang atau memaksa angka agar terlihat cocok.
 *
 * Yang diperiksa:
 *
 *   1. **Neraca saldo seimbang** — total debit sama dengan total kredit.
 *   2. **Neraca seimbang** — aset = kewajiban + ekuitas.
 *   3. **Neraca cocok dengan neraca saldo** — saldo setiap akun pada
 *      neraca sama dengan saldo akhir akun yang sama pada neraca saldo.
 *   4. **Laba rugi cocok dengan ekuitas** — hasil tahun berjalan pada
 *      neraca sama dengan laba rugi YTD, setelah memperhitungkan
 *      pemindahan hasil oleh jurnal penutup tahunan.
 *   5. **Arus kas cocok dengan buku besar** — saldo kas awal + kenaikan
 *      sama dengan saldo kas akhir menurut buku besar.
 *
 * Semua perhitungan uang memakai `Desimal` (BCMath) dan selisih
 *presented sebagai nilai bertanda, bukan boolean.
 */
class RekonsiliasiLaporanService
{
    public function __construct(
        private LaporanKeuanganService $laporan,
        private NeracaService $neracaService,
    ) {}

    /**
     * @param  array{tahun?: int|string|null, bulan?: int|string|null}  $filters
     * @return array<string, mixed>
     */
    public function rekonsiliasi(array $filters = []): array
    {
        $tahun = (int) ($filters['tahun'] ?? now()->year);
        $bulan = $filters['bulan'] ?? null;
        $bulan = ($bulan !== null && $bulan !== '' && (int) $bulan >= 1 && (int) $bulan <= 12)
            ? (int) $bulan
            : null;

        $sampai = $bulan
            ? Carbon::create($tahun, $bulan, 1)->endOfMonth()
            : Carbon::create($tahun, 12, 31)->endOfYear();

        $dari = $bulan
            ? Carbon::create($tahun, $bulan, 1)->startOfMonth()
            : Carbon::create($tahun, 1, 1)->startOfYear();

        $laporanFilters = ['tahun' => $tahun];

        if ($bulan !== null) {
            $laporanFilters['bulan'] = $bulan;
        }

        $neracaSaldo = $this->laporan->neracaSaldo($laporanFilters);
        $labaRugi = $this->laporan->labaRugi($laporanFilters);
        $neraca = $this->neracaService->neraca(['tanggal' => $sampai->toDateString()]);
        $arusKas = $this->laporan->arusKas($laporanFilters);

        $peringatan = [];

        // ── 1. Neraca saldo seimbang ────────────────────────────────────
        $selisihTb = Desimal::dari((string) $neracaSaldo['selisih'], 'selisih neraca saldo');

        // ── 2. Neraca seimbang ──────────────────────────────────────────
        $selisihNeraca = Desimal::dari((string) $neraca['selisih'], 'selisih neraca');

        // ── 3. Neraca vs neraca saldo (per akun) ─────────────────────────
        [$selisihAkun, $akunTidakCocok] = $this->bandingkanNeracaDenganSaldo($neraca, $neracaSaldo);

        // ── 4. Laba rugi vs ekuitas ──────────────────────────────────────
        $transferPenutup = $this->efekJurnalPenutup($tahun, $bulan, $sampai);
        $labaNeraca = Desimal::dari((string) $neraca['ekuitas']['laba_rugi_berjalan'], 'laba berjalan');
        $labaYtd = Desimal::dari((string) $labaRugi['laba_rugi_ytd'], 'laba rugi ytd');

        // Hasil tahun berjalan pada neraca = hasil sebelum penutupan
        // ditambah efek jurnal penutup (yang memindahkan hasil ke ekuitas).
        $hasilSebelumPenutup = Desimal::kurang($labaNeraca, $transferPenutup);
        $selisihLaba = Desimal::kurang($labaYtd, $hasilSebelumPenutup);

        if (! Desimal::samaDengan($transferPenutup, Desimal::nol())) {
            $peringatan[] = 'Tahun buku ini sudah ditutup: jurnal penutup memindahkan hasil sebesar '.$transferPenutup.' ke akun ekuitas. Laba rugi YTD sengaja tidak berubah.';
        }

        // ── 5. Arus kas vs buku besar ────────────────────────────────────
        $selisihKas = Desimal::dari((string) $arusKas['selisih'], 'selisih arus kas');

        if (! ($arusKas['lengkap'] ?? true)) {
            $peringatan[] = 'Ada pergerakan kas yang belum terklasifikasi. Selisih arus kas terhadap buku besar belum bisa dianggap final.';
        }

        if (! ($neraca['lengkap'] ?? true)) {
            $peringatan[] = 'Neraca belum lengkap: ada akun yang tidak bisa dipetakan. Selisih neraca belum bisa dianggap final.';
        }

        $cek = [
            $this->baris('trial_balance_seimbang', 'Neraca saldo seimbang', $selisihTb, 'Total debit harus sama dengan total kredit.'),
            $this->baris('neraca_seimbang', 'Neraca seimbang', $selisihNeraca, 'Aset harus sama dengan kewajiban + ekuitas.'),
            $this->baris('neraca_cocok_dengan_neraca_saldo', 'Neraca cocok dengan neraca saldo', $selisihAkun, 'Saldo setiap akun pada neraca harus sama dengan saldo akhir akun yang sama pada neraca saldo.'),
            $this->baris('laba_rugi_cocok_dengan_ekuitas', 'Laba rugi cocok dengan ekuitas', $selisihLaba, 'Laba rugi YTD harus sama dengan hasil tahun berjalan pada neraca, setelah memperhitungkan jurnal penutup.'),
            $this->baris('arus_kas_cocok_dengan_buku_besar', 'Arus kas cocok dengan buku besar', $selisihKas, 'Saldo kas awal + kenaikan harus sama dengan saldo kas akhir menurut buku besar.'),
        ];

        $selisih = [
            'trial_balance' => $selisihTb,
            'neraca' => $selisihNeraca,
            'neraca_neraca_saldo' => $selisihAkun,
            'laba_rugi' => $selisihLaba,
            'arus_kas' => $selisihKas,
        ];

        $lengkap = true;

        foreach ($selisih as $nilai) {
            if (! Desimal::samaDengan($nilai, Desimal::nol())) {
                $lengkap = false;
            }
        }

        return [
            'periode' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
                'dari' => $dari->toDateString(),
                'sampai' => $sampai->toDateString(),
            ],
            'cek' => $cek,
            'selisih' => $selisih,
            'lengkap' => $lengkap,
            'akun_tidak_cocok' => $akunTidakCocok,
            'peringatan' => $peringatan,
            'ringkasan' => [
                'total_aset' => (string) $neraca['total_aset'],
                'total_kewajiban' => (string) $neraca['total_kewajiban'],
                'total_ekuitas' => (string) $neraca['total_ekuitas'],
                'laba_rugi_ytd' => (string) $labaRugi['laba_rugi_ytd'],
                'transfer_penutup' => $transferPenutup,
            ],
        ];
    }

    // ═══════════════════════════════════════════════════════════════════
    // Private helpers
    // ═══════════════════════════════════════════════════════════════════

    /**
     * @return array{0: string, 1: array<int, array<string, mixed>>}
     */
    private function bandingkanNeracaDenganSaldo(array $neraca, array $neracaSaldo): array
    {
        $barisNeraca = [];

        foreach (['aset', 'kewajiban', 'ekuitas', 'akun_nominal'] as $bagian) {
            foreach ((array) ($neraca[$bagian]['items'] ?? []) as $item) {
                $barisNeraca[(string) $item['id']] = $item;
            }
        }

        $total = Desimal::nol();
        $tidakCocok = [];

        foreach ((array) $neracaSaldo['akun'] as $baris) {
            $coa = Coa::withoutGlobalScope('lembaga')->find((string) $baris['id']);

            if (! $coa instanceof Coa) {
                continue;
            }

            $kelompok = $this->neracaService->kelompokAkun($coa);

            if ($kelompok === null) {
                // Akun tanpa pemetaan tidak masuk ke laporan mana pun;
                // ketidakcocokannya dilaporkan lewat status kelengkapan.
                continue;
            }

            $saldoTb = Desimal::kurang(
                Desimal::dari((string) $baris['saldo_akhir_debit'], 'saldo debit'),
                Desimal::dari((string) $baris['saldo_akhir_kredit'], 'saldo kredit')
            );

            $expected = $kelompok === NeracaService::KELOMPOK_ASET
                ? $saldoTb
                : Desimal::kurang(Desimal::nol(), $saldoTb);

            $item = $barisNeraca[(string) $baris['id']] ?? null;

            if ($item === null) {
                $tidakCocok[] = [
                    'coa_id' => (string) $baris['id'],
                    'kode' => $baris['kode'],
                    'alasan' => 'tidak_ada_di_neraca',
                    'saldo_neraca_saldo' => $expected,
                    'saldo_neraca' => Desimal::nol(),
                ];

                $total = Desimal::tambah($total, $expected);

                continue;
            }

            $saldoNeraca = Desimal::dari((string) $item['saldo'], 'saldo neraca');
            $selisih = Desimal::kurang($saldoNeraca, $expected);

            if (! Desimal::samaDengan($selisih, Desimal::nol())) {
                $tidakCocok[] = [
                    'coa_id' => (string) $baris['id'],
                    'kode' => $baris['kode'],
                    'alasan' => 'saldo_berbeda',
                    'saldo_neraca_saldo' => $expected,
                    'saldo_neraca' => $saldoNeraca,
                    'selisih' => $selisih,
                ];
            }

            $total = Desimal::tambah($total, $selisih);
        }

        return [$total, $tidakCocok];
    }

    /**
     * Efek jurnal penutup tahunan terhadap akun nominal.
     *
     * Nilai negatif berarti hasil tahun buku dipindahkan keluar dari akun
     * nominal (laba positif di moved ke ekuitas).
     */
    private function efekJurnalPenutup(int $tahun, ?int $bulan, Carbon $sampai): string
    {
        $coas = Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', (string) session('lembaga_id'))
            ->get();

        $nominalIds = $coas
            ->filter(fn (Coa $c) => in_array($c->jenis, [
                Coa::JENIS_PENDAPATAN,
                Coa::JENIS_PENDAPATAN_LAIN,
                Coa::JENIS_BEBAN,
                Coa::JENIS_BEBAN_LAIN,
            ], true))
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        if ($nominalIds === []) {
            return Desimal::nol();
        }

        $baris = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.lembaga_id', (string) session('lembaga_id'))
            ->where('jurnal_umum.ref_type', PenutupanTahunService::REF_JURNAL_PENUTUP)
            ->where('jurnal_umum.tanggal', '<=', $sampai->toDateString())
            ->whereIn('jurnal_umum_detail.coa_id', $nominalIds)
            ->selectRaw('COALESCE(SUM(jurnal_umum_detail.debit), 0) as d, COALESCE(SUM(jurnal_umum_detail.kredit), 0) as k')
            ->first();

        $debit = Desimal::dari((string) ($baris->d ?? 0), 'debit penutup');
        $kredit = Desimal::dari((string) ($baris->k ?? 0), 'kredit penutup');

        return Desimal::kurang($kredit, $debit);
    }

    /**
     * @return array<string, mixed>
     */
    private function baris(string $kode, string $label, string $selisih, string $ketentuan): array
    {
        return [
            'kode' => $kode,
            'label' => $label,
            'selisih' => $selisih,
            'status' => Desimal::samaDengan($selisih, Desimal::nol()) ? 'seimbang' : 'selisih',
            'ketentuan' => $ketentuan,
        ];
    }
}
