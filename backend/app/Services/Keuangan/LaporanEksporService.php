<?php

namespace App\Services\Keuangan;

use App\Models\Lembaga;
use App\Services\LembagaHeaderService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * LaporanEksporService — ekspor seluruh laporan keuangan ke PDF dan Excel.
 *
 * Angka yang diekspor diambil dari service yang sama dengan layar
 * (LaporanKeuanganService, NeracaService, RekonsiliasiLaporanService,
 * AccountingService), jadi file unduhan selalu identik dengan tabel yang
 * tampil di aplikasi — tidak ada hitungan kedua yang bisa menyimpang.
 *
 * Setelah data diambil, keduanya dirender ke satu model presentasi yang
 * sama: PDF dari Blade, Excel dari XlsxWriter. Dengan begitu isi PDF dan
 * Excel dijamin berasal dari sumber yang sama.
 */
class LaporanEksporService
{
    /**
     * Laporan yang bisa diekspor.
     */
    public const JENIS = [
        'neraca',
        'neraca-saldo',
        'laba-rugi',
        'arus-kas',
        'rekonsiliasi',
        'buku-besar',
        'jurnal-umum',
    ];

    public function __construct(
        private LaporanKeuanganService $laporan,
        private NeracaService $neraca,
        private RekonsiliasiLaporanService $rekonsiliasi,
        private AccountingService $accounting,
        private LembagaHeaderService $lembaga,
    ) {}

    /**
     * PDF laporan.
     *
     * @return array{filename: string, content: string, mime: string}
     */
    public function pdf(string $jenis, array $filters): array
    {
        $model = $this->model($jenis, $filters);

        $html = view('laporan.pdf.laporan', $model)->render();

        $pdf = Pdf::loadHTML($html)
            ->setPaper('a4')
            ->setOptions([
                'isRemoteEnabled' => false,
                'isHtml5ParserEnabled' => true,
            ]);

        return [
            'filename' => $this->namaBerkas($jenis, $filters, 'pdf'),
            'content' => $pdf->output(),
            'mime' => 'application/pdf',
        ];
    }

    /**
     * Excel (XLSX) laporan.
     *
     * @return array{filename: string, content: string, mime: string}
     */
    public function xlsx(string $jenis, array $filters): array
    {
        $model = $this->model($jenis, $filters);

        $writer = new XlsxWriter;
        $writer->tambahSheet(
            $model['judul'],
            $this->barisExcel($model),
            $this->lebarKolom($model)
        );

        return [
            'filename' => $this->namaBerkas($jenis, $filters, 'xlsx'),
            'content' => $writer->keString(),
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
    }

    /**
     * Nama file unduhan.
     */
    public function namaBerkas(string $jenis, array $filters, string $ekstensi): string
    {
        $bagian = match ($jenis) {
            'neraca' => 'Neraca',
            'neraca-saldo' => 'Neraca-Saldo',
            'laba-rugi' => 'Laba-Rugi',
            'arus-kas' => 'Arus-Kas',
            'rekonsiliasi' => 'Rekonsiliasi-Laporan',
            'buku-besar' => 'Buku-Besar',
            'jurnal-umum' => 'Jurnal-Umum',
        };

        $periode = match ($jenis) {
            'neraca' => (string) ($filters['tanggal'] ?? now()->toDateString()),
            'buku-besar' => (string) ($filters['tahun'] ?? now()->year),
            default => sprintf('%s-%s', $filters['tahun'] ?? now()->year, $filters['bulan'] ?? 'semua'),
        };

        $periode = preg_replace('/[^A-Za-z0-9.-]/', '', $periode) ?? $periode;

        return sprintf('Laporan-%s-%s.%s', $bagian, $periode, $ekstensi);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Model presentasi
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Ambil data laporan lalu ubah menjadi model presentasi.
     */
    public function model(string $jenis, array $filters): array
    {
        return match ($jenis) {
            'neraca' => $this->modelNeraca($filters),
            'neraca-saldo' => $this->modelNeracaSaldo($filters),
            'laba-rugi' => $this->modelLabaRugi($filters),
            'arus-kas' => $this->modelArusKas($filters),
            'rekonsiliasi' => $this->modelRekonsiliasi($filters),
            'buku-besar' => $this->modelBukuBesar($filters),
            'jurnal-umum' => $this->modelJurnalUmum($filters),
            default => throw new \InvalidArgumentException("Laporan tidak dikenal: {$jenis}"),
        };
    }

    /**
     * Neraca — posisi keuangan per tanggal acuan.
     */
    private function modelNeraca(array $filters): array
    {
        $data = $this->neraca->neraca([
            'tanggal' => $filters['tanggal'] ?? null,
            'bulan_akhir_tahun_buku' => $filters['bulan_akhir_tahun_buku'] ?? null,
        ]);

        $barisAkun = fn (array $items) => array_map(fn (array $item) => [
            $this->teks($item['kode']),
            $this->teks($item['nama'].($item['is_aktif'] ? '' : ' (nonaktif)')),
            $this->uang($item['saldo']),
        ], $items);

        $aset = $barisAkun($data['aset']['items'] ?? []);
        $kewajiban = $barisAkun($data['kewajiban']['items'] ?? []);

        $ekuitasBaris = [];
        if (($data['ekuitas']['items'] ?? []) !== []) {
            $ekuitasBaris[] = [$this->tebal('Akun Modal'), $this->teks(''), $this->teks('')];
            $ekuitasBaris = array_merge($ekuitasBaris, $barisAkun($data['ekuitas']['items']));
        }
        if (($data['ekuitas']['akun_nominal'] ?? []) !== []) {
            $ekuitasBaris[] = [$this->tebal('Akun Nominal (Pendapatan & Beban)'), $this->teks(''), $this->teks('')];
            $ekuitasBaris = array_merge($ekuitasBaris, $barisAkun($data['ekuitas']['akun_nominal']));
        }

        return [
            'judul' => 'Laporan Neraca',
            'lembaga' => $this->kop(),
            'periode' => [
                ['label' => 'Tanggal acuan', 'nilai' => $this->teks($data['as_of'])],
                ['label' => 'Mulai tahun buku', 'nilai' => $this->teks($data['mulai_tahun_buku'])],
                ['label' => 'Tahun buku', 'nilai' => $this->teks((string) $data['tahun_buku'])],
            ],
            'ringkasan' => [
                ['label' => 'Total Aktiva', 'nilai' => $this->uang($data['total_aset'])],
                ['label' => 'Total Kewajiban', 'nilai' => $this->uang($data['total_kewajiban'])],
                ['label' => 'Total Ekuitas', 'nilai' => $this->uang($data['total_ekuitas'])],
                ['label' => 'Selisih (Aktiva − Kewajiban − Ekuitas)', 'nilai' => $this->uang($data['selisih'])],
                ['label' => 'Kelengkapan', 'nilai' => $this->teks($data['lengkap'] ? 'Lengkap' : 'Belum lengkap')],
            ],
            'kelompok' => [
                ['blok' => [
                    $this->blok('Aktiva', ['Kode', 'Nama Akun', 'Saldo'], $aset, [
                        [$this->tebal('Total Aktiva', 2), $this->uangTebal($data['total_aset'])],
                    ], [14, 46, 20]),
                    $this->blok('Kewajiban', ['Kode', 'Nama Akun', 'Saldo'], $kewajiban, [
                        [$this->tebal('Total Kewajiban', 2), $this->uangTebal($data['total_kewajiban'])],
                    ], [14, 46, 20]),
                ]],
                ['blok' => [
                    $this->blok('Ekuitas', ['Kode', 'Nama Akun', 'Saldo'], $ekuitasBaris, [
                        [$this->tebal('Modal', 2), $this->uangTebal($data['ekuitas']['modal'] ?? 0)],
                        [$this->tebal('Laba/Rugi Tahun Berjalan', 2), $this->uangTebal($data['ekuitas']['laba_rugi_berjalan'] ?? 0)],
                        [$this->tebal('Hasil Tahun Sebelumnya Belum Ditutup', 2), $this->uangTebal($data['ekuitas']['hasil_sebelum_tahun_berjalan'] ?? 0)],
                        [$this->tebal('Total Ekuitas', 2), $this->uangTebal($data['total_ekuitas'])],
                    ], [14, 46, 20]),
                ]],
            ],
            'catatan' => $this->catatan(
                $data['peringatan'] ?? [],
                $data['keterbatasan'] ?? [],
                $this->daftarAkunTidakTerpetakan($data['akun_tidak_terpetakan'] ?? []),
            ),
        ];
    }

    /**
     * Neraca Saldo (trial balance).
     */
    private function modelNeracaSaldo(array $filters): array
    {
        $data = $this->laporan->neracaSaldo($filters);

        $baris = [];
        foreach ($data['akun'] as $akun) {
            $baris[] = [
                $this->teks($akun['kode']),
                $this->teks($akun['nama']),
                $this->teks($akun['jenis_label']),
                $this->uang($akun['saldo_awal_debit']),
                $this->uang($akun['saldo_awal_kredit']),
                $this->uang($akun['mutasi_debit']),
                $this->uang($akun['mutasi_kredit']),
                $this->uang($akun['saldo_akhir_debit']),
                $this->uang($akun['saldo_akhir_kredit']),
            ];
        }

        $total = $data['total'];

        return [
            'judul' => 'Laporan Neraca Saldo (Trial Balance)',
            'lembaga' => $this->kop(),
            'periode' => $this->periodeUmum($data['periode'] ?? []),
            'ringkasan' => [
                ['label' => 'Selisih (total debit − total kredit)', 'nilai' => $this->uang($data['selisih'])],
                ['label' => 'Status', 'nilai' => $this->teks($data['seimbang'] ? 'Seimbang' : 'Tidak seimbang')],
            ],
            'kelompok' => [
                ['blok' => [
                    $this->blok(
                        'Saldo per Akun',
                        ['Kode', 'Nama Akun', 'Jenis', 'Saldo Awal Dr', 'Saldo Awal Kr', 'Mutasi Dr', 'Mutasi Kr', 'Saldo Akhir Dr', 'Saldo Akhir Kr'],
                        $baris,
                        [[
                            $this->tebal('Total', 3),
                            $this->uangTebal($total['saldo_awal_debit']),
                            $this->uangTebal($total['saldo_awal_kredit']),
                            $this->uangTebal($total['mutasi_debit']),
                            $this->uangTebal($total['mutasi_kredit']),
                            $this->uangTebal($total['saldo_akhir_debit']),
                            $this->uangTebal($total['saldo_akhir_kredit']),
                        ]],
                        [12, 34, 14, 15, 15, 15, 15, 16, 16],
                    ),
                ]],
            ],
            'catatan' => $this->catatan([], [], []),
        ];
    }

    /**
     * Laba Rugi.
     */
    private function modelLabaRugi(array $filters): array
    {
        $data = $this->laporan->labaRugi($filters);

        $barisKelompok = fn (array $items) => array_map(fn (array $item) => [
            $this->teks($item['kode']),
            $this->teks($item['nama']),
            $this->uang($item['nilai_periode']),
            $this->uang($item['nilai_ytd']),
        ], $items);

        return [
            'judul' => 'Laporan Laba Rugi',
            'lembaga' => $this->kop(),
            'periode' => $this->periodeUmum($data['periode'] ?? []),
            'ringkasan' => [
                ['label' => 'Laba/Rugi Periode', 'nilai' => $this->uang($data['laba_rugi_periode'])],
                ['label' => 'Laba/Rugi YTD', 'nilai' => $this->uang($data['laba_rugi_ytd'])],
                ['label' => 'Status', 'nilai' => $this->teks(ucfirst((string) $data['status']))],
            ],
            'kelompok' => [
                ['blok' => [
                    $this->blok('Pendapatan', ['Kode', 'Nama Akun', 'Periode', 'YTD'], $barisKelompok($data['pendapatan']['items']), [
                        [$this->tebal('Total Pendapatan', 2), $this->uangTebal($data['pendapatan']['total_periode']), $this->uangTebal($data['pendapatan']['total_ytd'])],
                    ], [12, 46, 18, 18]),
                ]],
                ['blok' => [
                    $this->blok('Beban', ['Kode', 'Nama Akun', 'Periode', 'YTD'], $barisKelompok($data['beban']['items']), [
                        [$this->tebal('Total Beban', 2), $this->uangTebal($data['beban']['total_periode']), $this->uangTebal($data['beban']['total_ytd'])],
                    ], [12, 46, 18, 18]),
                ]],
                ['blok' => [
                    $this->blok('Hasil', ['Uraian', 'Periode', 'YTD'], [], [
                        [$this->tebal('Laba/Rugi Periode', 1), $this->uangTebal($data['laba_rugi_periode']), $this->uangTebal($data['laba_rugi_ytd'])],
                    ], [12, 46, 18, 18]),
                ]],
            ],
            'catatan' => $this->catatan([], [], []),
        ];
    }

    /**
     * Arus Kas.
     */
    private function modelArusKas(array $filters): array
    {
        $data = $this->laporan->arusKas($filters);

        $kelompok = [];

        foreach (['operasi' => 'Operasi', 'investasi' => 'Investasi', 'pendanaan' => 'Pendanaan'] as $kunci => $judul) {
            $aktivitas = $data['aktivitas'][$kunci] ?? ['masuk' => [], 'keluar' => [], 'total_masuk' => 0, 'total_keluar' => 0];

            $barisMasuk = array_map(fn (array $item) => [
                $this->teks($item['kode'] ?? '-'),
                $this->teks($item['nama']),
                $this->uang($item['jumlah']),
            ], $aktivitas['masuk']);

            $barisKeluar = array_map(fn (array $item) => [
                $this->teks($item['kode'] ?? '-'),
                $this->teks($item['nama']),
                $this->uang($item['jumlah']),
            ], $aktivitas['keluar']);

            $kelompok[] = ['blok' => [
                $this->blok($judul.' — Kas Masuk', ['Kode', 'Uraian', 'Jumlah'], $barisMasuk, [
                    [$this->tebal('Total Masuk', 2), $this->uangTebal($aktivitas['total_masuk'])],
                ], [12, 40, 18]),
                $this->blok($judul.' — Kas Keluar', ['Kode', 'Uraian', 'Jumlah'], $barisKeluar, [
                    [$this->tebal('Total Keluar', 2), $this->uangTebal($aktivitas['total_keluar'])],
                ], [12, 40, 18]),
            ]];
        }

        $tanpa = $data['tanpa_klasifikasi'] ?? ['masuk' => [], 'keluar' => [], 'total_masuk' => 0, 'total_keluar' => 0];

        $kelompok[] = ['blok' => [
            $this->blok('Belum Terklasifikasi — Kas Masuk', ['Kode', 'Uraian', 'Jumlah'], array_map(fn (array $item) => [
                $this->teks($item['kode'] ?? '-'),
                $this->teks($item['nama']),
                $this->uang($item['jumlah']),
            ], $tanpa['masuk']), [
                [$this->tebal('Total Masuk', 2), $this->uangTebal($tanpa['total_masuk'])],
            ], [12, 40, 18]),
            $this->blok('Belum Terklasifikasi — Kas Keluar', ['Kode', 'Uraian', 'Jumlah'], array_map(fn (array $item) => [
                $this->teks($item['kode'] ?? '-'),
                $this->teks($item['nama']),
                $this->uang($item['jumlah']),
            ], $tanpa['keluar']), [
                [$this->tebal('Total Keluar', 2), $this->uangTebal($tanpa['total_keluar'])],
            ], [12, 40, 18]),
        ]];

        return [
            'judul' => 'Laporan Arus Kas',
            'lembaga' => $this->kop(),
            'periode' => $this->periodeUmum($data['periode'] ?? []),
            'ringkasan' => [
                ['label' => 'Kas Awal', 'nilai' => $this->uang($data['kas_awal'])],
                ['label' => 'Total Kas Masuk', 'nilai' => $this->uang($data['total_masuk'])],
                ['label' => 'Total Kas Keluar', 'nilai' => $this->uang($data['total_keluar'])],
                ['label' => 'Kenaikan Kas', 'nilai' => $this->uang($data['kenaikan_kas'])],
                ['label' => 'Kas Akhir (perhitungan)', 'nilai' => $this->uang($data['kas_akhir'])],
                ['label' => 'Kas Akhir (buku besar)', 'nilai' => $this->uang($data['kas_akhir_buku'])],
                ['label' => 'Selisih', 'nilai' => $this->uang($data['selisih'])],
                ['label' => 'Transfer internal antar kas/bank', 'nilai' => $this->uang($data['transfer_internal'])],
                ['label' => 'Kelengkapan', 'nilai' => $this->teks($data['lengkap'] ? 'Lengkap' : 'Belum lengkap')],
            ],
            'kelompok' => $kelompok,
            'catatan' => $this->catatan($data['peringatan'] ?? [], [], []),
        ];
    }

    /**
     * Rekonsiliasi antar laporan.
     */
    private function modelRekonsiliasi(array $filters): array
    {
        $data = $this->rekonsiliasi->rekonsiliasi($filters);

        $baris = [];
        foreach ($data['cek'] as $cek) {
            $baris[] = [
                $this->teks($cek['label']),
                $this->uang($cek['selisih']),
                $this->teks($cek['status'] === 'seimbang' ? 'Seimbang' : 'Selisih'),
                $this->teks($cek['ketentuan']),
            ];
        }

        $ringkasan = $data['ringkasan'] ?? [];

        return [
            'judul' => 'Rekonsiliasi Antar Laporan',
            'lembaga' => $this->kop(),
            'periode' => $this->periodeUmum($data['periode'] ?? []),
            'ringkasan' => [
                ['label' => 'Total Aktiva', 'nilai' => $this->uang($ringkasan['total_aset'] ?? 0)],
                ['label' => 'Total Kewajiban', 'nilai' => $this->uang($ringkasan['total_kewajiban'] ?? 0)],
                ['label' => 'Total Ekuitas', 'nilai' => $this->uang($ringkasan['total_ekuitas'] ?? 0)],
                ['label' => 'Laba Rugi YTD', 'nilai' => $this->uang($ringkasan['laba_rugi_ytd'] ?? 0)],
                ['label' => 'Efek jurnal penutup', 'nilai' => $this->uang($ringkasan['transfer_penutup'] ?? 0)],
                ['label' => 'Kelengkapan', 'nilai' => $this->teks($data['lengkap'] ? 'Lengkap' : 'Belum lengkap')],
            ],
            'kelompok' => [
                ['blok' => [
                    $this->blok('Pemeriksaan', ['Pemeriksaan', 'Selisih', 'Status', 'Ketentuan'], $baris, [], [40, 16, 14, 50]),
                ]],
            ],
            'catatan' => $this->catatan($data['peringatan'] ?? [], [], []),
        ];
    }

    /**
     * Buku Besar — saldo per akun dalam periode.
     */
    private function modelBukuBesar(array $filters): array
    {
        $coaId = $filters['coa_id'] ?? null;

        // Ringkasan tetap memuat seluruh akun — memilih satu akun di layar
        // hanya menambah blok mutasi, bukan mempersempit ringkasan.
        $data = $this->accounting->bukuBesar(array_diff_key($filters, ['coa_id' => null]));

        $baris = [];
        foreach ($data as $akun) {
            $baris[] = [
                $this->teks($akun['kode']),
                $this->teks($akun['nama']),
                $this->teks($akun['jenis_label']),
                $this->uang($akun['saldo_awal']),
                $this->uang($akun['mutasi_debit']),
                $this->uang($akun['mutasi_kredit']),
                $this->uang($akun['saldo_akhir']),
            ];
        }

        $total = ['saldo_awal' => 0.0, 'mutasi_debit' => 0.0, 'mutasi_kredit' => 0.0, 'saldo_akhir' => 0.0];
        foreach ($data as $akun) {
            $total['saldo_awal'] += (float) $akun['saldo_awal'];
            $total['mutasi_debit'] += (float) $akun['mutasi_debit'];
            $total['mutasi_kredit'] += (float) $akun['mutasi_kredit'];
            $total['saldo_akhir'] += (float) $akun['saldo_akhir'];
        }

        $kelompok = [
            ['blok' => [
                $this->blok('Saldo per Akun', ['Kode', 'Nama Akun', 'Jenis', 'Saldo Awal', 'Mutasi Dr', 'Mutasi Kr', 'Saldo Akhir'], $baris, [
                    [$this->tebal('Total', 3), $this->uangTebal(round($total['saldo_awal'], 2)), $this->uangTebal(round($total['mutasi_debit'], 2)), $this->uangTebal(round($total['mutasi_kredit'], 2)), $this->uangTebal(round($total['saldo_akhir'], 2))],
                ], [12, 40, 16, 17, 17, 17, 17]),
            ]],
        ];

        $detail = $coaId ? $this->accounting->bukuBesarDetail((string) $coaId, $filters) : null;

        $namaAkun = $detail
            ? $detail['coa']['kode'].' — '.$detail['coa']['nama']
            : 'Semua akun';

        if ($detail) {
            $barisDetail = collect($detail['details'])
                ->map(fn (array $item) => [
                    $this->teks($item['tanggal'] ?? '-'),
                    $this->teks($item['nomor_jurnal'] ?? '-'),
                    $this->teks($item['keterangan_baris'] ?: ($item['keterangan_jurnal'] ?? '-')),
                    $this->uang($item['debit']),
                    $this->uang($item['kredit']),
                ])->all();

            $kelompok[] = ['blok' => [
                $this->blok(
                    'Mutasi per Transaksi — '.$namaAkun,
                    ['Tanggal', 'No. Jurnal', 'Keterangan', 'Debit', 'Kredit'],
                    $barisDetail,
                    [[
                        $this->tebal('Total', 3),
                        $this->uangTebal($detail['total_debit']),
                        $this->uangTebal($detail['total_kredit']),
                    ]],
                    [18, 20, 46, 17, 17],
                ),
            ]];
        }

        return [
            'judul' => 'Laporan Buku Besar',
            'lembaga' => $this->kop(),
            'periode' => [
                ['label' => 'Tahun', 'nilai' => $this->teks((string) ($filters['tahun'] ?? now()->year))],
                ['label' => 'Bulan', 'nilai' => $this->teks(($filters['bulan'] ?? null) ? $this->namaBulan((int) $filters['bulan']) : 'Sepanjang tahun')],
                ['label' => 'Akun', 'nilai' => $this->teks($namaAkun)],
            ],
            'ringkasan' => [],
            'kelompok' => $kelompok,
            'catatan' => $this->catatan([], [], []),
        ];
    }

    /**
     * Jurnal Umum — daftar jurnal pada periode.
     */
    private function modelJurnalUmum(array $filters): array
    {
        $jurnals = $this->accounting->listJurnal(array_filter([
            'tahun' => $filters['tahun'] ?? null,
            'bulan' => $filters['bulan'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''));

        $baris = [];
        $totalDebit = 0.0;
        $totalKredit = 0.0;

        foreach ($jurnals as $jurnal) {
            $totalDebit += (float) $jurnal['total_debit'];
            $totalKredit += (float) $jurnal['total_kredit'];

            $baris[] = [
                $this->teks($jurnal['nomor'] ?? '-'),
                $this->teks($jurnal['tanggal'] ?? '-'),
                $this->teks($jurnal['kategori']['nama'] ?? '-'),
                $this->teks($jurnal['keterangan'] ?? '-'),
                $this->uang($jurnal['total_debit']),
                $this->uang($jurnal['total_kredit']),
                $this->teks($jurnal['dibuat_oleh'] ?? '-'),
            ];
        }

        return [
            'judul' => 'Laporan Jurnal Umum',
            'lembaga' => $this->kop(),
            'periode' => [
                ['label' => 'Tahun', 'nilai' => $this->teks((string) ($filters['tahun'] ?? now()->year))],
                ['label' => 'Bulan', 'nilai' => $this->teks(($filters['bulan'] ?? null) ? $this->namaBulan((int) $filters['bulan']) : 'Semua bulan')],
            ],
            'ringkasan' => [
                ['label' => 'Jumlah jurnal', 'nilai' => $this->teks((string) count($baris))],
                ['label' => 'Total debit', 'nilai' => $this->uang(round($totalDebit, 2))],
                ['label' => 'Total kredit', 'nilai' => $this->uang(round($totalKredit, 2))],
                ['label' => 'Selisih', 'nilai' => $this->uang(round($totalDebit - $totalKredit, 2))],
            ],
            'kelompok' => [
                ['blok' => [
                    $this->blok(
                        'Daftar Jurnal',
                        ['No. Jurnal', 'Tanggal', 'Kategori', 'Keterangan', 'Total Debit', 'Total Kredit', 'Dibuat Oleh'],
                        $baris,
                        [[
                            $this->tebal('Total', 4),
                            $this->uangTebal(round($totalDebit, 2)),
                            $this->uangTebal(round($totalKredit, 2)),
                        ]],
                        [24, 16, 26, 60, 18, 18, 22],
                    ),
                ]],
            ],
            'catatan' => $this->catatan([], [], []),
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Helper model
    // ═══════════════════════════════════════════════════════════════════════
    /**
     * Sel teks.
     */
    private function teks(mixed $nilai): array
    {
        return ['v' => $nilai, 'gaya' => 'teks', 'align' => 'left'];
    }

    /**
     * Sel teks tebal.
     */
    private function tebal(mixed $nilai): array
    {
        return ['v' => $nilai, 'gaya' => 'tebal', 'align' => 'left'];
    }

    /**
     * Sel angka (rata kanan).
     */
    private function uang(mixed $nilai): array
    {
        return ['v' => $nilai, 'gaya' => 'uang', 'align' => 'right'];
    }

    /**
     * Sel angka tebal (rata kanan).
     */
    private function uangTebal(mixed $nilai): array
    {
        return ['v' => $nilai, 'gaya' => 'uang-tebal', 'align' => 'right'];
    }

    /**
     * Satu blok tabel.
     *
     * @param  array<int, string>  $header
     * @param  array<int, array<int, array<int, mixed>>>  $baris
     * @param  array<int, array<int, array<int, mixed>>>  $footer
     * @param  array<int, float>  $lebar
     */
    private function blok(string $judul, array $header, array $baris, array $footer, array $lebar = []): array
    {
        return [
            'judul' => $judul,
            'header' => $header,
            'baris' => $baris,
            'footer' => $footer,
            'kosong' => 'Tidak ada data pada periode ini.',
            'lebar' => $lebar,
        ];
    }

    /**
     * Kop dokumen.
     *
     * Kop memakai lemma yang sedang aktif di session — bukan lemma
     * pertama yang aktif — supaya laporan multi-lembaga tidak tercetak
     * dengan kop lembaga lain.
     */
    private function kop(): array
    {
        $lembagaId = session('lembaga_id');

        $header = $this->lembaga->getHeader(
            $lembagaId ? Lembaga::find($lembagaId) : null
        );

        return [
            'nama' => $header['nama'],
            'alamat' => $header['alamat'],
            'kota' => $header['kota'],
            'telepon' => $header['telepon'],
            'email' => $header['email'],
            'npwp' => $header['npwp'],
            'logo' => $this->logoDataUri($header['logo_path'] ?? null),
        ];
    }

    /**
     * Logo di-embed sebagai data URI — dompdf tidak boleh menarik gambar
     * lewat HTTP (route logo butuh auth).
     *
     * Hanya PNG & JPEG: dua format itu bisa disisipkan dompdf tanpa
     * ekstensi GD, sedangkan GIF/WEBP/BMP butuh GD untuk dikonversi —
     * shared hosting produksi tidak menjamin GD aktif.
     */
    private function logoDataUri(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        try {
            $disk = Storage::disk('r2');

            if (! $disk->exists($path)) {
                return null;
            }

            $mime = $disk->mimeType($path) ?: 'image/png';

            if (! in_array($mime, ['image/png', 'image/jpeg'], true)) {
                return null;
            }

            return 'data:'.$mime.';base64,'.base64_encode($disk->get($path));
        } catch (\Throwable $e) {
            Log::warning('laporan.ekspor.logo_failed', ['path' => $path, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Baris periode baku.
     */
    private function periodeUmum(array $periode): array
    {
        return [
            ['label' => 'Periode', 'nilai' => $this->teks(($periode['dari'] ?? '-').' s.d. '.($periode['sampai'] ?? '-'))],
            ['label' => 'Tahun', 'nilai' => $this->teks((string) ($periode['tahun'] ?? '-'))],
            ['label' => 'Bulan', 'nilai' => $this->teks(isset($periode['bulan']) && $periode['bulan'] ? $this->namaBulan((int) $periode['bulan']) : 'Sepanjang tahun')],
        ];
    }

    /**
     * Catatan di bawah laporan.
     */
    private function catatan(array $peringatan, array $keterbatasan, array $tidakTerpetakan): array
    {
        $catatan = [];

        if ($peringatan !== []) {
            $catatan[] = ['judul' => 'Peringatan', 'butir' => $peringatan];
        }

        if ($keterbatasan !== []) {
            $catatan[] = ['judul' => 'Keterbatasan', 'butir' => $keterbatasan];
        }

        if ($tidakTerpetakan !== []) {
            $catatan[] = ['judul' => 'Akun yang belum bisa dipetakan', 'butir' => $tidakTerpetakan];
        }

        return $catatan;
    }

    /**
     * Daftar akun yang tidak bisa dipetakan, sebagai teks.
     */
    private function daftarAkunTidakTerpetakan(array $items): array
    {
        $daftar = [];

        foreach ($items as $item) {
            $daftar[] = trim(($item['kode'] ? $item['kode'].' — ' : '').$item['nama'].' ('.$item['alasan'].')');
        }

        return $daftar;
    }

    private function namaBulan(int $bulan): string
    {
        $nama = [
            1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
        ];

        return $nama[$bulan] ?? (string) $bulan;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Render Excel
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Model presentasi → baris sel XLSX.
     */
    private function barisExcel(array $model): array
    {
        $baris = [];

        $baris[] = [XlsxWriter::tebal($model['judul'])];
        $baris[] = [XlsxWriter::teks($model['lembaga']['nama'])];

        if (($model['lembaga']['alamat'] ?? null) !== null) {
            $baris[] = [XlsxWriter::teks(trim(implode(', ', array_filter([
                $model['lembaga']['alamat'],
                $model['lembaga']['kota'],
            ]))))];
        }

        $baris[] = [];

        foreach ($model['periode'] as $periode) {
            $baris[] = [XlsxWriter::tebal($periode['label']), XlsxWriter::teks($this->teksNilai($periode['nilai']))];
        }

        if ($model['ringkasan'] !== []) {
            $baris[] = [];
            foreach ($model['ringkasan'] as $ringkasan) {
                $baris[] = [XlsxWriter::tebal($ringkasan['label']), $ringkasan['nilai']];
            }
        }

        foreach ($model['kelompok'] as $kelompok) {
            foreach ($kelompok['blok'] as $blok) {
                $baris[] = [];
                $baris[] = [XlsxWriter::tebal($blok['judul'])];

                $baris[] = array_map(fn (string $kolom) => XlsxWriter::tebal($kolom), $blok['header']);

                foreach ($blok['baris'] as $barisBlok) {
                    $baris[] = $this->barisSelExcel($barisBlok);
                }

                foreach ($blok['footer'] as $barisFooter) {
                    $baris[] = $this->barisSelExcel($barisFooter);
                }
            }
        }

        if ($model['catatan'] !== []) {
            $baris[] = [];

            foreach ($model['catatan'] as $catatan) {
                $baris[] = [XlsxWriter::tebal($catatan['judul'])];

                foreach ($catatan['butir'] as $butir) {
                    $baris[] = [XlsxWriter::teks('- '.$butir)];
                }
            }
        }

        return $baris;
    }

    /**
     * Baris sel model → baris sel XLSX (gaya ikut diteruskan).
     */
    private function barisSelExcel(array $baris): array
    {
        $hasil = [];

        foreach ($baris as $sel) {
            $gaya = $sel['gaya'] ?? 'teks';
            $nilai = $sel['v'] ?? null;

            if (in_array($gaya, ['uang', 'uang-tebal'], true)) {
                $nilai = is_numeric($nilai) ? (float) $nilai : null;
            } else {
                $nilai = $nilai === null ? null : (string) $nilai;
            }

            $hasil[] = ['v' => $nilai, 'gaya' => $gaya];
        }

        return $hasil;
    }

    /**
     * Lebar kolom (pakai yang terlebar antar blok).
     */
    private function lebarKolom(array $model): array
    {
        $lebar = [];

        foreach ($model['kelompok'] as $kelompok) {
            foreach ($kelompok['blok'] as $blok) {
                foreach ($blok['lebar'] as $index => $nilai) {
                    $lebar[$index] = max($lebar[$index] ?? 0, (float) $nilai);
                }
            }
        }

        return $lebar;
    }

    /**
     * Teks sel model (dipakai pada ringkasan periode).
     */
    private function teksNilai(array $sel): string
    {
        $nilai = $sel['v'] ?? '';

        if (in_array($sel['gaya'] ?? 'teks', ['uang', 'uang-tebal'], true)) {
            return self::formatUang($nilai);
        }

        return (string) $nilai;
    }

    /**
     * Format angka untuk PDF.
     */
    public static function formatUang(mixed $nilai): string
    {
        if (! is_numeric($nilai)) {
            return (string) $nilai;
        }

        return number_format((float) $nilai, 2, ',', '.');
    }

    /**
     * Format sel model untuk PDF — angka diformat, teks apa adanya.
     */
    public static function formatSel(array $sel): string
    {
        $nilai = $sel['v'] ?? '';

        if (in_array($sel['gaya'] ?? 'teks', ['uang', 'uang-tebal'], true)) {
            return self::formatUang($nilai);
        }

        return (string) $nilai;
    }
}
