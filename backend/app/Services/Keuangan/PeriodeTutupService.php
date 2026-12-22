<?php

namespace App\Services\Keuangan;

use App\Exceptions\JurnalKonteksLembagaException;
use App\Exceptions\PeriodeTutupException;
use App\Models\AuditTrail;
use App\Models\BuktiPembayaran;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\LedgerEntry;
use App\Models\PeriodeTutup;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * PeriodeTutupService — tutup buku (closing period).
 *
 * Menutup periode berarti membekukan angka: sejak saat itu tidak boleh ada
 * jurnal baru yang bertanggal di bulan tersebut, dan jurnal lama di bulan
 * itu tidak boleh dihapus. Laporan yang sudah dipakai audit tetap cocok
 * dengan buku besar.
 *
 * Konsep:
 *   - Penutupan tidak membuat jurnal penutup. Saldo periode berikutnya
 *     otomatis memakai saldo kumulatif, jadi pemindahan laba ke laba
 *     ditahan tidak diperlukan (dan justru merusak laporan periode
 *     asal karena pendapatan periode itu jadi nol).
 *   - Hanya periode yang sudah selesai (bulan lalu) yang boleh ditutup.
 *   - Sebelum ditutup, service memeriksa kesiapan: neraca saldo periode
 *     harus seimbang dan tidak boleh ada jurnal yang tidak balanced.
 *   - Peringatan (invoice/honor tanpa jurnal akrual) surfaced saat
 *     pemeriksaan, tapi tidak menghalangi penutupan.
 *   - Membuka kembali periode wajib menyertakan alasan, dan jejaknya
 *     tercatat di audit trail.
 */
class PeriodeTutupService
{
    public const NAMA_BULAN = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
    ];

    /**
     * Layanan tanggal transaksi bank.
     *
     * Opsional supaya instance yang dibuat tanpa constructor (partial mock
     * pada tes) tetap bisa dipakai.
     */
    public function __construct(
        private ?TanggalTransaksiBankService $tanggalTransaksi = null,
        private ?PeriodeAkuntansiService $periodeAkuntansi = null,
    ) {}

    private function tanggalTransaksiBank(): TanggalTransaksiBankService
    {
        return $this->tanggalTransaksi ??= app(TanggalTransaksiBankService::class);
    }

    private function periodeAkuntansi(): PeriodeAkuntansiService
    {
        return $this->periodeAkuntansi ??= app(PeriodeAkuntansiService::class);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Guard — dipakai di semua jalur penulisan jurnal
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Apakah tanggal tersebut berada di periode yang sudah ditutup?
     */
    public function isTutup(Carbon $tanggal, ?string $lembagaId = null): bool
    {
        $lembagaId = $lembagaId ?: session('lembaga_id');
        if (! $lembagaId) {
            return false;
        }

        return PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tanggal->year)
            ->where('bulan', $tanggal->month)
            ->where('status', PeriodeTutup::STATUS_TERTUTUP)
            ->exists();
    }

    /**
     * Lempar exception bila tanggal berada di periode tertutup.
     *
     * Selain bulan yang terkunci, **tahun buku yang sudah ditutup tahunan**
     * juga terlindungi: jurnal manual, jurnal akrual, atau jurnal
     * settlement yang bertanggal di dalam tahun itu ditolak. Koreksi atas
     * periode tertutup tidak punya prosedur yang disetujui (ADR-20), jadi
     * satu-satunya jalur yang aman adalah menolak.
     */
    public function assertTerbuka(Carbon $tanggal, ?string $lembagaId = null): void
    {
        $lembagaId = $lembagaId ?: session('lembaga_id');

        if ($this->isTutup($tanggal, $lembagaId)) {
            throw $this->exceptionTutup($tanggal);
        }

        // Periode terdaftar di master tapi dinonaktifkan juga ditolak.
        $this->periodeAkuntansi()->assertAktif($lembagaId, $tanggal->year, $tanggal->month);

        if ($lembagaId === null) {
            return;
        }

        $tertutupTahunan = $this->tahunBukuDitutupTahunan((string) $lembagaId, $tanggal->year, 'posting');

        if ($tertutupTahunan !== null) {
            throw new PeriodeTutupException($tertutupTahunan, $tanggal->year, $tanggal->month);
        }
    }

    /**
     * Kunci baris periode untuk bulan tersebut.
     *
     * Dipakai sebagai mutex antara "menutup periode" dan "mencatat jurnal":
     * keduanya mengambil kunci yang sama, sehingga tidak bisa saling
     * menyalip. Baris periode dibuat bila belum ada (status 'dibuka') —
     * tanpa baris, PostgreSQL tidak punya target untuk `lockForUpdate()`
     * (tidak ada row lock pada tabel yang kosong), dan penjaga periode
     * hilang begitu siklus pertama pada bulan itu lewat.
     *
     * WAJIB dipanggil di dalam `DB::transaction()` — kunci dilepas saat
     * transaksi selesai.
     */
    public function kunciPeriode(string $lembagaId, int $tahun, int $bulan): PeriodeTutup
    {
        DB::table('periode_tutup')->upsert(
            [[
                'id' => (string) Str::uuid(),
                'lembaga_id' => $lembagaId,
                'tahun' => $tahun,
                'bulan' => $bulan,
                'status' => PeriodeTutup::STATUS_DIBUKA,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['lembaga_id', 'tahun', 'bulan'],
            ['updated_at'],
        );

        return PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Pemeriksaan periode tertutup yang aman terhadap balapan (TOCTOU).
     *
     * Berbeda dengan `assertTerbuka()`, pemeriksaan ini:
     *   1. gagal-kalus bila konteks lemma tidak ada — tanpa lemma, periode
     *      mana pun yang tertutup tidak bisa dipastikan, sehingga pencatatan
     *      harus ditolak (fail-closed), bukan diizinkan;
     *   2. mengunci baris periode sebelum membaca status, sehingga
     *      penutupan periode yang sedang berjalan tidak bisa menyalip.
     *
     * WAJIB dipanggil di dalam `DB::transaction()`.
     */
    public function assertTerbukaDenganLock(Carbon $tanggal, ?string $lembagaId): void
    {
        if (! $lembagaId) {
            throw new JurnalKonteksLembagaException(
                'Konteks lembaga tidak tersedia, sehingga periode tertutup tidak dapat dipastikan. '
                .'Pencatatan jurnal ditolak.'
            );
        }

        $rec = $this->kunciPeriode((string) $lembagaId, $tanggal->year, $tanggal->month);

        // Baca ulang status dari baris yang terkunci: status yang dibaca
        // sebelum kunci bisa saja sudah berubah oleh transaksi lain.
        $terkunci = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('id', $rec->id)
            ->lockForUpdate()
            ->first();

        if ($terkunci && $terkunci->status === PeriodeTutup::STATUS_TERTUTUP) {
            throw $this->exceptionTutup($tanggal);
        }

        // Periode terdaftar di master tapi dinonaktifkan juga ditolak.
        $this->periodeAkuntansi()->assertAktif((string) $lembagaId, $tanggal->year, $tanggal->month);

        // Tahun buku yang sudah ditutup tahunan juga terlindungi — bukan
        // hanya bulan penutupnya.
        $tertutupTahunan = $this->tahunBukuDitutupTahunan((string) $lembagaId, $tanggal->year, 'posting');

        if ($tertutupTahunan !== null) {
            throw new PeriodeTutupException($tertutupTahunan, $tanggal->year, $tanggal->month);
        }
    }

    /**
     * Status satu tanggal: apakah masuk periode yang sudah ditutup.
     *
     * Dipakai form pencatatan untuk memberi tahu lebih awal, sebelum
     * pengguna menekan tombol simpan.
     *
     * @return array{tanggal: string, tahun: int, bulan: int, label: string, tertutup: bool}
     */
    public function statusPeriode(Carbon $tanggal, ?string $lembagaId = null): array
    {
        $label = (self::NAMA_BULAN[$tanggal->month] ?? (string) $tanggal->month).' '.$tanggal->year;

        return [
            'tanggal' => $tanggal->toDateString(),
            'tahun' => $tanggal->year,
            'bulan' => $tanggal->month,
            'label' => $label,
            'tertutup' => $this->isTutup($tanggal, $lembagaId),
        ];
    }

    /**
     * Daftar nomor bulan yang sudah tertutup dalam satu tahun.
     *
     * @param  array<int, int>  $bulans  Batasi ke bulan-bulan tertentu.
     * @return array<int, int>
     */
    public function bulanTertutup(int $tahun, array $bulans = [], ?string $lembagaId = null): array
    {
        $lembagaId = $lembagaId ?: session('lembaga_id');
        if (! $lembagaId) {
            return [];
        }

        $q = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tahun)
            ->where('status', PeriodeTutup::STATUS_TERTUTUP);

        if ($bulans) {
            $q->whereIn('bulan', $bulans);
        }

        return $q->pluck('bulan')->map(fn ($b) => (int) $b)->all();
    }

    /**
     * Peta bulan tertutup per tahun — untuk pengecekan periode pada daftar
     * yang banyak (mis. daftar jurnal) tanpa query per baris.
     *
     * @param  array<int, int>  $tahun  Tahun yang dicek.
     * @return array<int, array<int, bool>> [tahun => [bulan => true]]
     */
    public function petaBulanTertutup(array $tahun, ?string $lembagaId = null): array
    {
        $peta = [];

        foreach (array_unique($tahun) as $t) {
            $bulan = $this->bulanTertutup((int) $t, [], $lembagaId);
            if ($bulan) {
                $peta[(int) $t] = array_fill_keys($bulan, true);
            }
        }

        return $peta;
    }

    /**
     * Status tutup buku untuk satu periode laporan.
     *
     * Laporan dari periode yang sudah tertutup bersifat final — tidak ada
     * jurnal baru yang boleh masuk ke periode tersebut.
     *
     * @return array{tertutup: bool, sebagian_tertutup: bool, jumlah_bulan_tertutup: int, jumlah_bulan: int}
     */
    public function statusLaporan(int $tahun, ?int $bulan = null, ?string $lembagaId = null): array
    {
        $bulanTarget = $bulan ? [$bulan] : range(1, 12);
        $jumlahTertutup = count($this->bulanTertutup($tahun, $bulanTarget, $lembagaId));

        return [
            'tertutup' => $jumlahTertutup === count($bulanTarget),
            'sebagian_tertutup' => $jumlahTertutup > 0 && $jumlahTertutup < count($bulanTarget),
            'jumlah_bulan_tertutup' => $jumlahTertutup,
            'jumlah_bulan' => count($bulanTarget),
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Pembacaan
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Daftar 12 bulan dalam satu tahun beserta status dan ringkasannya.
     */
    public function daftar(int $tahun): array
    {
        $records = PeriodeTutup::query()
            ->where('tahun', $tahun)
            ->get()
            ->keyBy('bulan');

        $bulan = [];
        for ($i = 1; $i <= 12; $i++) {
            $rec = $records->get($i);
            $ringkasan = $this->ringkasanBulan($tahun, $i);

            $bulan[] = [
                'bulan' => $i,
                'nama_bulan' => self::NAMA_BULAN[$i],
                'label' => self::NAMA_BULAN[$i].' '.$tahun,
                'status' => $rec?->status ?? PeriodeTutup::STATUS_DIBUKA,
                'tertutup' => (bool) $rec?->isTertutup(),
                'berjalan' => $this->isPeriodeBerjalan($tahun, $i),
                'catatan' => $rec?->catatan,
                'ditutup_pada' => $rec?->ditutup_pada?->toDateTimeString(),
                'ditutup_oleh' => $rec?->ditutupOleh?->nama,
                'dibuka_pada' => $rec?->dibuka_pada?->toDateTimeString(),
                'alasan_buka' => $rec?->alasan_buka,
                'jumlah_jurnal' => $ringkasan['jumlah_jurnal'],
                'total_debit' => $ringkasan['total_debit'],
                'total_kredit' => $ringkasan['total_kredit'],
                'seimbang' => $ringkasan['seimbang'],
            ];
        }

        return [
            'tahun' => $tahun,
            'bulan' => $bulan,
            'ringkasan' => [
                'bulan_tertutup' => count(array_filter($bulan, fn ($b) => $b['tertutup'])),
                'bulan_terbuka' => count(array_filter($bulan, fn ($b) => ! $b['tertutup'] && ! $b['berjalan'])),
                'semua_tertutup' => count(array_filter($bulan, fn ($b) => ! $b['tertutup'] && ! $b['berjalan'])) === 0,
            ],
        ];
    }

    /**
     * Pemeriksaan kesiapan menutup satu periode.
     *
     * @return array{siap_ditutup: bool, blocker: array<int, string>, peringatan: array<int, string>}
     */
    public function cek(int $tahun, int $bulan): array
    {
        $blocker = [];
        $peringatan = [];

        if ($this->isPeriodeBerjalan($tahun, $bulan)) {
            $blocker[] = 'Periode ini masih berjalan. Tutup buku hanya untuk periode yang sudah selesai.';
        }

        $rec = $this->findPeriode($tahun, $bulan);
        if ($rec && $rec->isTertutup()) {
            $blocker[] = 'Periode ini sudah tertutup pada '.($rec->ditutup_pada?->format('d/m/Y H:i') ?? '-').'.';
        }

        $ringkasan = $this->ringkasanBulan($tahun, $bulan);

        if (! $ringkasan['seimbang']) {
            $blocker[] = sprintf(
                'Neraca saldo periode tidak seimbang: total debit %s, total kredit %s.',
                number_format($ringkasan['total_debit'], 0, ',', '.'),
                number_format($ringkasan['total_kredit'], 0, ',', '.'),
            );
        }

        if ($ringkasan['jurnal_tidak_balanced'] > 0) {
            $blocker[] = $ringkasan['jurnal_tidak_balanced']
                .' jurnal pada periode ini memiliki total debit yang tidak sama dengan total kredit.';
        }

        foreach ($ringkasan['jurnal_rusak'] as $jurnalRusak) {
            $blocker[] = sprintf(
                'Jurnal %s memiliki jumlah detail yang tidak sama dengan total header (detail debit %s, detail kredit %s).',
                $jurnalRusak['nomor'],
                number_format($jurnalRusak['detail_debit'], 2, ',', '.'),
                number_format($jurnalRusak['detail_kredit'], 2, ',', '.'),
            );
        }

        foreach ($this->cekSettlementBelumTerjurnal($tahun, $bulan) as $item) {
            $blocker[] = $item;
        }

        foreach ($this->cekAkrual($tahun, $bulan) as $item) {
            $peringatan[] = $item;
        }

        return [
            'tahun' => $tahun,
            'bulan' => $bulan,
            'nama_bulan' => self::NAMA_BULAN[$bulan] ?? (string) $bulan,
            'label' => (self::NAMA_BULAN[$bulan] ?? (string) $bulan).' '.$tahun,
            'dari' => Carbon::create($tahun, $bulan, 1)->startOfMonth()->toDateString(),
            'sampai' => Carbon::create($tahun, $bulan, 1)->endOfMonth()->toDateString(),
            'jumlah_jurnal' => $ringkasan['jumlah_jurnal'],
            'total_debit' => $ringkasan['total_debit'],
            'total_kredit' => $ringkasan['total_kredit'],
            'seimbang' => $ringkasan['seimbang'],
            'blocker' => $blocker,
            'peringatan' => $peringatan,
            'siap_ditutup' => count($blocker) === 0,
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Tindakan
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Tutup satu periode.
     *
     * Seluruh proses (pemeriksaan kesiapan + penandaan tertutup) berjalan
     * di dalam satu transaksi dengan baris periode terkunci. Tanpa kunci
     * itu, jurnal yang masuk bersamaan bisa lolos pemeriksaan lalu tercatat
     * di periode yang baru saja ditutup.
     */
    public function tutup(int $tahun, int $bulan, ?string $userId = null, ?string $catatan = null): array
    {
        $lembagaId = session('lembaga_id');

        if (! $lembagaId) {
            return [
                'success' => false,
                'error' => 'Konteks lembaga tidak tersedia. Tutup buku hanya bisa dilakukan pada satu lembaga.',
                'cek' => null,
            ];
        }

        return DB::transaction(function () use ($tahun, $bulan, $userId, $catatan, $lembagaId) {
            // Kunci baris periode — penutupan dan posting jurnal berlomba
            // atas kunci yang sama.
            $this->kunciPeriode((string) $lembagaId, $tahun, $bulan);

            // Pemeriksaan diulang DI DALAM kunci, supaya jurnal yang masuk
            // sejak pemeriksaan pertama ikut terhitung.
            $cek = $this->cek($tahun, $bulan);

            if (! $cek['siap_ditutup']) {
                return [
                    'success' => false,
                    'error' => 'Periode belum bisa ditutup.',
                    'cek' => $cek,
                ];
            }

            $rec = $this->findPeriode($tahun, $bulan, (string) $lembagaId);
            if (! $rec) {
                $rec = new PeriodeTutup([
                    'lembaga_id' => $lembagaId,
                    'tahun' => $tahun,
                    'bulan' => $bulan,
                ]);
            }

            $rec->status = PeriodeTutup::STATUS_TERTUTUP;
            $rec->catatan = $catatan;
            $rec->ditutup_oleh = $userId;
            $rec->ditutup_pada = now();
            $rec->dibuka_oleh = null;
            $rec->dibuka_pada = null;
            $rec->alasan_buka = null;
            $rec->save();

            $this->audit('periode_tutup.ditutup', $rec, $userId, [
                'tahun' => $tahun,
                'bulan' => $bulan,
                'catatan' => $catatan,
            ]);

            Log::info('periode_tutup.ditutup', [
                'periode_tutup_id' => $rec->id,
                'lembaga_id' => $lembagaId,
                'tahun' => $tahun,
                'bulan' => $bulan,
                'oleh' => $userId,
            ]);

            return [
                'success' => true,
                'periode' => $rec,
                'cek' => $cek,
                'message' => 'Periode '.$cek['label'].' berhasil ditutup.',
            ];
        });
    }

    /**
     * Buka kembali satu periode yang sudah tertutup.
     *
     * Periode yang masuk tahun buku yang **sudah ditutup tahunan** tidak
     * boleh dibuka kembali: penutupan tahunan memindahkan hasil ke modal dan
     * menutup buku besar untuk satu tahun penuh. Membuka kembali salah satu
     * bulannya membuat jurnal bertanggal lama bisa masuk ke tahun yang
     * sudah ditutup, sehingga neraca dan rekonsiliasi tahun itu tidak lagi
     * cocok dengan jurnal penutupnya. Koreksi periode tertutup sendiri
     * masih berstatus `MENUNGGU PERSETUJUAN` (ADR-20) dan tidak boleh
     * diwujudkan lewat pembukaan periode.
     */
    public function bukaKembali(int $tahun, int $bulan, ?string $userId = null, string $alasan = ''): array
    {
        $lembagaId = session('lembaga_id');

        if (! $lembagaId) {
            return ['success' => false, 'error' => 'Konteks lembaga tidak tersedia.'];
        }

        if ($bulan < 1 || $bulan > 12) {
            return ['success' => false, 'error' => 'Bulan tidak valid.'];
        }

        $tahunDitutup = $this->tahunBukuDitutupTahunan((string) $lembagaId, $tahun);

        if ($tahunDitutup !== null) {
            return ['success' => false, 'error' => $tahunDitutup];
        }

        return DB::transaction(function () use ($tahun, $bulan, $userId, $alasan, $lembagaId) {
            $this->kunciPeriode((string) $lembagaId, $tahun, $bulan);

            $rec = $this->findPeriode($tahun, $bulan, (string) $lembagaId);

            if (! $rec || ! $rec->isTertutup()) {
                return ['success' => false, 'error' => 'Periode ini tidak dalam status tertutup.'];
            }

            $rec->status = PeriodeTutup::STATUS_DIBUKA;
            $rec->dibuka_oleh = $userId;
            $rec->dibuka_pada = now();
            $rec->alasan_buka = $alasan;
            $rec->save();

            $this->audit('periode_tutup.dibuka', $rec, $userId, [
                'tahun' => $tahun,
                'bulan' => $bulan,
                'alasan' => $alasan,
            ]);

            Log::info('periode_tutup.dibuka', [
                'periode_tutup_id' => $rec->id,
                'tahun' => $tahun,
                'bulan' => $bulan,
                'oleh' => $userId,
            ]);

            return [
                'success' => true,
                'periode' => $rec,
                'message' => 'Periode '.(self::NAMA_BULAN[$bulan] ?? $bulan).' '.$tahun.' berhasil dibuka kembali.',
            ];
        });
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Private helpers
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Pesan penolakan bila tahun buku sudah ditutup tahunan, null bila belum.
     *
     * Dua bukti yang sah:
     *   1. Jurnal penutup tahunan untuk (lembaga, tahun) — identitasnya
     *      diturunkan secara deterministik, sama dengan yang dipakai
     *      `PenutupanTahunService`.
     *   2. Tahun buku yang ditutup tanpa hasil: tidak ada jurnal penutup,
     *      tetapi bulan penutupnya terkunci dengan catatan penutupan tahun
     *      buku.
     */
    private function tahunBukuDitutupTahunan(string $lembagaId, int $tahun, string $konteks = 'buka'): ?string
    {
        $adaJurnal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('ref_type', PenutupanTahunService::REF_JURNAL_PENUTUP)
            ->where('ref_id', PenutupanTahunService::refId($lembagaId, $tahun))
            ->exists();

        if ($adaJurnal) {
            return $konteks === 'posting'
                ? 'Tahun buku '.$tahun.' sudah ditutup dengan jurnal penutup tahunan, sehingga jurnal pada '
                    .'tanggal ini tidak bisa dicatat. Koreksi atas tahun buku yang sudah tertutup memerlukan '
                    .'prosedur koreksi periode tertutup yang belum disetujui.'
                : 'Tahun buku '.$tahun.' sudah ditutup dengan jurnal penutup tahunan, sehingga '
                    .'periodenya tidak bisa dibuka kembali. Koreksi atas tahun buku yang sudah ditutup '
                    .'memerlukan prosedur koreksi periode tertutup yang belum disetujui.';
        }

        $adaCatatan = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tahun)
            ->where('catatan', 'like', 'Penutupan tahun buku '.$tahun.'%')
            ->exists();

        if ($adaCatatan) {
            return $konteks === 'posting'
                ? 'Tahun buku '.$tahun.' sudah ditutup tahunan, sehingga jurnal pada tanggal ini tidak bisa dicatat. '
                    .'Koreksi atas tahun buku yang sudah ditutup memerlukan prosedur koreksi periode tertutup '
                    .'yang belum disetujui.'
                : 'Tahun buku '.$tahun.' sudah ditutup tahunan, sehingga periodenya tidak bisa '
                    .'dibuka kembali. Koreksi atas tahun buku yang sudah ditutup memerlukan prosedur '
                    .'koreksi periode tertutup yang belum disetujui.';
        }

        return null;
    }

    private function findPeriode(int $tahun, int $bulan, ?string $lembagaId = null): ?PeriodeTutup
    {
        $lembagaId = $lembagaId ?: session('lembaga_id');

        if (! $lembagaId) {
            return PeriodeTutup::query()
                ->where('tahun', $tahun)
                ->where('bulan', $bulan)
                ->first();
        }

        return PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->first();
    }

    /**
     * Pesan + exception untuk periode tertutup.
     */
    private function exceptionTutup(Carbon $tanggal): PeriodeTutupException
    {
        return new PeriodeTutupException(sprintf(
            'Periode %s %d sudah ditutup. Buka kembali periode tersebut di menu Tutup Buku '
            .'sebelum mencatat jurnal, atau gunakan tanggal pada periode yang masih terbuka.',
            self::NAMA_BULAN[$tanggal->month] ?? $tanggal->month,
            $tanggal->year,
        ), $tanggal->year, $tanggal->month);
    }

    /**
     * Periode berjalan = bulan yang sedang berlangsung (belum selesai).
     */
    private function isPeriodeBerjalan(int $tahun, int $bulan): bool
    {
        $now = now();

        return $tahun > $now->year || ($tahun === $now->year && $bulan >= $now->month);
    }

    /**
     * Ringkasan jurnal pada satu bulan: jumlah, total debit/kredit, dan
     * apakah ada jurnal header yang tidak balanced.
     *
     * `jurnal_rusak` memuat identitas jurnal yang jumlah detailnya tidak
     * sama dengan total header — termasuk jurnal yang header-nya sendiri
     * seimbang, sehingga tidak tertangkap oleh pemeriksaan header.
     *
     * @return array{jumlah_jurnal: int, total_debit: float, total_kredit: float, seimbang: bool, jurnal_tidak_balanced: int, jurnal_rusak: array<int, array{nomor: string, detail_debit: float, detail_kredit: float}>}
     */
    private function ringkasanBulan(int $tahun, int $bulan): array
    {
        $dari = Carbon::create($tahun, $bulan, 1)->startOfMonth()->toDateString();
        $sampai = Carbon::create($tahun, $bulan, 1)->endOfMonth()->toDateString();

        $row = JurnalUmumDetail::query()
            ->whereHas('jurnal', fn ($j) => $j->whereBetween('tanggal', [$dari, $sampai]))
            ->selectRaw('SUM(jurnal_umum_detail.debit) as debit, SUM(jurnal_umum_detail.kredit) as kredit')
            ->first();

        $totalDebit = round((float) ($row->debit ?? 0), 2);
        $totalKredit = round((float) ($row->kredit ?? 0), 2);

        $jurnals = JurnalUmum::query()
            ->whereBetween('tanggal', [$dari, $sampai])
            ->withSum('details as jumlah_debit', 'debit')
            ->withSum('details as jumlah_kredit', 'kredit')
            ->get(['id', 'nomor', 'total_debit', 'total_kredit']);

        $jumlahJurnal = $jurnals->count();

        $tidakBalanced = $jurnals->filter(
            fn ($j) => ! JurnalAmount::seimbang((float) $j->total_debit, (float) $j->total_kredit)
        )->count();

        $rusak = $jurnals->filter(function ($j) {
            return ! JurnalAmount::seimbang((float) $j->jumlah_debit, (float) $j->total_debit)
                || ! JurnalAmount::seimbang((float) $j->jumlah_kredit, (float) $j->total_kredit);
        })->map(fn ($j) => [
            'nomor' => $j->nomor,
            'detail_debit' => round((float) $j->jumlah_debit, 2),
            'detail_kredit' => round((float) $j->jumlah_kredit, 2),
        ])->values()->all();

        return [
            'jumlah_jurnal' => $jumlahJurnal,
            'total_debit' => $totalDebit,
            'total_kredit' => $totalKredit,
            'seimbang' => abs($totalDebit - $totalKredit) < 0.01,
            'jurnal_tidak_balanced' => $tidakBalanced,
            'jurnal_rusak' => $rusak,
        ];
    }

    /**
     * Blocker: pembayaran yang sudah diterima tapi belum punya jurnal
     * settlement. Menutup periode tanpa jurnal settlement berarti kas masuk
     * tercatat di bank tetapi tidak pernah masuk buku besar.
     *
     * @return array<int, string>
     */
    private function cekSettlementBelumTerjurnal(int $tahun, int $bulan): array
    {
        $dari = Carbon::create($tahun, $bulan, 1)->startOfMonth()->toDateString();
        $sampai = Carbon::create($tahun, $bulan, 1)->endOfMonth()->toDateString();

        $belumTerjurnal = DB::table('bukti_pembayaran as b')
            ->join('invoice', 'invoice.id', '=', 'b.invoice_id')
            ->join('siklus_akreditasi', 'siklus_akreditasi.id', '=', 'invoice.siklus_id')
            ->where('b.status_verifikasi', BuktiPembayaran::STATUS_DITERIMA)
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')
                    ->from('jurnal_umum')
                    ->where('jurnal_umum.ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
                    ->whereColumn('jurnal_umum.ref_id', 'b.id');
            })
            ->when($lembagaId = session('lembaga_id'), function ($q) use ($lembagaId) {
                $q->where('siklus_akreditasi.lembaga_id', $lembagaId);
            })
            ->select([
                'b.id',
                'b.nominal',
                'b.tanggal_verifikasi',
                'b.tanggal_submit',
                'siklus_akreditasi.lembaga_id',
                'invoice.nomor_invoice',
            ])
            ->get();

        // Settlements yang belum punya jurnal **tidak** dibatasi tanggal
        // verifikasi, karena tanggal akuntansi bisa berbeda dari stempel
        // verifikasi (tanggal transaksi bank). Yang menentukan periode adalah
        // tanggal akuntansi hasil resolusi — supaya kas masuk dihitung pada
        // periode yang memang harus memuatnya.
        $contoh = collect();
        $jumlah = 0;

        foreach ($belumTerjurnal as $baris) {
            try {
                $dasar = $this->tanggalTransaksiBank()->untukSettlementId(
                    (string) $baris->id,
                    $baris->lembaga_id,
                    $baris->tanggal_verifikasi ? Carbon::parse($baris->tanggal_verifikasi) : null,
                    $baris->tanggal_submit ? Carbon::parse($baris->tanggal_submit) : null,
                );
            } catch (\Throwable $e) {
                // Bukti tanggal yang bertentangan: perlakukan sebagai belum
                // terjurnal pada periode stempel verifikasinya, supaya
                // ketidakjelasan itu tidak lolos dari pemeriksaan.
                $dasar = [
                    'tanggal' => $baris->tanggal_verifikasi
                        ? Carbon::parse($baris->tanggal_verifikasi)->startOfDay()
                        : now()->startOfDay(),
                ];
            }

            $tanggal = $dasar['tanggal']->toDateString();
            if ($tanggal < $dari || $tanggal > $sampai) {
                continue;
            }

            $jumlah++;

            if ($contoh->count() < 5) {
                $contoh->push(sprintf(
                    '%s (%s, %s)',
                    $baris->nomor_invoice ?? '-',
                    number_format((float) $baris->nominal, 0, ',', '.'),
                    Carbon::parse($tanggal)->format('d/m/Y'),
                ));
            }
        }

        if ($jumlah === 0) {
            return [];
        }

        $daftar = $contoh->implode('; ');
        $sisa = $jumlah - $contoh->count();

        return [$jumlah.' pembayaran diterima pada periode ini belum memiliki jurnal settlement: '.$daftar
            .($sisa > 0 ? ' dan '.$sisa.' pembayaran lainnya' : '').'.'];
    }

    /**
     * Peringatan data: invoice / honor yang belum punya jurnal akrual.
     *
     * Jurnal akrual dibuat otomatis, tapi kegagalan pembuatan tidak
     * menggagalkan transaksi asal — sehingga bisa ada invoice tanpa jurnal.
     * Keadaan ini surfaced lewat pemeriksaan kesiapan di menu Tutup Buku.
     *
     * @return array<int, string>
     */
    private function cekAkrual(int $tahun, int $bulan): array
    {
        $peringatan = [];

        $dari = Carbon::create($tahun, $bulan, 1)->startOfMonth();
        $sampai = Carbon::create($tahun, $bulan, 1)->endOfMonth();

        $invoiceIds = Invoice::query()
            ->whereBetween('diterbitkan_pada', [$dari, $sampai])
            ->where('status', '!=', Invoice::STATUS_SUPERSEDED)
            ->pluck('id');

        if ($invoiceIds->isNotEmpty()) {
            $adaJurnal = JurnalUmum::query()
                ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
                ->whereIn('ref_id', $invoiceIds)
                ->pluck('ref_id');

            $tanpa = $invoiceIds->diff($adaJurnal)->count();
            if ($tanpa > 0) {
                $peringatan[] = $tanpa.' invoice terbit pada periode ini belum memiliki jurnal akrual pendapatan.';
            }
        }

        $entryIds = LedgerEntry::query()
            ->whereIn('tipe', [
                LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
                LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
                LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
            ])
            ->whereBetween('created_at', [$dari, $sampai])
            ->pluck('id');

        if ($entryIds->isNotEmpty()) {
            $adaJurnal = JurnalUmum::query()
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
                ->whereIn('ref_id', $entryIds)
                ->pluck('ref_id');

            $tanpa = $entryIds->diff($adaJurnal)->count();
            if ($tanpa > 0) {
                $peringatan[] = $tanpa.' beban honor pada periode ini belum memiliki jurnal akrual beban.';
            }
        }

        return $peringatan;
    }

    private function audit(string $aksi, PeriodeTutup $rec, ?string $userId, array $extra): void
    {
        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $userId,
            'aksi' => $aksi,
            'target_type' => 'PeriodeTutup',
            'target_id' => $rec->id,
            'data_sebelum' => null,
            'data_sesesudah' => $extra,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ?? 'system:PeriodeTutupService',
            'lembaga_id' => $rec->lembaga_id ?? session('lembaga_id'),
        ]);
    }
}
