<?php

namespace App\Services\Keuangan;

use App\Models\AkunPengguna;
use App\Models\AuditTrail;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Services\AttachmentService;
use App\Services\LembagaResolver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ApHonorService — Accounts Payable untuk honor Surveior/Verifikator.
 *
 * Mengelola alur pembayaran honor (FR-5.2/5.3 + AP operasional):
 *   1. Honor entry tercipta otomatis via LedgerService (status_pembayaran=belum_dibayar)
 *   2. Keuangan membuat pembayaran (draft) — memilih N honor entry
 *   3. Keuangan menyetujui pembayaran → status=draft→disetujui, honor.status=lunas
 *   4. (Atau) Keuangan membatalkan draft → tidak ada perubahan status honor
 *   5. Honor yang sudah lunas masuk hitungan bukti potong PPh 21 (BuktiPotongService)
 *
 * Invariants:
 *   - Satu honor entry hanya boleh di satu pembayaran (DB UNIQUE on ledger_entry_id)
 *   - total_nominal = SUM(detail.nominal_dibayar) (di-check saat approve)
 *   - status_pembayaran honor berubah ke 'lunas' hanya saat pembayaran disetujui
 *   - Pembatalan pembayaran yang sudah disetujui → honor kembali ke 'belum_dibayar'
 */
class ApHonorService
{
    // ─── Status pembayaran yang diturunkan dari bukti ─────────────────────
    //
    // Status header (`pembayaran_honor.status`) hanya menyatakan tahap
    // request; ia tidak menyatakan apakah uangnya benar-benar keluar.
    // Status di bawah diturunkan dari bukti yang bisa diverifikasi:
    // jurnal settlement yang sudah ter-commit (ACC-38).

    /** Request pembayaran belum disetujui. */
    public const STATUS_PEMBAYARAN_BELUM_DIAJUKAN = 'belum_diajukan';

    /** Request disetujui, jurnal settlement belum dibuat — akuntansi belum lengkap. */
    public const STATUS_PEMBAYARAN_DIAJUKAN = 'diajukan';

    /** Jurnal settlement sudah ter-commit: kas keluar sudah tercatat di buku besar. */
    public const STATUS_PEMBAYARAN_DIBAYAR = 'dibayar';

    /** Request dibatalkan. */
    public const STATUS_PEMBAYARAN_DIBATALKAN = 'dibatalkan';

    /** Batas percobaan ulang ketika nomor pembayaran bentrok. */
    private const MAKS_PERCOBAAN_NOMOR = 5;

    // ─── List / Query ─────────────────────────────────────────────────────

    /**
     * Honor entry yang sudah masuk ke sebuah pembayaran (draft maupun
     * disetujui) tidak boleh muncul lagi di daftar outstanding — kalau tetap
     * muncul, entry yang sama bisa dipilih ulang dan pembayaran kedua akan
     * bentrok dengan UNIQUE constraint pembayaran_honor_detail.ledger_entry_id.
     *
     * Detail pembayaran yang dibatalkan sudah dihapus (cancelPayment), jadi
     * honor-nya otomatis kembali ke daftar outstanding.
     */
    private function honorDalamPembayaran(): Builder
    {
        return PembayaranHonorDetail::query()
            ->select('ledger_entry_id')
            ->whereIn('pembayaran_honor_id', function ($q) {
                $q->select('id')->from('pembayaran_honor')->where('status', '!=', PembayaranHonor::STATUS_DIBATALKAN);
            });
    }

    /**
     * Daftar honor entry yang belum dibayar (status_pembayaran = 'belum_dibayar')
     * dan bertipe AP honor. Filter opsional: peran, penerima_id, periode.
     */
    public function listOutstanding(array $filters = []): Collection
    {
        $query = LedgerEntry::query()
            ->with(['penerima', 'siklus.faskes', 'konfigurasiPajak'])
            ->whereIn('tipe', [
                LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
                LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
                LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
            ])
            ->where('status_pembayaran', LedgerEntry::STATUS_BELUM_DIBAYAR)
            ->whereNotIn('id', $this->honorDalamPembayaran());

        if (isset($filters['peran']) && in_array($filters['peran'], ['surveior', 'verifikator', 'rekomendator'], true)) {
            $tipeMap = [
                'surveior' => LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
                'verifikator' => LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
                'rekomendator' => LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
            ];
            $query->where('tipe', $tipeMap[$filters['peran']]);
        }
        if (! empty($filters['penerima_id'])) {
            $penerimaId = $filters['penerima_id'];
            if (str_starts_with($penerimaId, 'akun:')) {
                // Penerima berbasis akun (mis. rekomendator) tanpa tenaga_ahli
                $query->where('detail->akun_pengguna_id', substr($penerimaId, 5));
            } else {
                $query->where('penerima_tenaga_ahli_id', $penerimaId);
            }
        }
        if (! empty($filters['siklus_id'])) {
            $query->where('siklus_id', $filters['siklus_id']);
        }
        if (! empty($filters['tahun']) && ! empty($filters['bulan'])) {
            $start = Carbon::create($filters['tahun'], $filters['bulan'], 1)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $query->whereBetween('created_at', [$start, $end]);
        }
        if (! empty($filters['q'])) {
            $q = $filters['q'];
            $query->where(function ($w) use ($q) {
                $w->whereHas('penerima', fn ($p) => $p
                    ->where('nama', 'like', "%{$q}%")
                    ->orWhere('nomor_induk_surveior', 'like', "%{$q}%")
                )
                    ->orWhere('detail->penerima_nama', 'like', "%{$q}%")
                    ->orWhereHas('siklus.faskes', fn ($f) => $f->where('nama', 'like', "%{$q}%"));
            });
        }

        // GATE: hanya tampilkan honor jika siklus terkait sudah disetujui rekomendator.
        // Entry diciptakan via LedgerService::triggerHonorSetelahRekomendasi() yang dipanggil
        // SAAT rekomendator menekan "Setujui" di RekomendasiWorkspace. Guard ini bersifat
        // defensif — memastikan entry tidak tampil jika LaporanVerifikasi terkait belum/disetujui.
        $query->whereHas('siklus', function ($s) {
            $s->whereHas('laporanVerifikasi', function ($lv) {
                $lv->where('status_rekomendasi', 'disetujui');
            });
        });

        return $query
            ->orderBy('created_at')
            ->orderBy('penerima_tenaga_ahli_id')
            ->get()
            ->map(fn (LedgerEntry $e) => $this->presentOutstandingEntry($e));
    }

    /**
     * Rekap per-penerima dari semua entry honor yang belum dibayar.
     * Dipakai untuk batching pembayaran dan untuk dashboard "per penerima".
     */
    public function outstandingPerTenagaAhli(array $filters = []): Collection
    {
        $entries = $this->listOutstanding($filters);

        return $entries->groupBy('penerima_key')->map(function (Collection $items, $key) {
            $first = $items->first();

            return [
                'penerima_key' => $key,
                'tenaga_ahli_id' => $first['penerima']['tenaga_ahli_id'] ?? null,
                'akun_pengguna_id' => $first['penerima']['akun_pengguna_id'] ?? null,
                'nomor_induk_surveior' => $first['penerima']['nomor_induk_surveior'] ?? null,
                'nama' => $first['penerima']['nama'] ?? null,
                'peran' => $this->peranFromTipe($first['tipe']),
                'jumlah_penugasan' => $items->count(),
                'total_bruto' => round($items->sum('nominal_bruto'), 2),
                'total_potongan_ppn' => round($items->sum('potongan_ppn'), 2),
                'total_potongan_pph' => round($items->sum('potongan_pph'), 2),
                'total_neto' => round($items->sum('nominal_neto'), 2),
                'entry_ids' => $items->pluck('id')->all(),
            ];
        })->values();
    }

    /**
     * Riwayat pembayaran (header) — diurut terbaru.
     */
    public function listPayments(array $filters = []): Collection
    {
        // 'pembatal' WAJIB di-eager-load: presentPayment() membacanya dan
        // lazy loading dinonaktifkan (AppServiceProvider) — tanpa ini 500.
        $query = PembayaranHonor::with(['details.ledgerEntry.penerima', 'pembuat', 'penyetuju', 'pembatal']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['tahun']) && ! empty($filters['bulan'])) {
            $start = Carbon::create($filters['tahun'], $filters['bulan'], 1)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $query->whereBetween('tanggal_pembayaran', [$start->toDateString(), $end->toDateString()]);
        }

        $payments = $query
            ->orderByDesc('tanggal_pembayaran')
            ->orderByDesc('created_at')
            ->limit(200)
            ->get();

        // Nomor jurnal settlement diambil sekaligus supaya status
        // "sudah dibayar" yang diturunkan dari bukti tidak berubah jadi
        // satu query per baris.
        $jurnalByPayment = JurnalUmum::where('ref_type', SettlementJournalService::REF_AP_HONOR_SETTLEMENT)
            ->whereIn('ref_id', $payments->pluck('id'))
            ->pluck('nomor', 'ref_id')
            ->all();

        return $payments
            ->map(fn (PembayaranHonor $p) => $this->presentPayment(
                $p,
                false,
                $this->paymentStateFromJurnal($p, $jurnalByPayment[$p->id] ?? null),
            ))
            ->values();
    }

    public function getPayment(string $pembayaranId): ?array
    {
        $p = PembayaranHonor::with(['details.ledgerEntry.penerima', 'details.ledgerEntry.siklus.faskes', 'pembuat', 'penyetuju', 'pembatal'])
            ->find($pembayaranId);
        if (! $p) {
            return null;
        }

        $data = $this->presentPayment($p, withDetails: true);

        // Status jurnal Bank Keluar — dipakai UI untuk menonaktifkan tombol
        // "Buat Bank Keluar" setelah jurnal terlanjur dibuat (satu kas keluar
        // = satu jurnal, tidak boleh dobel).
        $jurnal = app(SettlementJournalService::class)->existingJurnal(
            SettlementJournalService::REF_AP_HONOR_SETTLEMENT,
            $p->id,
        );
        $data['sudah_dijurnal'] = $jurnal !== null;
        $data['jurnal_nomor'] = $jurnal?->nomor;
        $data = array_merge($data, $this->paymentStateFromJurnal($p, $jurnal?->nomor));

        return $data;
    }

    /**
     * Daftar pembayaran honor yang sudah dibayar (disetujui) beserta status
     * jurnal Bank Keluar-nya.
     *
     * Dipakai oleh menu "Kas Keluar" di AP: daftar antrean kas keluar yang
     * belum diposting ke buku besar, plus yang sudah punya jurnal.
     *
     * Mirrors PiutangService::detail() yang menyertakan blok
     * `jurnal_bank_masuk` (total/sudah/belum) untuk sisi AR.
     */
    public function listBankKeluar(array $filters = []): array
    {
        $query = PembayaranHonor::with([
            'details.ledgerEntry.penerima',
            'details.ledgerEntry.siklus.faskes',
            'pembuat',
            'penyetuju',
            'pembatal',
        ])->where('status', PembayaranHonor::STATUS_DISETUJUI);

        if (! empty($filters['tahun']) && ! empty($filters['bulan'])) {
            $start = Carbon::create($filters['tahun'], $filters['bulan'], 1)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $query->whereBetween('tanggal_pembayaran', [$start->toDateString(), $end->toDateString()]);
        }

        $payments = $query
            ->orderByDesc('tanggal_pembayaran')
            ->orderByDesc('created_at')
            ->limit(200)
            ->get();

        // Nomor jurnal settlement per pembayaran — supaya UI bisa
        // membedakan yang sudah diposting dari yang belum.
        $jurnalByPayment = JurnalUmum::where('ref_type', SettlementJournalService::REF_AP_HONOR_SETTLEMENT)
            ->whereIn('ref_id', $payments->pluck('id'))
            ->pluck('nomor', 'ref_id')
            ->all();

        $entries = $payments->map(fn (PembayaranHonor $p) => $this->presentPayment(
            $p,
            false,
            $this->paymentStateFromJurnal($p, $jurnalByPayment[$p->id] ?? null),
        ))
            ->map(function (array $row, int $index) use ($payments, $jurnalByPayment) {
                $id = $payments[$index]->id;
                $row['jurnal_nomor'] = $jurnalByPayment[$id] ?? null;
                $row['sudah_dijurnal'] = isset($jurnalByPayment[$id]);

                return $row;
            })
            ->values();

        $sudah = $entries->filter(fn ($r) => $r['sudah_dijurnal'])->count();

        return [
            'data' => $entries,
            'ringkasan' => [
                'total_pembayaran' => $entries->count(),
                'sudah_dijurnal' => $sudah,
                'belum_dijurnal' => $entries->count() - $sudah,
                'total_belum_dijurnal' => round($entries->filter(fn ($r) => ! $r['sudah_dijurnal'])->sum('total_nominal'), 2),
                'total_sudah_dijurnal' => round($entries->filter(fn ($r) => $r['sudah_dijurnal'])->sum('total_nominal'), 2),
            ],
        ];
    }

    // ─── Dashboard / KPI ──────────────────────────────────────────────────

    /**
     * Snapshot untuk dasbor AP Keuangan — KPI, aging, top penerima.
     */
    public function dashboardSnapshot(): array
    {
        $outstanding = LedgerEntry::whereIn('tipe', [
            LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
            LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
            LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
        ])
            ->where('status_pembayaran', LedgerEntry::STATUS_BELUM_DIBAYAR)
            ->whereNotIn('id', $this->honorDalamPembayaran())
            ->whereHas('siklus', function ($s) {
                $s->whereHas('laporanVerifikasi', function ($lv) {
                    $lv->where('status_rekomendasi', 'disetujui');
                });
            });

        $kpi = [
            'total_ap_outstanding' => (float) $outstanding->sum('nominal_neto'),
            'jumlah_honor_belum_dibayar' => $outstanding->count(),
            'jumlah_surveior_outstanding' => (clone $outstanding)->where('tipe', LedgerEntry::TIPE_AP_HONOR_SURVEIOR)->count(),
            'jumlah_verifikator_outstanding' => (clone $outstanding)->where('tipe', LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR)->count(),
            'jumlah_rekomendator_outstanding' => (clone $outstanding)->where('tipe', LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR)->count(),
        ];

        $startOfMonth = now()->startOfMonth();
        $endOfMonth = now()->endOfMonth();

        $disetujuiBulanIni = PembayaranHonor::where('status', PembayaranHonor::STATUS_DISETUJUI)
            ->whereBetween('tanggal_pembayaran', [$startOfMonth->toDateString(), $endOfMonth->toDateString()]);

        // "Sudah dibayar" berarti jurnal settlement-nya sudah ter-commit.
        // Request yang hanya disetujui belum tentu berarti kasnya keluar —
        // kredit bank hanya sah setelah jurnal settlement benar-benar ada
        // (ACC-38).
        $sudahDibayarId = JurnalUmum::where('ref_type', SettlementJournalService::REF_AP_HONOR_SETTLEMENT)
            ->whereIn('ref_id', (clone $disetujuiBulanIni)->select('id'))
            ->pluck('ref_id')
            ->all();

        $totalDisetujui = (float) (clone $disetujuiBulanIni)->sum('total_nominal');
        $jumlahDisetujui = (clone $disetujuiBulanIni)->count();
        $totalDibayar = (float) (clone $disetujuiBulanIni)->whereIn('id', $sudahDibayarId)->sum('total_nominal');
        $jumlahDibayar = (clone $disetujuiBulanIni)->whereIn('id', $sudahDibayarId)->count();

        $kpi['total_dibayar_bulan_ini'] = $totalDibayar;
        $kpi['jumlah_pembayaran_bulan_ini'] = $jumlahDibayar;
        // Disetujui tapi belum ada jurnal settlement: akuntansinya belum
        // lengkap, jadi tidak boleh ikut dihitung sebagai "dibayar". Ketiga
        // angka ini sengaja dipisah supaya selisihnya terlihat, bukan
        // tersembunyi di dalam satu total.
        $kpi['total_disetujui_bulan_ini'] = round($totalDisetujui, 2);
        $kpi['jumlah_disetujui_bulan_ini'] = $jumlahDisetujui;
        $kpi['total_disetujui_belum_dijurnal_bulan_ini'] = round($totalDisetujui - $totalDibayar, 2);
        $kpi['jumlah_disetujui_belum_dijurnal_bulan_ini'] = $jumlahDisetujui - $jumlahDibayar;

        return [
            'kpi' => $kpi,
            'aging' => $this->apAging($outstanding),
            'top_penerima' => $this->apTopPenerima($outstanding),
            'tanggal_snapshot' => now()->toDateString(),
        ];
    }

    /**
     * Aging buckets untuk AP outstanding, dihitung dari created_at
     * entry honor (tanggal honor menjadi tagihan).
     */
    private function apAging($query): array
    {
        $now = now();
        $entries = $query->get(['id', 'nominal_neto', 'created_at']);
        $buckets = [
            '0_30' => ['nilai' => 0.0, 'count' => 0, 'label' => '0-30 hari'],
            '31_60' => ['nilai' => 0.0, 'count' => 0, 'label' => '31-60 hari'],
            '61_90' => ['nilai' => 0.0, 'count' => 0, 'label' => '61-90 hari'],
            '>90' => ['nilai' => 0.0, 'count' => 0, 'label' => '>90 hari'],
        ];
        foreach ($entries as $e) {
            $days = (int) $now->diffInDays(Carbon::parse($e->created_at), false) * -1; // positive = days ago
            $days = max(0, $days);
            $key = match (true) {
                $days <= 30 => '0_30',
                $days <= 60 => '31_60',
                $days <= 90 => '61_90',
                default => '>90',
            };
            $buckets[$key]['nilai'] += (float) $e->nominal_neto;
            $buckets[$key]['count'] += 1;
        }
        foreach ($buckets as $k => $b) {
            $buckets[$k]['nilai'] = round($b['nilai'], 2);
        }

        return $buckets;
    }

    private function apTopPenerima($query): Collection
    {
        $entries = (clone $query)->with(['penerima', 'siklus.faskes'])->get()
            ->map(fn (LedgerEntry $e) => $this->presentOutstandingEntry($e));

        return $entries->groupBy('penerima_key')->map(function ($items, $key) {
            $first = $items->first();

            return [
                'penerima_key' => $key,
                'tenaga_ahli_id' => $first['penerima']['tenaga_ahli_id'] ?? null,
                'akun_pengguna_id' => $first['penerima']['akun_pengguna_id'] ?? null,
                'nomor_induk_surveior' => $first['penerima']['nomor_induk_surveior'] ?? null,
                'nama' => $first['penerima']['nama'] ?? null,
                'jumlah_honor' => $items->count(),
                'total_neto' => round($items->sum('nominal_neto'), 2),
            ];
        })->sortByDesc('total_neto')->take(10)->values();
    }

    // ─── Mutation: Create / Approve / Cancel ──────────────────────────────

    /**
     * Buat pembayaran draft. Honor-honor yang dipilih akan di-"lock"
     * (cek status masih belum_dibayar). Jika ada yang sudah lunas atau
     * tidak ditemukan, return null + error message.
     *
     * @param  string[]  $ledgerEntryIds
     * @return array{success: bool, pembayaran?: PembayaranHonor, error?: string}
     */
    public function createPayment(
        array $ledgerEntryIds,
        array $paymentMeta,
        string $userId,
        $buktiTransferFile = null,
    ): array {
        if (empty($ledgerEntryIds)) {
            return ['success' => false, 'error' => 'Pilih minimal satu honor entry untuk dibayar.'];
        }

        // Nomor pembayaran dijamin unik oleh index unik pada
        // pembayaran_honor.nomor_pembayaran. Dua permintaan yang dibuat
        // secara bersamaan bisa menghitung nomor yang sama: yang satu berhasil,
        // yang lain bentrok. Bentrok nomor dicoba ulang dengan
        // nomor yang baru; pelanggaran unik lain (satu entri masuk dua
        // pembayaran) dikembalikan sebagai pesan yang jelas, bukan error 500.
        for ($percobaan = 1; $percobaan <= self::MAKS_PERCOBAAN_NOMOR; $percobaan++) {
            try {
                return DB::transaction(function () use ($ledgerEntryIds, $paymentMeta, $userId, $buktiTransferFile) {
                    $entries = LedgerEntry::whereIn('id', $ledgerEntryIds)
                        ->whereIn('tipe', [
                            LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
                            LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
                            LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
                        ])
                        ->lockForUpdate()->get();

                    if ($entries->count() !== count($ledgerEntryIds)) {
                        return ['success' => false, 'error' => 'Sebagian honor entry tidak ditemukan atau bukan AP honor.'];
                    }

                    $notPayable = $entries->filter(fn ($e) => ! $e->isBelumDibayar());
                    if ($notPayable->isNotEmpty()) {
                        return [
                            'success' => false,
                            'error' => 'Sebagian entry sudah lunas: '.$notPayable->pluck('id')->take(3)->implode(', '),
                        ];
                    }

                    // Entry yang sudah masuk pembayaran lain (draft/disetujui) tidak boleh
                    // ditambahkan lagi — UNIQUE constraint pembayaran_honor_detail akan
                    // menolaknya dengan error DB yang tidak informatif.
                    $sudahDibayar = PembayaranHonorDetail::query()
                        ->whereIn('ledger_entry_id', $ledgerEntryIds)
                        ->whereIn('pembayaran_honor_id', function ($q) {
                            $q->select('id')->from('pembayaran_honor')->where('status', '!=', PembayaranHonor::STATUS_DIBATALKAN);
                        })
                        ->count();
                    if ($sudahDibayar > 0) {
                        return [
                            'success' => false,
                            'error' => 'Sebagian honor sudah termasuk dalam pembayaran lain yang masih aktif. Batalkan pembayaran tersebut terlebih dahulu.',
                        ];
                    }
                    if ($error = $this->recipientError($entries, count($ledgerEntryIds))) {
                        return $error;
                    }

                    $total = round((float) $entries->sum('nominal_neto'), 2);
                    $nomor = $this->generateNomorPembayaran(Carbon::parse($paymentMeta['tanggal_pembayaran'] ?? now()));

                    $pathBukti = null;
                    if ($buktiTransferFile) {
                        $attachment = new AttachmentService;
                        $pathBukti = $attachment->store($buktiTransferFile, 'bukti_pembayaran');
                    }

                    $p = PembayaranHonor::create([
                        'id' => (string) Str::uuid(),
                        'nomor_pembayaran' => $nomor,
                        'tanggal_pembayaran' => $paymentMeta['tanggal_pembayaran'] ?? now()->toDateString(),
                        'metode' => $paymentMeta['metode'] ?? PembayaranHonor::METODE_TRANSFER,
                        'bank_pengirim' => $paymentMeta['bank_pengirim'] ?? null,
                        'nomor_rekening_tujuan' => $paymentMeta['nomor_rekening_tujuan'] ?? null,
                        'atas_nama' => $paymentMeta['atas_nama'] ?? null,
                        'total_nominal' => $total,
                        'status' => PembayaranHonor::STATUS_DRAFT,
                        'dibuat_oleh' => $userId,
                        'catatan' => $paymentMeta['catatan'] ?? null,
                        'path_bukti_transfer' => $pathBukti,
                    ]);

                    foreach ($entries as $e) {
                        PembayaranHonorDetail::create([
                            'id' => (string) Str::uuid(),
                            'pembayaran_honor_id' => $p->id,
                            'ledger_entry_id' => $e->id,
                            'nominal_dibayar' => (float) $e->nominal_neto,
                        ]);
                    }

                    $this->audit('ap_honor.payment_created', $p, $userId, [
                        'nomor_pembayaran' => $nomor,
                        'jumlah_line_item' => $entries->count(),
                        'total_nominal' => $total,
                        'metode' => $p->metode,
                    ]);

                    Log::info('ap_honor.payment_created', [
                        'pembayaran_id' => $p->id,
                        'nomor' => $nomor,
                        'total' => $total,
                        'lines' => $entries->count(),
                    ]);

                    return ['success' => true, 'pembayaran' => $p->fresh(['details'])];
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($percobaan < self::MAKS_PERCOBAAN_NOMOR && $this->bentrokNomorPembayaran($e)) {
                    continue;
                }

                if ($this->bentrokDetailPembayaran($e)) {
                    return [
                        'success' => false,
                        'error' => 'Sebagian honor sudah termasuk dalam pembayaran lain yang masih aktif. Batalkan pembayaran tersebut terlebih dahulu.',
                    ];
                }

                throw $e;
            }
        }

        return ['success' => false, 'error' => 'Pembayaran honor gagal dibuat karena nomor pembayaran bentrok. Coba lagi.'];
    }

    /** Pelanggaran unique pada kolom nomor pembayaran. */
    private function bentrokNomorPembayaran(UniqueConstraintViolationException $e): bool
    {
        return str_contains($e->getMessage(), 'nomor_pembayaran');
    }

    /** Pelanggaran unique pada detail pembayaran (satu entri, dua pembayaran). */
    private function bentrokDetailPembayaran(UniqueConstraintViolationException $e): bool
    {
        return str_contains($e->getMessage(), 'ledger_entry_id');
    }

    /**
     * Edit pembayaran yang masih berstatus draft.
     *
     * Hanya header (tanggal, metode, info bank, catatan) yang bisa diubah —
     * line item honor sudah terkunci saat draft dibuat. Pembayaran yang sudah
     * disetujui/dibatalkan tidak boleh diedit (harus dibatalkan dulu).
     *
     * @return array{success: bool, pembayaran?: PembayaranHonor, error?: string}
     */
    public function updatePayment(string $pembayaranId, array $data, string $userId): array
    {
        return DB::transaction(function () use ($pembayaranId, $data, $userId) {
            $p = PembayaranHonor::with('details')->lockForUpdate()->find($pembayaranId);
            if (! $p) {
                return ['success' => false, 'error' => 'Pembayaran tidak ditemukan.'];
            }
            if ($p->status !== PembayaranHonor::STATUS_DRAFT) {
                return [
                    'success' => false,
                    'error' => 'Hanya pembayaran berstatus draft yang dapat diedit. Batalkan pembayaran terlebih dahulu.',
                ];
            }
            if ($p->details->isEmpty()) {
                return [
                    'success' => false,
                    'error' => 'Pembayaran ini tidak memiliki line item honor sehingga tidak dapat diedit.',
                ];
            }

            $entries = LedgerEntry::whereIn('id', $p->details->pluck('ledger_entry_id'))->lockForUpdate()->get();
            if ($error = $this->recipientError($entries, $p->details->count())) {
                return $error;
            }

            $sebelum = [
                'tanggal_pembayaran' => $p->tanggal_pembayaran?->toDateString(),
                'metode' => $p->metode,
                'bank_pengirim' => $p->bank_pengirim,
                'nomor_rekening_tujuan' => $p->nomor_rekening_tujuan,
                'atas_nama' => $p->atas_nama,
                'catatan' => $p->catatan,
            ];

            $p->update([
                'tanggal_pembayaran' => $data['tanggal_pembayaran'] ?? $p->tanggal_pembayaran,
                'metode' => $data['metode'] ?? $p->metode,
                'bank_pengirim' => array_key_exists('bank_pengirim', $data) ? $data['bank_pengirim'] : $p->bank_pengirim,
                'nomor_rekening_tujuan' => array_key_exists('nomor_rekening_tujuan', $data) ? $data['nomor_rekening_tujuan'] : $p->nomor_rekening_tujuan,
                'atas_nama' => array_key_exists('atas_nama', $data) ? $data['atas_nama'] : $p->atas_nama,
                'catatan' => array_key_exists('catatan', $data) ? $data['catatan'] : $p->catatan,
            ]);

            $this->audit('ap_honor.payment_updated', $p, $userId, [
                'nomor_pembayaran' => $p->nomor_pembayaran,
                'sebelum' => $sebelum,
                'sesudah' => [
                    'tanggal_pembayaran' => $p->tanggal_pembayaran?->toDateString(),
                    'metode' => $p->metode,
                    'bank_pengirim' => $p->bank_pengirim,
                    'nomor_rekening_tujuan' => $p->nomor_rekening_tujuan,
                    'atas_nama' => $p->atas_nama,
                    'catatan' => $p->catatan,
                ],
            ]);

            Log::info('ap_honor.payment_updated', [
                'pembayaran_id' => $p->id,
                'nomor' => $p->nomor_pembayaran,
            ]);

            return ['success' => true, 'pembayaran' => $p->fresh(['details'])];
        });
    }

    /**
     * Setujui pembayaran: ubah status → disetujui, setujui_oleh, tanggal_disetujui.
     * Update semua honor entry terkait → status_pembayaran='lunas', tanggal_dibayar.
     * Idempotent: pembayaran yang sudah disetujui tidak diproses ulang.
     */
    public function approvePayment(string $pembayaranId, string $userId): array
    {
        return DB::transaction(function () use ($pembayaranId, $userId) {
            $p = PembayaranHonor::with('details')->lockForUpdate()->find($pembayaranId);
            if (! $p) {
                return ['success' => false, 'error' => 'Pembayaran tidak ditemukan.'];
            }
            if ($p->status === PembayaranHonor::STATUS_DISETUJUI) {
                return ['success' => true, 'pembayaran' => $p, 'info' => 'Pembayaran sudah disetujui sebelumnya.'];
            }
            if ($p->status === PembayaranHonor::STATUS_DIBATALKAN) {
                return ['success' => false, 'error' => 'Pembayaran sudah dibatalkan, tidak dapat disetujui.'];
            }

            // Validasi integritas sebelum menyetujui:
            //   1. pembayaran harus punya line item
            //   2. total header harus sama dengan jumlah line item
            //   3. honor yang akan dibayar masih berstatus belum_dibayar
            if ($p->details->isEmpty()) {
                return ['success' => false, 'error' => 'Pembayaran tidak memiliki line item honor.'];
            }

            $totalDetail = round((float) $p->details->sum('nominal_dibayar'), 2);
            $totalHeader = round((float) $p->total_nominal, 2);
            if (abs($totalDetail - $totalHeader) > 0.01) {
                return [
                    'success' => false,
                    'error' => 'Total pembayaran (Rp '.number_format($totalHeader, 0, ',', '.')
                        .') tidak sesuai dengan jumlah line item (Rp '.number_format($totalDetail, 0, ',', '.')
                        .'). Perbaiki draft pembayaran sebelum menyetujui.',
                ];
            }

            $entries = LedgerEntry::whereIn('id', $p->details->pluck('ledger_entry_id'))->lockForUpdate()->get();
            if ($error = $this->recipientError($entries, $p->details->count())) {
                return $error;
            }
            if ($entries->count() !== $p->details->count()) {
                return [
                    'success' => false,
                    'error' => 'Sebagian honor pada pembayaran ini sudah tidak ditemukan. Batalkan pembayaran lalu buat ulang.',
                ];
            }
            $notPayable = $entries->filter(fn (LedgerEntry $e) => ! $e->isBelumDibayar());
            if ($notPayable->isNotEmpty()) {
                return [
                    'success' => false,
                    'error' => 'Sebagian honor sudah lunas sehingga tidak dapat disetujui lagi: '
                        .$notPayable->pluck('id')->take(3)->implode(', '),
                ];
            }

            $p->update([
                'status' => PembayaranHonor::STATUS_DISETUJUI,
                'disetujui_oleh' => $userId,
                'tanggal_disetujui' => now(),
            ]);

            $detailIds = $p->details->pluck('ledger_entry_id');
            LedgerEntry::whereIn('id', $detailIds)
                ->where('status_pembayaran', LedgerEntry::STATUS_BELUM_DIBAYAR)
                ->update([
                    'status_pembayaran' => LedgerEntry::STATUS_LUNAS,
                    'tanggal_dibayar' => $p->tanggal_pembayaran,
                ]);

            // Buat hutang pajak PPh 21 untuk setiap penerima honor
            $hutangService = new HutangPajakService;
            $hutangService->createFromPembayaran($p, $userId);

            // Settlement AP Honor — jurnal Bank Keluar (Dr Utang Honor,
            // Cr Bank) TIDAK dibuat di sini. Kredit bank adalah aksi
            // eksplisit dari tim Keuangan lewat tombol "Buat Jurnal Bank
            // Keluar" (POST /api/keuangan/settlement/bank-keluar) — akun
            // bank hanya boleh dikredit setelah pengeluaran kas
            // dikonfirmasi terhadap mutasi rekening (rekonsiliasi bank).
            // Konsepnya sama dengan jurnal Bank Masuk di sisi AR.

            $this->audit('ap_honor.payment_approved', $p, $userId, [
                'nomor_pembayaran' => $p->nomor_pembayaran,
                'jumlah_line_item' => $p->details->count(),
                'total_nominal' => (float) $p->total_nominal,
            ]);

            Log::info('ap_honor.payment_approved', [
                'pembayaran_id' => $p->id,
                'total' => (float) $p->total_nominal,
            ]);

            return ['success' => true, 'pembayaran' => $p->fresh(['details'])];
        });
    }

    /**
     * Batalkan **request pembayaran** honor.
     *
     * Yang dibatalkan di sini adalahpermintaan untuk membayar, BUKAN hak
     * honor itu sendiri:
     *
     *   - entitlement honor tetap sah → beban honor (5101/5102/5103),
     *     utang honor (2107), dan kewajiban pajak (2102) TETAP tercatat di
     *     buku besar. Membatalkannya berarti membatalkan permintaan
     *     pencairan, bukan membatalkan pengakuan;
     *   - tidak ada pergerakan kas. Pembatalan tidak pernah menyentuh bank;
     *   - pembatalan entitlement (membalik jurnal akrual) adalah operasi
     *     terpisah: `HonorEntitlementService::cancelEntitlement()`.
     *
     * Request yang SUDAH punya jurnal settlement (sudah dicatat sebagai
     * pengeluaran kas) tidak boleh dibatalkan di sini: pembatalannya akan
     * membutuhkan mutasi kas masuk yang belum terverifikasi, dan pemulangan
     * honor yang sudah dibayar adalah alur terpisah (refund/recovery) yang
     * di luar lingkup Batch C.4. Jalur itu ditutup (fail-closed).
     *
     * Idempotent: request yang sudah dibatalkan tidak diproses ulang.
     *
     * @return array{success: bool, pembayaran?: PembayaranHonor, error?: string, info?: string}
     */
    public function cancelPayment(string $pembayaranId, string $userId, string $alasan): array
    {
        return DB::transaction(function () use ($pembayaranId, $userId, $alasan) {
            $p = PembayaranHonor::with('details')->lockForUpdate()->find($pembayaranId);
            if (! $p) {
                return ['success' => false, 'error' => 'Pembayaran tidak ditemukan.'];
            }
            if ($p->status === PembayaranHonor::STATUS_DIBATALKAN) {
                return ['success' => true, 'pembayaran' => $p, 'info' => 'Pembayaran sudah dibatalkan sebelumnya.'];
            }

            $wasApproved = $p->status === PembayaranHonor::STATUS_DISETUJUI;
            $detailIds = $p->details->pluck('ledger_entry_id');

            // Request yang sudah punya jurnal settlement berarti kas keluar
            // sudah dicatat di buku besar. Membatalkannya butuh mutasi kas
            // masuk (pemulangan) yang belum terverifikasi → ditutup.
            if ($wasApproved) {
                $settlement = app(SettlementJournalService::class)->existingJurnal(
                    SettlementJournalService::REF_AP_HONOR_SETTLEMENT,
                    $p->id,
                );
                if ($settlement) {
                    Log::warning('ap_honor.payment_cancel_after_settlement', [
                        'pembayaran_id' => $p->id,
                        'jurnal_id' => $settlement->id,
                        'reason' => 'Request pembayaran sudah punya jurnal settlement',
                    ]);

                    return [
                        'success' => false,
                        'error' => 'Pembayaran ini sudah punya jurnal Bank Keluar, sehingga kas keluar sudah tercatat. '
                            .'Pembatalan honor yang sudah dibayar memerlukan alur pemulangan dana yang belum tersedia, '
                            .'sehingga pembatalan ditolak.',
                    ];
                }
            }

            $p->update([
                'status' => PembayaranHonor::STATUS_DIBATALKAN,
                'dibatalkan_oleh' => $userId,
                'tanggal_dibatalkan' => now(),
                'alasan_batal' => $alasan,
            ]);

            // Kembalikan honor ke belum_dibayar HANYA jika pembayaran sudah
            // disetujui (jadi rollback). Jika masih draft, honor tetap
            // belum_dibayar (tidak berubah).
            //
            // Hanya entry yang masih berstatus `lunas` yang dikembalikan.
            // Entry yang statusnya sudah `dibatalkan` (entitlement dicabut)
            // tidak boleh dihidupkan kembali oleh pembatalan request.
            if ($wasApproved && $detailIds->isNotEmpty()) {
                LedgerEntry::whereIn('id', $detailIds)
                    ->where('status_pembayaran', LedgerEntry::STATUS_LUNAS)
                    ->update([
                        'status_pembayaran' => LedgerEntry::STATUS_BELUM_DIBAYAR,
                        'tanggal_dibayar' => null,
                    ]);
            }

            // Hapus detail rows agar honor entry bisa dimasukkan ke
            // pembayaran baru. Audit trail tetap mencatat pembatalan
            // via aksi 'ap_honor.payment_cancelled' di atas.
            PembayaranHonorDetail::where('pembayaran_honor_id', $p->id)->delete();

            $this->audit('ap_honor.payment_cancelled', $p, $userId, [
                'nomor_pembayaran' => $p->nomor_pembayaran,
                'alasan' => $alasan,
                'was_approved' => $wasApproved,
                'cakupan' => 'request_pembayaran',
                'akrual_honor' => 'tidak_dibalik',
            ]);

            Log::info('ap_honor.payment_cancelled', [
                'pembayaran_id' => $p->id,
                'was_approved' => $wasApproved,
                'alasan' => $alasan,
            ]);

            return ['success' => true, 'pembayaran' => $p->fresh(['details'])];
        });
    }

    // ─── Helpers ──────────────────────────────────────────────────────────

    /**
     * Generate nomor pembayaran dengan format BYR/YYYY/MM/NNNN
     * — urut per bulan, reset tiap bulan.
     */
    private function generateNomorPembayaran(Carbon $tanggal): string
    {
        $prefix = sprintf('BYR/%04d/%02d/', $tanggal->year, $tanggal->month);

        // Index unik pada pembayaran_honor.nomor_pembayaran bersifat GLOBAL,
        // jadi penomoran juga harus menghitung seluruh pembayaran — bukan
        // hanya milik lemma aktif, dan bukan hanya yang masih punya detail.
        // Pembayaran yang dibatalkan kehilangan detailnya (detail dihapus saat
        // pembatalan), sehingga dengan scope lemma pembayaran itu tak terlihat
        // dan nomor yang sama dipakai lagi → bentrok index unik.
        $count = DB::table('pembayaran_honor')
            ->whereYear('tanggal_pembayaran', $tanggal->year)
            ->whereMonth('tanggal_pembayaran', $tanggal->month)
            ->count();

        return $prefix.str_pad((string) ($count + 1), 4, '0', STR_PAD_LEFT);
    }

    private function audit(string $aksi, PembayaranHonor $p, string $userId, array $extra): void
    {
        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $userId,
            'aksi' => $aksi,
            'target_type' => 'PembayaranHonor',
            'target_id' => $p->id,
            'lembaga_id' => app(LembagaResolver::class)->resolve(
                app(LembagaResolver::class)->fromPembayaranHonor($p->id),
                $userId
            ),
            'data_sebelum' => null,
            'data_sesudah' => array_merge([
                'nomor_pembayaran' => $p->nomor_pembayaran,
                'status' => $p->status,
                'total_nominal' => (float) $p->total_nominal,
            ], $extra),
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }

    private function recipientError(Collection $entries, int $expected): ?array
    {
        $id = session('lembaga_id');
        if ($id !== null && $entries->count() === $expected) {
            $entries->load(['siklus', 'penerima' => fn ($query) => $query->lockForUpdate()]);
            if ($entries->every(fn (LedgerEntry $entry) => $entry->siklus?->lembaga_id === $id
                && ($entry->penerima?->lembaga_id === $id || $this->hasAccountRecipient($entry)))) {
                return null;
            }
        }
        Log::warning('ap_honor.recipient_unavailable');

        return ['success' => false, 'error' => 'Penerima honor tidak tersedia untuk lembaga aktif.'];
    }

    private function hasAccountRecipient(LedgerEntry $entry): bool
    {
        $accountId = $entry->detail['akun_pengguna_id'] ?? null;
        $id = session('lembaga_id');
        if ($entry->tipe !== LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR || $entry->penerima_tenaga_ahli_id
            || ! $id || ! is_string($accountId)) {
            return false;
        }

        return AkunPengguna::whereKey($accountId)->first()?->selarasDenganLembaga($id) === true;
    }

    private function presentOutstandingEntry(LedgerEntry $e): array
    {
        $hariOutstanding = (int) now()->diffInDays(Carbon::parse($e->created_at), false) * -1;
        $detail = $e->detail ?? [];

        $penerima = $e->penerima ? [
            'tenaga_ahli_id' => $e->penerima->id,
            'akun_pengguna_id' => null,
            'nomor_induk_surveior' => $e->penerima->nomor_induk_surveior,
            'nama' => $e->penerima->nama,
            'peran' => $e->penerima->peran,
            'npwp' => $e->penerima->npwp,
            'nama_pajak' => $e->penerima->nama_pajak,
            'no_rekening' => $e->penerima->no_rekening,
            'nama_bank' => $e->penerima->nama_bank,
            'atas_nama_rekening' => $e->penerima->atas_nama_rekening,
        ] : null;

        // Akun rekomendator belum tentu tertaut ke tenaga_ahli — nama
        // disimpan di detail entry agar honor tetap tampil dengan penerima.
        if (! $penerima && ! empty($detail['penerima_nama']) && $this->hasAccountRecipient($e)) {
            $penerima = [
                'tenaga_ahli_id' => null,
                'akun_pengguna_id' => $detail['akun_pengguna_id'] ?? null,
                'nomor_induk_surveior' => null,
                'nama' => $detail['penerima_nama'],
                'peran' => $this->peranFromTipe($e->tipe),
                'npwp' => null,
                'nama_pajak' => null,
                'no_rekening' => $detail['no_rekening'] ?? null,
                'nama_bank' => $detail['nama_bank'] ?? null,
                'atas_nama_rekening' => $detail['atas_nama_rekening'] ?? null,
            ];
        }

        return [
            'id' => $e->id,
            'tipe' => $e->tipe,
            'status_pembayaran' => $e->status_pembayaran,
            'tanggal_honor' => $e->created_at?->toDateString(),
            'hari_outstanding' => max(0, $hariOutstanding),
            'nominal_bruto' => (float) $e->nominal_bruto,
            'dpp' => round((float) $e->nominal_bruto * 0.5, 2),
            'potongan_ppn' => 0.0,
            'potongan_pph' => (float) $e->potongan_pph,
            'nominal_neto' => (float) $e->nominal_neto,
            'penerima' => $penerima,
            'penerima_key' => $penerima['tenaga_ahli_id']
                ?? (! empty($penerima['akun_pengguna_id']) ? 'akun:'.$penerima['akun_pengguna_id'] : null),
            'siklus' => $e->siklus ? [
                'id' => $e->siklus->id,
                'faskes_nama' => $e->siklus->faskes?->nama,
            ] : null,
            'penugasan_id' => $detail['penugasan_id'] ?? null,
        ];
    }

    private function peranFromTipe(string $tipe): string
    {
        return match ($tipe) {
            LedgerEntry::TIPE_AP_HONOR_SURVEIOR => 'surveior',
            LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR => 'verifikator',
            LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR => 'rekomendator',
            default => 'unknown',
        };
    }

    /**
     * Status pembayaran honor yang diturunkan dari bukti (ACC-38).
     *
     * Status header hanya menyatakan tahap request. Fakta "uang sudah
     * keluar" diturunkan dari jurnal settlement yang sudah ter-commit:
     * kredit bank hanya sah setelah jurnal itu benar-benar ada di buku
     * besar. Request yang disetujui tapi belum punya jurnal berarti
     * akuntansinya belum lengkap — bukan "sudah dibayar".
     *
     * @param  string|null  $jurnalSettlement  nomor jurnal settlement yang
     *                                         sudah ter-commit (null = belum)
     * @return array{status_pembayaran: string, status_request: string, sudah_disetujui: bool, sudah_dijurnal: bool, jurnal_nomor: string|null, akuntansi_lengkap: bool}
     */
    public function paymentState(PembayaranHonor $p, ?string $jurnalSettlement = null): array
    {
        if ($jurnalSettlement === null) {
            $jurnalSettlement = app(SettlementJournalService::class)->existingJurnal(
                SettlementJournalService::REF_AP_HONOR_SETTLEMENT,
                $p->id,
            )?->nomor;
        }

        return $this->paymentStateFromJurnal($p, $jurnalSettlement);
    }

    /**
     * Bentuk status pembayaran dari nomor jurnal settlement yang sudah
     * diketahui pemanggil (dipakai untuk pemuatan massal tanpa query per
     * baris).
     *
     * @return array{status_pembayaran: string, status_request: string, sudah_disetujui: bool, sudah_dijurnal: bool, jurnal_nomor: string|null, akuntansi_lengkap: bool}
     */
    public function paymentStateFromJurnal(PembayaranHonor $p, ?string $jurnalSettlement): array
    {
        $status = match (true) {
            $p->status === PembayaranHonor::STATUS_DIBATALKAN => self::STATUS_PEMBAYARAN_DIBATALKAN,
            $p->status === PembayaranHonor::STATUS_DRAFT => self::STATUS_PEMBAYARAN_BELUM_DIAJUKAN,
            $jurnalSettlement !== null => self::STATUS_PEMBAYARAN_DIBAYAR,
            default => self::STATUS_PEMBAYARAN_DIAJUKAN,
        };

        return [
            'status_pembayaran' => $status,
            'status_request' => $p->status,
            'sudah_disetujui' => $p->status === PembayaranHonor::STATUS_DISETUJUI,
            'sudah_dijurnal' => $jurnalSettlement !== null,
            'jurnal_nomor' => $jurnalSettlement,
            // Akuntansi dianggap lengkap hanya kalau jurnal settlement-nya
            // sudah ter-commit. Request yang disetujui tanpa jurnal berarti
            // akuntansi belum lengkap, dan harus dilaporkan begitu.
            'akuntansi_lengkap' => $jurnalSettlement !== null,
        ];
    }

    private function presentPayment(PembayaranHonor $p, bool $withDetails = false, ?array $paymentState = null): array
    {
        $totalHeader = round((float) $p->total_nominal, 2);
        $totalDetail = round((float) $p->details->sum('nominal_dibayar'), 2);

        $base = [
            'id' => $p->id,
            'nomor_pembayaran' => $p->nomor_pembayaran,
            'tanggal_pembayaran' => $p->tanggal_pembayaran?->toDateString(),
            'metode' => $p->metode,
            'bank_pengirim' => $p->bank_pengirim,
            'nomor_rekening_tujuan' => $p->nomor_rekening_tujuan,
            'atas_nama' => $p->atas_nama,
            'total_nominal' => $totalHeader,
            'total_detail' => $totalDetail,
            // Validasi total header vs jumlah line item. null untuk pembayaran
            // yang dibatalkan karena line item-nya sudah dihapus saat pembatalan.
            'konsisten' => $p->status === PembayaranHonor::STATUS_DIBATALKAN
                ? null
                : abs($totalDetail - $totalHeader) < 0.01,
            'status' => $p->status,
            'dibuat_oleh' => $p->pembuat?->nama ?? $p->dibuat_oleh,
            'dibuat_pada' => $p->created_at?->toIso8601String(),
            'disetujui_oleh' => $p->penyetuju?->nama ?? $p->disetujui_oleh,
            'tanggal_disetujui' => $p->tanggal_disetujui?->toIso8601String(),
            'dibatalkan_oleh' => $p->pembatal?->nama ?? $p->dibatalkan_oleh,
            'tanggal_dibatalkan' => $p->tanggal_dibatalkan?->toIso8601String(),
            'alasan_batal' => $p->alasan_batal,
            'catatan' => $p->catatan,
            'path_bukti_transfer' => $p->path_bukti_transfer,
            'url_bukti_transfer' => $p->path_bukti_transfer
                ? (new AttachmentService)->signedUrl($p->path_bukti_transfer, 1440)
                : null,
            'jumlah_line_item' => $p->details->count(),
        ];

        $base = array_merge($base, $paymentState ?? $this->paymentState($p));

        if ($withDetails) {
            $base['details'] = $p->details->map(function (PembayaranHonorDetail $d) {
                $e = $d->ledgerEntry;

                return [
                    'id' => $d->id,
                    'ledger_entry_id' => $d->ledger_entry_id,
                    'nominal_dibayar' => (float) $d->nominal_dibayar,
                    'nominal_bruto' => (float) ($e->nominal_bruto ?? 0),
                    'dpp' => round((float) ($e->nominal_bruto ?? 0) * 0.5, 2),
                    'potongan_ppn' => 0.0,
                    'potongan_pph' => (float) ($e->potongan_pph ?? 0),
                    'penerima' => $e?->penerima ? [
                        'nama' => $e->penerima->nama,
                        'nomor_induk_surveior' => $e->penerima->nomor_induk_surveior,
                        'peran' => $e->penerima->peran,
                    ] : ($e && ($e->detail['penerima_nama'] ?? null) && $this->hasAccountRecipient($e) ? [
                        'nama' => $e->detail['penerima_nama'],
                        'nomor_induk_surveior' => null,
                        'peran' => $this->peranFromTipe($e->tipe),
                    ] : null),
                    'siklus_faskes_nama' => $e?->siklus?->faskes?->nama,
                    'tanggal_honor' => $e?->created_at?->toDateString(),
                ];
            })->values();
        }

        return $base;
    }
}
