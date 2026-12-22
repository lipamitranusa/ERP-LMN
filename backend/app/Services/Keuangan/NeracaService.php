<?php

namespace App\Services\Keuangan;

use App\Models\Coa;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * NeracaService — laporan posisi keuangan (Aktiva = Kewajiban + Ekuitas).
 *
 * Sumber kebenaran: `jurnal_umum` + `jurnal_umum_detail`, sama seperti
 * neraca saldo dan buku besar. Tidak ada sumber kedua, tidak ada akun
 * penyeimbang fiktif, dan tidak ada pembulatan yang memaksa laporan
 * terlihat seimbang.
 *
 * Prinsip yang dipegang:
 *
 *   - **Klasifikasi dari `jenis` akun**, bukan dari awalan kode. Akun
 *     berkode `12xx` yang bertipe `kewajiban_lancar` tetap kewajiban.
 *   - **Saldo bertanda, tidak pernah dipaksa positif.** Aset memakai
 *     (debit − kredit) dan kewajiban/modal memakai (kredit − debit). Akun
 *     kontra — yang saldonya di sisi berlawanan dengan sisi normal — akan
 *     mengurangi total aset, bukan disembunyikan dengan nilai absolut.
 *   - **Akun tanpa pemetaan tidak boleh membuat laporan terlihat utuh.**
 *     Akun yang jenisnya tidak dikenal tapi punya mutasi dicatat sebagai
 *     peringatan dan membuat kelengkapan laporan bernilai false.
 *   - **Selisih dilaporkan apa adanya.** Selisih = aset − kewajiban −
 *     ekuitas, beserta status kelengkapan; bukan boolean turunan dari
 *     kesamaan paksa.
 *   - **Semua aritmetika uang lewat `Desimal`** (BCMath). Tidak ada
 *     `float` dan tidak ada pembulatan di tengah.
 *
 * Arah Product Owner (disetujui): tahun buku berjalan **1 Januari – 31
 * Desember**. Pemisahan "laba tahun berjalan" memakai arah itu; total
 * ekuitas tidak terpengaruh. Batas yang **belum** diputuskan (dan tidak
 * ditebak di sini):
 *   - pemetaan akun modal untuk penutupan tahunan belum disetujui —
 *     lihat `PenutupanTahunService`.
 */
class NeracaService
{
    public const KELOMPOK_ASET = 'aset';

    public const KELOMPOK_KEWAJIBAN = 'kewajiban';

    public const KELOMPOK_EKUITAS = 'ekuitas';

    public const KELOMPOK_NOMINAL = 'nominal';

    public function __construct(
        private PeriodeBukuService $periodeBuku,
    ) {}

    /**
     * Susunan laporan neraca.
     *
     * @param  array{
     *     tanggal?: string|null,
     *     bulan_akhir_tahun_buku?: int|null,
     *     lembaga_id?: string|null
     * }  $filters
     * @return array<string, mixed>
     */
    public function neraca(array $filters = []): array
    {
        $lembagaId = $this->lemmaAktif($filters['lembaga_id'] ?? null);
        $asOf = $this->tanggalAcuan($filters['tanggal'] ?? null);

        $bulanAkhir = $filters['bulan_akhir_tahun_buku'] ?? null;
        $keterbatasan = [];

        if ($bulanAkhir !== null) {
            $bulanAkhir = (int) $bulanAkhir;
            if ($bulanAkhir < 1 || $bulanAkhir > 12) {
                throw new InvalidArgumentException('Bulan akhir tahun buku harus antara 1 dan 12.');
            }

            if ($bulanAkhir !== PeriodeBukuService::BULAN_AKHIR) {
                $keterbatasan[] = 'Tahun buku berakhir pada bulan '.$bulanAkhir.' — bukan arah kalender 1 Januari – 31 Desember. Pemisahan laba berjalan mengikuti batas tersebut; total ekuitas tidak terpengaruh.';
            }
        } else {
            // Arah kalender Product Owner: 1 Januari – 31 Desember.
            $bulanAkhir = PeriodeBukuService::BULAN_AKHIR;
        }

        // Riwayat penutupan tahunan yang tidak sesuai arah kalender
        // disclose sebagai keterbatasan laporan — tidak mengubah periode
        // historis, tidak mengoreksi angka yang sudah terbit.
        foreach ($this->periodeBuku->riwayatTidakSelaras($lembagaId) as $riwayat) {
            $keterbatasan[] = 'Tahun buku '.$riwayat['tahun'].' sebelumnya ditutup pada tanggal '
                .$riwayat['tanggal'].', bukan 31 Desember. Pemisahan laba berjalan memakai arah kalender '
                .'1 Januari – 31 Desember; periode historis itu tidak diubah.';
        }

        [$mulaiTahunBuku, $tahunBuku] = $this->jendelaTahunBuku($asOf, $bulanAkhir);

        $seluruh = $this->agregat($lembagaId, null, $asOf->toDateString());
        $tahunIni = $this->agregat($lembagaId, $mulaiTahunBuku->toDateString(), $asOf->toDateString());

        $coas = Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->get()
            ->keyBy('id');

        $aset = ['items' => [], 'total' => Desimal::nol()];
        $kewajiban = ['items' => [], 'total' => Desimal::nol()];
        $ekuitasModal = ['items' => [], 'total' => Desimal::nol()];
        $nominal = ['items' => [], 'total' => Desimal::nol(), 'tahun_ini' => Desimal::nol(), 'sebelum_tahun_ini' => Desimal::nol()];
        $tidakTerpetakan = [];
        $peringatan = [];

        foreach ($seluruh as $coaId => $baris) {
            $coa = $coas->get($coaId);

            if (! $coa instanceof Coa) {
                // Detail menunjuk akun yang tidak ada (atau bukan milik tenant
                // ini). Akun seperti ini tidak boleh hilang diam-diam.
                $tidakTerpetakan[] = [
                    'coa_id' => $coaId,
                    'kode' => null,
                    'nama' => 'Akun tidak ditemukan pada master COA',
                    'alasan' => 'coa_tidak_ada',
                    'saldo' => $this->selisihTanda($baris['debit'], $baris['kredit']),
                ];

                continue;
            }

            $kelompok = $this->kelompokAkun($coa);

            if ($kelompok === null) {
                $tidakTerpetakan[] = [
                    'coa_id' => (string) $coa->id,
                    'kode' => $coa->kode,
                    'nama' => $coa->nama,
                    'alasan' => 'jenis_akun_tidak_dikenal',
                    'saldo' => $this->selisihTanda($baris['debit'], $baris['kredit']),
                ];

                continue;
            }

            $tahunIniBaris = $tahunIni[$coaId] ?? ['debit' => '0.00', 'kredit' => '0.00'];

            if ($kelompok === self::KELOMPOK_ASET) {
                $nilai = $this->selisihTanda($baris['debit'], $baris['kredit']);
                $aset['items'][] = $this->barisAkun($coa, $nilai, 'debit', $baris);
                $aset['total'] = Desimal::tambah($aset['total'], $nilai);
            } elseif ($kelompok === self::KELOMPOK_KEWAJIBAN) {
                $nilai = $this->selisihTanda($baris['kredit'], $baris['debit']);
                $kewajiban['items'][] = $this->barisAkun($coa, $nilai, 'kredit', $baris);
                $kewajiban['total'] = Desimal::tambah($kewajiban['total'], $nilai);
            } elseif ($kelompok === self::KELOMPOK_EKUITAS) {
                $nilai = $this->selisihTanda($baris['kredit'], $baris['debit']);
                $ekuitasModal['items'][] = $this->barisAkun($coa, $nilai, 'kredit', $baris);
                $ekuitasModal['total'] = Desimal::tambah($ekuitasModal['total'], $nilai);
            } else {
                // Akun nominal: saldo kumulatif = hasil tahun berjalan +
                // sisa tahun-tahun sebelumnya yang belum ditutup.
                $kumulatif = $this->selisihTanda($baris['kredit'], $baris['debit']);
                $berjalan = $this->selisihTanda($tahunIniBaris['kredit'], $tahunIniBaris['debit']);
                $sebelum = Desimal::kurang($kumulatif, $berjalan);

                $nominal['items'][] = $this->barisAkun($coa, $kumulatif, 'kredit', $baris, [
                    'saldo_tahun_berjalan' => $berjalan,
                    'saldo_sebelum_tahun_berjalan' => $sebelum,
                ]);
                $nominal['total'] = Desimal::tambah($nominal['total'], $kumulatif);
                $nominal['tahun_ini'] = Desimal::tambah($nominal['tahun_ini'], $berjalan);
                $nominal['sebelum_tahun_ini'] = Desimal::tambah($nominal['sebelum_tahun_ini'], $sebelum);
            }
        }

        $ekuitas = [
            'items' => $ekuitasModal['items'],
            'modal' => $ekuitasModal['total'],
            'akun_nominal' => $nominal['items'],
            'laba_rugi_berjalan' => $nominal['tahun_ini'],
            'hasil_sebelum_tahun_berjalan' => $nominal['sebelum_tahun_ini'],
            'total' => Desimal::tambah(
                Desimal::tambah($ekuitasModal['total'], $nominal['tahun_ini']),
                $nominal['sebelum_tahun_ini']
            ),
        ];

        $totalAset = $aset['total'];
        $totalKewajiban = $kewajiban['total'];
        $totalEkuitas = $ekuitas['total'];

        $selisih = Desimal::kurang(
            Desimal::kurang($totalAset, $totalKewajiban),
            $totalEkuitas
        );

        if ($tidakTerpetakan !== []) {
            $peringatan[] = count($tidakTerpetakan).' akun memiliki mutasi tetapi tidak bisa dipetakan ke aset, kewajiban, ekuitas, atau laba rugi. Laporan tidak dapat dinyatakan lengkap.';
        }

        if (! Desimal::samaDengan($nominal['sebelum_tahun_ini'], Desimal::nol())) {
            $peringatan[] = 'Saldo akun nominal dari tahun buku sebelumnya belum ditutup. Nilainya ditampilkan sebagai hasil tahun sebelumnya, bukan dilabeli laba ditahan.';
        }

        $anomali = 0;

        foreach ([$aset['items'], $kewajiban['items'], $ekuitasModal['items'], $nominal['items']] as $grup) {
            foreach ($grup as $item) {
                if ($item['di_luar_sisi_normal']) {
                    $anomali++;
                }
            }
        }

        if ($anomali > 0) {
            $peringatan[] = $anomali.' akun memiliki saldo di luar sisi normal. Saldo tersebut dicatat apa adanya dan dapat menjadi penyebab selisih.';
        }

        if ($this->kemungkinanLabaGanda($ekuitasModal['items'], $nominal['total'])) {
            $peringatan[] = 'Terdapat akun modal atas nama "laba/rugi tahun berjalan" sementara akun nominal masih menyimpan saldo. Periksa kemungkinan penghitungan ganda laba berjalan.';
        }

        if ($seluruh === []) {
            $peringatan[] = 'Tidak ada akun dengan mutasi pada tanggal acuan ini.';
        }

        return [
            'lembaga_id' => $lembagaId,
            'as_of' => $asOf->toDateString(),
            'tahun_buku' => $tahunBuku,
            'mulai_tahun_buku' => $mulaiTahunBuku->toDateString(),
            'aset' => $aset,
            'kewajiban' => $kewajiban,
            'ekuitas' => $ekuitas,
            'akun_nominal' => $nominal,
            'akun_tidak_terpetakan' => $tidakTerpetakan,
            'total_aset' => $totalAset,
            'total_kewajiban' => $totalKewajiban,
            'total_ekuitas' => $totalEkuitas,
            'selisih' => $selisih,
            'lengkap' => $tidakTerpetakan === [],
            'peringatan' => $peringatan,
            'keterbatasan' => $keterbatasan,
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Private helpers
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Tenant aktif. Tanpa konteks lembaga, laporan tidak boleh dibuat —
     * global scope hanya aktif kalau session punya lemma, jadi session kosong
     * akan membuka celah kebocoran lintas tenant.
     */
    private function lemmaAktif(mixed $diminta): string
    {
        $session = session('lembaga_id');

        if ($session === null) {
            throw new RuntimeException('Konteks lembaga tidak tersedia. Laporan hanya bisa dibuat pada satu lembaga.');
        }

        if ($diminta !== null && (string) $diminta !== (string) $session) {
            throw new RuntimeException('Lembaga yang diminta tidak sesuai dengan lembaga aktif.');
        }

        return (string) $session;
    }

    /**
     * Tanggal acuan (as-of), inklusif.
     */
    private function tanggalAcuan(mixed $tanggal): Carbon
    {
        if ($tanggal === null || $tanggal === '') {
            return Carbon::today();
        }

        if (! is_string($tanggal)) {
            throw new InvalidArgumentException('Tanggal acuan harus berupa string YYYY-MM-DD.');
        }

        try {
            return Carbon::parse($tanggal)->startOfDay();
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Tanggal acuan tidak valid: '.$tanggal.'.');
        }
    }

    /**
     * Jendela tahun buku yang memuat tanggal acuan.
     *
     * @return array{0: Carbon, 1: int} [mulai, tahun buku]
     */
    private function jendelaTahunBuku(Carbon $asOf, int $bulanAkhir): array
    {
        $tahunAkhir = ($asOf->month <= $bulanAkhir) ? $asOf->year : $asOf->year - 1;

        $mulai = $bulanAkhir === 12
            ? Carbon::create($tahunAkhir, 1, 1)->startOfYear()
            : Carbon::create($tahunAkhir - 1, $bulanAkhir + 1, 1)->startOfMonth();

        return [$mulai, $tahunAkhir];
    }

    /**
     * Kelompok laporan untuk satu akun, berdasarkan `jenis`.
     *
     * `null` berarti jenisnya tidak dikenal — akun seperti itu tidak boleh
     * masuk ke salah satu total, dan harus terlihat sebagai peringatan.
     */
    public function kelompokAkun(Coa $coa): ?string
    {
        return match ($coa->jenis) {
            Coa::JENIS_AKTIVA_LANCAR, Coa::JENIS_AKTIVA_TETAP => self::KELOMPOK_ASET,
            Coa::JENIS_KEWAJIBAN_LANCAR, Coa::JENIS_KEWAJIBAN_JANGKA_PANJANG => self::KELOMPOK_KEWAJIBAN,
            Coa::JENIS_MODAL => self::KELOMPOK_EKUITAS,
            Coa::JENIS_PENDAPATAN, Coa::JENIS_PENDAPATAN_LAIN,
            Coa::JENIS_BEBAN, Coa::JENIS_BEBAN_LAIN => self::KELOMPOK_NOMINAL,
            default => null,
        };
    }

    /**
     * Agregasi debit/kredit per akun untuk satu rentang tanggal.
     *
     * `$dari` = null berarti tanpa batas bawah (seluruh riwayat).
     *
     * @return array<string, array{debit: string, kredit: string}>
     */
    private function agregat(string $lembagaId, ?string $dari, string $sampai): array
    {
        $query = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.lembaga_id', $lembagaId)
            ->groupBy('jurnal_umum_detail.coa_id')
            ->selectRaw('jurnal_umum_detail.coa_id as coa_id, SUM(jurnal_umum_detail.debit) as debit, SUM(jurnal_umum_detail.kredit) as kredit');

        if ($dari === null) {
            $query->where('jurnal_umum.tanggal', '<=', $sampai);
        } else {
            $query->whereBetween('jurnal_umum.tanggal', [$dari, $sampai]);
        }

        $rows = $query->get();

        $hasil = [];

        foreach ($rows as $row) {
            $hasil[(string) $row->coa_id] = [
                'debit' => Desimal::dari((string) $row->debit, 'debit agregat'),
                'kredit' => Desimal::dari((string) $row->kredit, 'kredit agregat'),
            ];
        }

        return $hasil;
    }

    /**
     * Selisih bertanda antara dua sisi.
     */
    private function selisihTanda(string $a, string $b): string
    {
        return Desimal::kurang(Desimal::dari($a, 'nilai'), Desimal::dari($b, 'nilai'));
    }

    /**
     * Satu baris akun untuk laporan.
     *
     * @param  array{debit: string, kredit: string}  $agregat
     * @param  array<string, string>  $tambahan
     * @return array<string, mixed>
     */
    private function barisAkun(Coa $coa, string $nilai, string $sisi, array $agregat, array $tambahan = []): array
    {
        return array_merge([
            'id' => (string) $coa->id,
            'kode' => $coa->kode,
            'nama' => $coa->nama,
            'jenis' => $coa->jenis,
            'kelompok' => $coa->kelompok,
            'is_aktif' => (bool) $coa->is_aktif,
            'saldo' => $nilai,
            'sisi' => $sisi,
            'di_luar_sisi_normal' => $this->diLuarSisiNormal($coa, $agregat),
        ], $tambahan);
    }

    /**
     * Apakah saldo akun berada di luar sisi normalnya.
     *
     * Penentuannya memakai sisi normal akun (debit atau kredit), bukan
     * tanda nilai yang ditampilkan. Kontra aset yang bersaldo kredit
     * mengurangi total aset — dan itu harus terlihat, bukan dipaksa
     * menjadi positif.
     *
     * @param  array{debit: string, kredit: string}  $agregat
     */
    private function diLuarSisiNormal(Coa $coa, array $agregat): bool
    {
        if ($coa->kelompok === Coa::KELOMPOK_DEBIT_KREDIT) {
            // Perkiraan khusus bisa berada di sisi mana saja.
            return false;
        }

        $debit = Desimal::dari($agregat['debit'], 'debit');
        $kredit = Desimal::dari($agregat['kredit'], 'kredit');

        if (Desimal::samaDengan($debit, $kredit)) {
            return false;
        }

        if ($coa->kelompok === Coa::KELOMPOK_DEBIT) {
            return Desimal::lebihKecil($debit, $kredit);
        }

        return Desimal::lebihKecil($kredit, $debit);
    }

    /**
     * Deteksi kasus "laba tahun berjalan" ganda: ada akun modal bernama
     * demikian sementara akun nominal masih menyimpan saldo.
     *
     * Ini peringatan, bukan perubahan perhitungan — angka tetap dilaporkan
     * apa adanya supaya auditor bisa menilai sendiri.
     *
     * @param  array<int, array<string, mixed>>  $itemsModal
     */
    private function kemungkinanLabaGanda(array $itemsModal, string $saldoNominal): bool
    {
        if (Desimal::samaDengan($saldoNominal, Desimal::nol())) {
            return false;
        }

        foreach ($itemsModal as $item) {
            $nama = mb_strtolower((string) ($item['nama'] ?? ''));

            if (str_contains($nama, 'tahun berjalan') && ! Desimal::samaDengan((string) $item['saldo'], Desimal::nol())) {
                return true;
            }
        }

        return false;
    }
}
