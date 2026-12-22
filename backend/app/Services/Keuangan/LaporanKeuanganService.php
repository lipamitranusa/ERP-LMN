<?php

namespace App\Services\Keuangan;

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * LaporanKeuanganService — laporan keuangan dari jurnal umum.
 *
 * Sumber kebenaran: `jurnal_umum` + `jurnal_umum_detail`. LedgerEntry lama
 * tidak dipakai karena akuntansi sekarang ber jurnal akrual (lihat
 * AccrualJournalService) dan buku besar/dasbor juga hanya membaca jurnal.
 *
 * Tiga laporan:
 *   - neracaSaldo() — Neraca Saldo (Trial Balance): saldo tiap akun.
 *   - labaRugi()    — Laba Rugi: pendapatan vs beban, periode & YTD.
 *   - arusKas()     — Arus Kas: aktivitas operasi/investasi/pendanaan.
 */
class LaporanKeuanganService
{
    /**
     * Tipe jurnal yang tidak pernah menghasilkan arus kas.
     *
     * Jurnal penutup tahunan hanya memindahkan saldo akun nominal ke akun
     * modal — tidak ada perpindahan kas di dalamnya.
     */
    public const REF_TANPA_ARUS_KAS = ['jurnal_penutup_tahun'];

    public function __construct(
        private AccountingService $accounting,
        private PeriodeTutupService $periodeTutup,
    ) {}

    // ═══════════════════════════════════════════════════════════════════════
    // Neraca Saldo / Trial Balance
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Neraca Saldo — saldo tiap akun (kumulatif) beserta mutasi periode.
     *
     * Kolom debit/kredit memakai saldo bruto (debit − kredit) tanpa
     * pemindahan ke sisi normal, sehingga total debit selalu sama dengan
     * total kredit selama seluruh jurnal balanced.
     */
    public function neracaSaldo(array $filters = []): array
    {
        [$dari, $sampai, $tahun, $bulan] = $this->periode($filters);

        $mutasi = $this->agregat(fn ($j) => $j->whereBetween('tanggal', [$dari->toDateString(), $sampai->toDateString()]));
        $sebelum = $this->agregat(fn ($j) => $j->where('tanggal', '<', $dari->toDateString()));

        $coas = Coa::query()->get()->keyBy('id');

        $akun = [];
        $total = [
            'saldo_awal_debit' => 0.0,
            'saldo_awal_kredit' => 0.0,
            'mutasi_debit' => 0.0,
            'mutasi_kredit' => 0.0,
            'saldo_akhir_debit' => 0.0,
            'saldo_akhir_kredit' => 0.0,
        ];

        foreach ($coas as $id => $coa) {
            $m = $mutasi[$id] ?? ['debit' => 0.0, 'kredit' => 0.0];
            $s = $sebelum[$id] ?? ['debit' => 0.0, 'kredit' => 0.0];

            $saldoAwal = $s['debit'] - $s['kredit'];
            $mutasiNet = $m['debit'] - $m['kredit'];
            $saldoAkhir = $saldoAwal + $mutasiNet;

            // Akun tanpa riwayat apa pun tidak ditampilkan — trial balance
            // tanpa aktivitas hanya menambah noise.
            if (abs($saldoAwal) < 0.005 && abs($mutasiNet) < 0.005) {
                continue;
            }

            $akun[] = [
                'id' => $coa->id,
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'jenis' => $coa->jenis,
                'jenis_label' => Coa::$JENIS_LABEL[$coa->jenis] ?? $coa->jenis,
                'kelompok' => $coa->kelompok,
                'saldo_awal_debit' => round(max(0, $saldoAwal), 2),
                'saldo_awal_kredit' => round(max(0, -$saldoAwal), 2),
                'mutasi_debit' => round($m['debit'], 2),
                'mutasi_kredit' => round($m['kredit'], 2),
                'saldo_akhir_debit' => round(max(0, $saldoAkhir), 2),
                'saldo_akhir_kredit' => round(max(0, -$saldoAkhir), 2),
            ];

            $total['saldo_awal_debit'] += max(0, $saldoAwal);
            $total['saldo_awal_kredit'] += max(0, -$saldoAwal);
            $total['mutasi_debit'] += $m['debit'];
            $total['mutasi_kredit'] += $m['kredit'];
            $total['saldo_akhir_debit'] += max(0, $saldoAkhir);
            $total['saldo_akhir_kredit'] += max(0, -$saldoAkhir);
        }

        foreach ($total as $key => $value) {
            $total[$key] = round($value, 2);
        }

        return [
            'periode' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
                'dari' => $dari->toDateString(),
                'sampai' => $sampai->toDateString(),
                ...$this->statusPeriode($tahun, $bulan),
            ],
            'akun' => $akun,
            'total' => $total,
            // Selisih harus 0 bila seluruh jurnal balanced.
            'selisih' => round($total['saldo_akhir_debit'] - $total['saldo_akhir_kredit'], 2),
            'seimbang' => abs($total['saldo_akhir_debit'] - $total['saldo_akhir_kredit']) < 0.01,
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Laba Rugi
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Laba Rugi — pendapatan dikurangi beban.
     *
     * Setiap akun ditampilkan dua kolom: mutasi periode berjalan dan
     * akumulasi sejak awal tahun (YTD) s.d. akhir periode.
     */
    public function labaRugi(array $filters = []): array
    {
        [$dari, $sampai, $tahun, $bulan] = $this->periode($filters);

        $awalTahun = Carbon::create($tahun, 1, 1)->startOfYear();

        // Jurnal penutup tahunan dikecualikan: kalau ikut dihitung, laba
        // tahun yang sudah ditutup akan terlihat nol dan laporan laba rugi
        // tahun sebelumnya berubahretroaktif.
        $periode = $this->agregat(
            fn ($j) => $j->whereBetween('tanggal', [$dari->toDateString(), $sampai->toDateString()]),
            true
        );
        $ytd = $this->agregat(
            fn ($j) => $j->whereBetween('tanggal', [$awalTahun->toDateString(), $sampai->toDateString()]),
            true
        );

        $coas = Coa::query()->get()->keyBy('id');

        $kelompok = [
            'pendapatan' => ['items' => [], 'total_periode' => 0.0, 'total_ytd' => 0.0],
            'beban' => ['items' => [], 'total_periode' => 0.0, 'total_ytd' => 0.0],
        ];

        foreach ($coas as $id => $coa) {
            $isPendapatan = in_array($coa->jenis, [Coa::JENIS_PENDAPATAN, Coa::JENIS_PENDAPATAN_LAIN], true);
            $isBeban = in_array($coa->jenis, [Coa::JENIS_BEBAN, Coa::JENIS_BEBAN_LAIN], true);

            if (! $isPendapatan && ! $isBeban) {
                continue;
            }

            $p = $periode[$id] ?? ['debit' => 0.0, 'kredit' => 0.0];
            $y = $ytd[$id] ?? ['debit' => 0.0, 'kredit' => 0.0];

            // Pendapatan normalnya kredit, beban normalnya debit.
            $netPeriode = $isPendapatan ? $p['kredit'] - $p['debit'] : $p['debit'] - $p['kredit'];
            $netYtd = $isPendapatan ? $y['kredit'] - $y['debit'] : $y['debit'] - $y['kredit'];

            if (abs($netPeriode) < 0.005 && abs($netYtd) < 0.005) {
                continue;
            }

            $key = $isPendapatan ? 'pendapatan' : 'beban';

            $kelompok[$key]['items'][] = [
                'id' => $coa->id,
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'jenis' => $coa->jenis,
                'jenis_label' => Coa::$JENIS_LABEL[$coa->jenis] ?? $coa->jenis,
                'nilai_periode' => round($netPeriode, 2),
                'nilai_ytd' => round($netYtd, 2),
            ];

            $kelompok[$key]['total_periode'] += $netPeriode;
            $kelompok[$key]['total_ytd'] += $netYtd;
        }

        foreach ($kelompok as $key => $data) {
            $kelompok[$key]['total_periode'] = round($data['total_periode'], 2);
            $kelompok[$key]['total_ytd'] = round($data['total_ytd'], 2);
        }

        $labaPeriode = round($kelompok['pendapatan']['total_periode'] - $kelompok['beban']['total_periode'], 2);
        $labaYtd = round($kelompok['pendapatan']['total_ytd'] - $kelompok['beban']['total_ytd'], 2);

        return [
            'periode' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
                'dari' => $dari->toDateString(),
                'sampai' => $sampai->toDateString(),
                'ytd_dari' => $awalTahun->toDateString(),
                ...$this->statusPeriode($tahun, $bulan),
            ],
            'pendapatan' => $kelompok['pendapatan'],
            'beban' => $kelompok['beban'],
            'laba_rugi_periode' => $labaPeriode,
            'laba_rugi_ytd' => $labaYtd,
            'status' => $labaPeriode >= 0 ? 'laba' : 'rugi',
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Arus Kas
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Arus Kas — metode langsung, diturunkan dari pergerakan akun kas & bank.
     *
     * Untuk tiap jurnal yang menyentuh kas/bank:
     *   - debit pada kas  → kas masuk, dipasangkan dengan baris kredit lawannya.
     *   - kredit pada kas → kas keluar, dipasangkan dengan baris debit lawannya.
     *
     * **Perpindahan internal antar kas/bank milik entitas yang sama**
     * (Dr 1102 / Cr 1103) **bukan** arus kas entitas: bagian internal
     * dipotong lebih dulu sehingga tidak masuk ke `total_masuk`,
     * `total_keluar`, maupun CFO/CFI/CFF. Yang tersisa — bagian eksternal
     * dari jurnal campuran — tetap dihitung.
     *
     * Baris yang tidak punya pasangan kas/non-kas yang bisa dipetakan
     * dilaporkan terpisah di `tanpa_klasifikasi`. Movemen tersebut tetap
     * dihitung dalam total pergerakan kas, tetapi **tidak** dialokasikan ke
     * aktivitas mana pun, dan selisih terhadap buku besar dilaporkan
     * apa adanya — tidak dipaksa menjadi nol.
     */
    public function arusKas(array $filters = []): array
    {
        [$dari, $sampai, $tahun, $bulan] = $this->periode($filters);

        $kasCoaIds = $this->accounting->akunKasBank()->pluck('id')->all();

        $jurnals = JurnalUmum::query()
            ->whereBetween('tanggal', [$dari->toDateString(), $sampai->toDateString()])
            ->with(['details.coa'])
            ->orderBy('tanggal')
            ->orderBy('created_at')
            ->get();

        $activities = [
            'operasi' => $this->aktivitasKosong(),
            'investasi' => $this->aktivitasKosong(),
            'pendanaan' => $this->aktivitasKosong(),
        ];
        $tanpaKlasifikasi = $this->aktivitasKosong();
        $transferInternal = 0.0;

        foreach ($jurnals as $jurnal) {
            // Jurnal penutup hanya memindahkan saldo akun nominal ke modal —
            // tidak ada perpindahan kas, jadi tidak boleh muncul sebagai
            // arus kas.
            if (in_array((string) $jurnal->ref_type, self::REF_TANPA_ARUS_KAS, true)) {
                continue;
            }

            $details = $jurnal->details ?? collect();
            if ($details->isEmpty()) {
                continue;
            }

            $kasDebit = 0.0;
            $kasKredit = 0.0;
            foreach ($details as $d) {
                if (! in_array($d->coa_id, $kasCoaIds, true)) {
                    continue;
                }
                $kasDebit += (float) $d->debit;
                $kasKredit += (float) $d->kredit;
            }

            if ($kasDebit < 0.005 && $kasKredit < 0.005) {
                continue;
            }

            // Bagian internal: kas masuk dan kas keluar yang saling
            // meniadakan di dalam entitas yang sama. Sisanya adalah
            // pergerakan kas eksternal.
            $internal = min($kasDebit, $kasKredit);
            $transferInternal += $internal;

            $sisaMasuk = $kasDebit - $internal;
            $sisaKeluar = $kasKredit - $internal;

            // Lawan sisi kas masuk: baris kredit non-kas. Lawan sisi kas
            // keluar: baris debit non-kas.
            $lawanMasuk = $details->filter(fn ($d) => ! in_array($d->coa_id, $kasCoaIds, true) && (float) $d->kredit > 0);
            $lawanKeluar = $details->filter(fn ($d) => ! in_array($d->coa_id, $kasCoaIds, true) && (float) $d->debit > 0);

            $this->alokasikan($activities, $tanpaKlasifikasi, $lawanMasuk, $sisaMasuk, 'masuk');
            $this->alokasikan($activities, $tanpaKlasifikasi, $lawanKeluar, $sisaKeluar, 'keluar');
        }

        // Saldo kas: kumulatif s.d. sebelum periode, dan kumulatif s.d. akhir periode.
        $kasAwal = $this->saldoKas($kasCoaIds, $dari->copy()->subDay());
        $kasAkhir = $this->saldoKas($kasCoaIds, $sampai);

        $totalMasuk = 0.0;
        $totalKeluar = 0.0;
        foreach ($activities as $key => $a) {
            $activities[$key]['total_masuk'] = round($a['total_masuk'], 2);
            $activities[$key]['total_keluar'] = round($a['total_keluar'], 2);
            $activities[$key]['net'] = round($a['total_masuk'] - $a['total_keluar'], 2);
            $totalMasuk += $a['total_masuk'];
            $totalKeluar += $a['total_keluar'];
        }
        $tanpaKlasifikasi['total_masuk'] = round($tanpaKlasifikasi['total_masuk'], 2);
        $tanpaKlasifikasi['total_keluar'] = round($tanpaKlasifikasi['total_keluar'], 2);
        $tanpaKlasifikasi['net'] = round($tanpaKlasifikasi['total_masuk'] - $tanpaKlasifikasi['total_keluar'], 2);

        // Movemen yang tidak bisa diklasifikasi tetap bagian dari
        // pergerakan kas, tetapi tidak masuk ke CFO/CFI/CFF.
        $totalMasuk += $tanpaKlasifikasi['total_masuk'];
        $totalKeluar += $tanpaKlasifikasi['total_keluar'];

        $kenaikan = round($totalMasuk - $totalKeluar, 2);
        $belumTerklasifikasi = round($tanpaKlasifikasi['total_masuk'] + $tanpaKlasifikasi['total_keluar'], 2);

        $peringatan = [];

        if ($belumTerklasifikasi > 0.005) {
            $peringatan[] = 'Ada pergerakan kas yang lawannya tidak bisa dipetakan ke aktivitas operasi, investasi, atau pendanaan. Nilainya termasuk dalam total pergerakan kas, tetapi tidak dialokasikan ke aktivitas mana pun.';
        }

        // Asal klasifikasi kas/bank — dilaporkan supaya pembaca tahu
        // akun mana yang dihitung sebagai kas dan dari mana daftar itu
        // berasal (penunjuk eksplisit lembaga atau konvensi kode warisan).
        $klasifikasiKas = $this->accounting->sumberKlasifikasiKasBank();

        return [
            'periode' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
                'dari' => $dari->toDateString(),
                'sampai' => $sampai->toDateString(),
                ...$this->statusPeriode($tahun, $bulan),
            ],
            'kas_awal' => round($kasAwal, 2),
            'aktivitas' => $activities,
            'tanpa_klasifikasi' => $tanpaKlasifikasi,
            'transfer_internal' => round($transferInternal, 2),
            'total_masuk' => round($totalMasuk, 2),
            'total_keluar' => round($totalKeluar, 2),
            'kenaikan_kas' => $kenaikan,
            'kas_akhir' => round($kasAwal + $kenaikan, 2),
            'kas_akhir_buku' => round($kasAkhir, 2),
            'selisih' => round($kasAwal + $kenaikan - $kasAkhir, 2),
            'lengkap' => $belumTerklasifikasi <= 0.005,
            'peringatan' => $peringatan,
            'klasifikasi_kas' => [
                'sumber' => $klasifikasiKas['sumber'],
                'akun_eksplisit' => $klasifikasiKas['akun_eksplisit'],
                'akun_warisan' => $klasifikasiKas['akun_warisan'],
                'akun_ditolak' => $klasifikasiKas['akun_ditolak'],
                'keterbatasan' => $this->accounting->keterbatasanAkunKasBank(),
            ],
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Private helpers
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Ringkasan periode: [dari, sampai, tahun, bulan].
     *
     * Tanpa `bulan` → satu tahun penuh; dengan `bulan` → satu bulan.
     */
    private function periode(array $filters): array
    {
        $tahun = (int) ($filters['tahun'] ?? now()->year);
        $bulan = $filters['bulan'] ?? null;
        $bulan = ($bulan !== null && $bulan !== '' && (int) $bulan >= 1 && (int) $bulan <= 12) ? (int) $bulan : null;

        if ($bulan) {
            $dari = Carbon::create($tahun, $bulan, 1)->startOfMonth();
            $sampai = Carbon::create($tahun, $bulan, 1)->endOfMonth();
        } else {
            $dari = Carbon::create($tahun, 1, 1)->startOfYear();
            $sampai = Carbon::create($tahun, 12, 31)->endOfYear();
        }

        return [$dari, $sampai, $tahun, $bulan];
    }

    /**
     * Status tutup buku untuk periode laporan.
     *
     * Laporan dari periode yang sudah ditutup bersifat final — tidak ada
     * jurnal baru yang boleh masuk ke periode tersebut.
     *
     * @return array{tertutup: bool, sebagian_tertutup: bool, jumlah_bulan_tertutup: int, jumlah_bulan: int}
     */
    private function statusPeriode(int $tahun, ?int $bulan): array
    {
        return $this->periodeTutup->statusLaporan($tahun, $bulan);
    }

    /**
     * Agregasi debit/kredit per akun untuk sekumpulan jurnal.
     *
     * @param  callable  $filter  Filterapplied pada query jurnal.
     * @param  bool  $tanpaJurnalPenutup  True → jurnal penutup tahunan
     *                                    dikecualikan dari agregasi.
     * @return array<string, array{debit: float, kredit: float}>
     */
    private function agregat(callable $filter, bool $tanpaJurnalPenutup = false): array
    {
        $query = JurnalUmumDetail::query()
            ->whereHas('jurnal', $filter)
            ->groupBy('jurnal_umum_detail.coa_id')
            ->selectRaw('jurnal_umum_detail.coa_id as coa_id, SUM(jurnal_umum_detail.debit) as debit, SUM(jurnal_umum_detail.kredit) as kredit');

        if ($tanpaJurnalPenutup) {
            $query->whereHas('jurnal', function ($j) {
                $j->whereNull('ref_type')->orWhere('ref_type', '!=', 'jurnal_penutup_tahun');
            });
        }

        $rows = $query->get();

        $result = [];
        foreach ($rows as $row) {
            $result[$row->coa_id] = [
                'debit' => (float) $row->debit,
                'kredit' => (float) $row->kredit,
            ];
        }

        return $result;
    }

    /**
     * Saldo kas & bank kumulatif s.d. tanggal tertentu (inklusif).
     */
    private function saldoKas(array $kasCoaIds, Carbon $sampai): float
    {
        if (empty($kasCoaIds)) {
            return 0.0;
        }

        $row = JurnalUmumDetail::query()
            ->whereIn('coa_id', $kasCoaIds)
            ->whereHas('jurnal', fn ($j) => $j->where('tanggal', '<=', $sampai->toDateString()))
            ->selectRaw('SUM(jurnal_umum_detail.debit) as debit, SUM(jurnal_umum_detail.kredit) as kredit')
            ->first();

        return (float) $row->debit - (float) $row->kredit;
    }

    private function aktivitasKosong(): array
    {
        return [
            'masuk' => [],
            'keluar' => [],
            'total_masuk' => 0.0,
            'total_keluar' => 0.0,
        ];
    }

    /**
     * Alokasikan arus kas ke baris lawanannya secara proporsional.
     *
     * @param  array  $activities  Kunci aktivitas operasi/investasi/pendanaan.
     * @param  array  $tanpaKlasifikasi  _bucket untuk baris yang tak terpetakan.
     * @param  Collection  $lawan  Baris lawan (sudah difilter kas).
     * @param  float  $nominal  Nominal kas masuk/keluar yang dialokasikan.
     * @param  string  $arah  'masuk' atau 'keluar'.
     */
    private function alokasikan(array &$activities, array &$tanpaKlasifikasi, $lawan, float $nominal, string $arah): void
    {
        if ($nominal < 0.005) {
            return;
        }

        if ($lawan->isEmpty()) {
            $tanpaKlasifikasi[$arah][] = [
                'kode' => null,
                'nama' => 'Tanpa counterpart',
                'jumlah' => round($nominal, 2),
            ];
            $tanpaKlasifikasi['total_'.$arah] += $nominal;

            return;
        }

        $totalLawan = 0.0;
        foreach ($lawan as $d) {
            $totalLawan += $arah === 'masuk' ? (float) $d->kredit : (float) $d->debit;
        }

        if ($totalLawan < 0.005) {
            $tanpaKlasifikasi[$arah][] = [
                'kode' => null,
                'nama' => 'Tanpa counterpart',
                'jumlah' => round($nominal, 2),
            ];
            $tanpaKlasifikasi['total_'.$arah] += $nominal;

            return;
        }

        foreach ($lawan as $d) {
            $basis = $arah === 'masuk' ? (float) $d->kredit : (float) $d->debit;
            if ($basis < 0.005) {
                continue;
            }

            $jumlah = round($nominal * ($basis / $totalLawan), 2);
            if ($jumlah < 0.005) {
                continue;
            }

            $coa = $d->coa;

            // Lawan yang jenisnya tidak dikenal tidak boleh dipaksa masuk
            // aktivitas operasi — dilapor sebagai pergerakan kas yang belum
            // terklasifikasi.
            if (! $this->jenisDikenal($coa?->jenis)) {
                $tanpaKlasifikasi[$arah][] = [
                    'kode' => $coa?->kode,
                    'nama' => ($coa?->nama ?? 'Akun tidak dikenal').' — jenis akun tidak dikenal',
                    'jumlah' => $jumlah,
                ];
                $tanpaKlasifikasi['total_'.$arah] += $jumlah;

                continue;
            }

            $aktivitas = $this->klasifikasiAktivitas($coa?->jenis);

            $row = [
                'kode' => $coa?->kode,
                'nama' => $coa?->nama ?? 'Akun tidak dikenal',
                'jumlah' => $jumlah,
            ];

            // Baris dengan jenis akun sama digabung agar tabel tidak berduplikat.
            $existing = null;
            foreach ($activities[$aktivitas][$arah] as $i => $item) {
                if ($item['kode'] === $row['kode'] && $item['nama'] === $row['nama']) {
                    $existing = $i;
                    break;
                }
            }

            if ($existing !== null) {
                $activities[$aktivitas][$arah][$existing]['jumlah'] = round($activities[$aktivitas][$arah][$existing]['jumlah'] + $jumlah, 2);
            } else {
                $activities[$aktivitas][$arah][] = $row;
            }

            $activities[$aktivitas]['total_'.$arah] += $jumlah;
        }
    }

    /**
     * Pemetaan jenis akun → aktivitas arus kas.
     */
    private function klasifikasiAktivitas(?string $jenis): string
    {
        return match ($jenis) {
            Coa::JENIS_AKTIVA_TETAP => 'investasi',
            Coa::JENIS_MODAL, Coa::JENIS_KEWAJIBAN_JANGKA_PANJANG => 'pendanaan',
            default => 'operasi',
        };
    }

    /**
     * Apakah `jenis` akun termasuk daftar yang dikenal aplikasi.
     */
    private function jenisDikenal(?string $jenis): bool
    {
        return $jenis !== null && array_key_exists($jenis, Coa::$JENIS_LABEL);
    }
}
