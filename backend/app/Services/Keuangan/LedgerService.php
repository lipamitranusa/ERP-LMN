<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditBlockedException;
use App\Models\AuditTrail;
use App\Models\Invoice;
use App\Models\KonfigurasiPenugasan;
use App\Models\LaporanVerifikasi;
use App\Models\LedgerEntry;
use App\Models\MasterBiayaTenagaAhli;
use App\Models\NotifikasiTagihan;
use App\Models\Penugasan;
use App\Models\Pks;
use App\Services\LembagaResolver;
use App\Services\Payment\InvoicePaidCalculator;
use App\Services\Rekomendasi\DefaultReksaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LedgerService — pintu masuk utama pencatatan Ledger Entry untuk
 * seluruh modul Keuangan.
 *
 * Mengacu pada PRD v2.3/v2.4 Bab 5.5 (FR-5.1 s/d FR-5.6):
 *   - FR-5.1: pencatatan otomatis pemasukan dari pembayaran Faskes.
 *   - FR-5.2: tagihan internal (AP) honor Surveior saat laporan dikirim.
 *   - FR-5.3: tagihan internal (AP) honor Verifikator saat tombol Final.
 *   - FR-5.4: sumber data untuk dasbor rekonsiliasi Direktur.
 *   - FR-5.5: penyesuaian saat PKS direvisi/dibatalkan setelah Invoice
 *             terbit — Invoice lama ditandai superseded, Ledger Entry
 *             penyesuaian dibuat.
 *   - FR-5.6: perhitungan otomatis PPN + PPh Pasal 21 (kedua berlaku
 *             BERSAMAAN, bukan salah satu).
 *
 * Invariant AC-7: nominal_neto = bruto - PPN - PPh (lihat HonorCalculator).
 * Invariant AC-6: seluruh perubahan keuangan tercatat di audit trail
 *                  (NFR-2, append-only, tidak ada update/delete).
 */
class LedgerService
{
    /**
     * Tarif bruto honor Surveior per penugasan, dalam rupiah.
     * Diambil dari KonfigurasiPenugasan (master) jika ada, fallback ke default.
     * Default mengikuti praktik umum LIPA MITRA NUSA.
     */
    public const HONOR_SURVEIOR_DEFAULT = 2_500_000.0;

    public const HONOR_VERIFIKATOR_DEFAULT = 1_500_000.0;

    public function __construct(
        private HonorCalculator $honorCalc,
        private DefaultReksaService $reksa,
        private AccrualJournalService $accrual,
        private CustomerCreditCancellationService $customerCredit,
        private CustomerCreditLockService $creditLock,
    ) {}

    // ─────────────────────────────────────────────────────────────────────
    // FR-5.1: Pemasukan dari pembayaran Faskes
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Catat Ledger Entry pemasukan saat Invoice lunas (atau refund).
     *
     * Dipanggil dari {@see InvoicePaidCalculator}
     * ketika status Invoice berubah ke LUNAS. Idempotent: jika sudah ada
     * entry piutang_lunas untuk invoice ini, tidak membuat duplikat.
     */
    public function catatPiutangLunas(Invoice $invoice): ?LedgerEntry
    {
        if ($invoice->status !== Invoice::STATUS_LUNAS) {
            return null;
        }

        // Idempotent guard: satu invoice hanya punya satu entry piutang_lunas
        $existing = LedgerEntry::where('invoice_id', $invoice->id)
            ->where('tipe', LedgerEntry::TIPE_PIUTANG_LUNAS)
            ->first();
        if ($existing) {
            return $existing;
        }

        $amount = (float) $invoice->totalDiterima();
        if ($amount <= 0) {
            return null;
        }

        $entry = DB::transaction(function () use ($invoice, $amount) {
            $entry = LedgerEntry::create([
                'id' => (string) Str::uuid(),
                'siklus_id' => $invoice->siklus_id,
                'invoice_id' => $invoice->id,
                'konfigurasi_pajak_id' => null,
                'tipe' => LedgerEntry::TIPE_PIUTANG_LUNAS,
                'status_pembayaran' => LedgerEntry::STATUS_LUNAS,
                'nominal_bruto' => $amount,
                'potongan_ppn' => 0,
                'potongan_pph' => 0,
                'nominal_neto' => $amount,
                'created_at' => now(),
            ]);

            AuditTrail::create([
                'id' => (string) Str::uuid(),
                'aktor_id' => null,
                'aksi' => 'ledger.entry.piutang_lunas',
                'target_type' => 'LedgerEntry',
                'target_id' => $entry->id,
                'lembaga_id' => app(LembagaResolver::class)->resolve(
                    app(LembagaResolver::class)->fromInvoice($invoice->id)
                ),
                'data_sebelum' => null,
                'data_sesudah' => [
                    'tipe' => $entry->tipe,
                    'invoice_id' => $invoice->id,
                    'nominal_bruto' => $amount,
                ],
                'ip_address' => null,
                'user_agent' => 'system:InvoicePaidCalculator',
            ]);

            return $entry;
        });

        Log::info('ledger.entry.piutang_lunas', [
            'entry_id' => $entry->id,
            'invoice_id' => $invoice->id,
            'amount' => $amount,
        ]);

        return $entry;
    }

    // ─────────────────────────────────────────────────────────────────────
    // FR-5.2: Honor Surveior — saat laporan dikirim (selesai)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Catat tagihan internal (AP) honor Surveior ketika laporan survei
     * dikirim (Penugasan.status → selesai). Dipanggil dari hook Penugasan
     * Controller::selesai.
     *
     * Idempotent per penugasan: hanya satu entry honor_surveior per
     * Penugasan.
     *
     * @return LedgerEntry|null Entry yang dibuat/dikembalikan; null jika
     *                          bukan penugasan survei atau sudah pernah.
     */
    public function catatHonorSurveior(Penugasan $penugasan, ?float $nominalBruto = null): ?LedgerEntry
    {
        if ($penugasan->jenis !== Penugasan::JENIS_SURVEI) {
            return null;
        }

        // Idempotent: satu penugasan hanya boleh satu entry honor
        $existing = $this->findExistingHonor($penugasan, LedgerEntry::TIPE_AP_HONOR_SURVEIOR);
        if ($existing) {
            return $existing;
        }

        $resolved = $this->resolveHonorBruto($penugasan, 'surveior');
        $bruto = $nominalBruto ?? $resolved;

        return $this->createHonorEntry(
            penugasan: $penugasan,
            tipe: LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
            bruto: $bruto,
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // FR-5.3: Honor Verifikator — saat tombol Final
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Catat tagihan internal (AP) honor Verifikator saat tombol Final
     * pada workspace verifikasi diklik. Dipanggil dari hook
     * VerifikasiWorkspaceController::finalize.
     */
    public function catatHonorVerifikator(LaporanVerifikasi $lv, ?float $nominalBruto = null): ?LedgerEntry
    {
        $penugasan = $lv->verifikasiPenugasan;
        if (! $penugasan || $penugasan->jenis !== Penugasan::JENIS_VERIFIKASI) {
            return null;
        }

        return $this->catatHonorVerifikatorByPenugasan($penugasan, $nominalBruto, $lv);
    }

    /**
     * Varian yang menerima Penugasan langsung (untuk jalur non-final,
     * misalnya Selesai dari PenugasanController jika dipakai verifikator).
     */
    public function catatHonorVerifikatorByPenugasan(
        Penugasan $penugasan,
        ?float $nominalBruto = null,
        ?LaporanVerifikasi $laporanVerifikasi = null,
    ): ?LedgerEntry {
        if ($penugasan->jenis !== Penugasan::JENIS_VERIFIKASI) {
            return null;
        }

        $existing = $this->findExistingHonor($penugasan, LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR);
        if ($existing) {
            return $existing;
        }

        $resolved = $this->resolveHonorBruto($penugasan, 'verifikator');
        $bruto = $nominalBruto ?? $resolved;

        return $this->createHonorEntry(
            penugasan: $penugasan,
            tipe: LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
            bruto: $bruto,
            laporanVerifikasi: $laporanVerifikasi,
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Rekomendator: Honor Rekomendator saat rekomendasi disetujui
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Catat AP honor Rekomendator. Hanya dipanggil dari
     * LedgerService::triggerHonorSetelahRekomendasi setelah rekomendator
     * menyetujui laporan verifikasi.
     */
    public function catatHonorRekomendator(
        Penugasan $penugasan,
        ?float $nominalBruto = null,
        ?LaporanVerifikasi $laporanVerifikasi = null,
    ): ?LedgerEntry {
        if ($penugasan->jenis !== Penugasan::JENIS_REKOMENDASI) {
            return null;
        }

        $existing = $this->findExistingHonor($penugasan, LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR);
        if ($existing) {
            return $existing;
        }

        $resolved = $this->resolveHonorBruto($penugasan, 'rekomendator');
        $bruto = $nominalBruto ?? $resolved;

        return $this->createHonorEntry(
            penugasan: $penugasan,
            tipe: LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
            bruto: $bruto,
            laporanVerifikasi: $laporanVerifikasi,
        );
    }

    /**
     * Trigger pencatatan 3 AP honor sekaligus (surveior + verifikator +
     * rekomendator) setelah rekomendator menyetujui laporan verifikasi.
     *
     * Untuk rekomendator: gunakan default rekomendator user dari
     * konfigurasi_penugasan (`default_rekomendator_user_id`). Tidak butuh
     * baris penugasan rekomendator — entry AP cukup pakai siklus_id dan
     * tenaga_ahli_id dari default user.
     *
     * @return array{entries: array<string, LedgerEntry|null>, notifikasi: NotifikasiTagihan|null}
     */
    public function triggerHonorSetelahRekomendasi(LaporanVerifikasi $lv): array
    {
        // Relasi dimuat di sini karena lazy loading dimatikan — HonorCalculator
        // dan lookup tarif master butuh siklus → faskes → jenis faskes.
        $lv->loadMissing([
            'laporan.penugasan.siklus.faskes.jenisFaskes',
            'verifikasiPenugasan.siklus.faskes.jenisFaskes',
        ]);

        $siklus = $lv->laporan?->penugasan?->siklus ?? $lv->verifikasiPenugasan?->siklus;
        $verifikasiPenugasan = $lv->verifikasiPenugasan;
        $surveiPenugasans = Penugasan::where('siklus_id', $verifikasiPenugasan->siklus_id)
            ->where('jenis', Penugasan::JENIS_SURVEI)
            ->where('status', Penugasan::STATUS_SELESAI)
            ->with(['siklus.faskes.jenisFaskes'])
            ->get();

        $entries = [];
        try {
            foreach ($surveiPenugasans as $idx => $sp) {
                $entries["surveior_{$idx}"] = $this->catatHonorSurveior($sp);
            }
            if ($verifikasiPenugasan) {
                $entries['verifikator'] = $this->catatHonorVerifikator($lv);
            }
            $entries['rekomendator'] = $this->catatHonorRekomendatorOtomatis($lv);
        } catch (\Throwable $e) {
            \Log::error('ledger.entry.rekomendasi.failed', [
                'laporan_verifikasi_id' => $lv->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        // Notifikasi tunggal ke Keuangan.
        $notifikasi = null;
        if ($siklus && $verifikasiPenugasan) {
            // Reksa diambil dari lembaga siklus, bukan session — honor
            // reksa harus milik lembaga yang menjalankan akreditasi.
            $reksaAkun = $this->reksa->userFor($siklus->lembaga_id);
            $rekomendatorTa = $reksaAkun?->tenagaAhliTanpaScope();

            $notifikasi = NotifikasiTagihan::create([
                'id' => (string) Str::uuid(),
                'siklus_id' => $siklus->id,
                'penugasan_id' => $verifikasiPenugasan->id,
                'jenis' => NotifikasiTagihan::JENIS_HONOR_VERIFIKATOR,
                'status' => NotifikasiTagihan::STATUS_MENUNGGU,
                'dibuat_pada' => now(),
                'detail' => [
                    'rekomendator_id' => $rekomendatorTa?->id,
                    'rekomendator_nama' => $rekomendatorTa?->nama,
                    'siklus_id' => $siklus->id,
                    'jumlah_ta' => count(array_filter($entries)),
                    'disetujui_pada' => $lv->direkomendasikan_at?->toIso8601String(),
                ],
            ]);
        }

        return [
            'entries' => $entries,
            'notifikasi' => $notifikasi,
        ];
    }

    /**
     * Buat AP entry rekomendator tanpa baris penugasan. Menggunakan
     * default rekomendator user dari konfigurasi.
     *
     * Rekomendator belum tentu punya relasi tenaga_ahli (akun murni
     * rekomendator). Dalam kasus itu entry tetap dicatat dengan penerima
     * kosong dan identitas akun disimpan di detail — honor tetap masuk
     * daftar AP, tinggal dilengkapi saat akun rekomendator ditautkan ke
     * tenaga ahli.
     */
    private function catatHonorRekomendatorOtomatis(LaporanVerifikasi $lv): ?LedgerEntry
    {
        $siklus = $lv->verifikasiPenugasan?->siklus ?? $lv->laporan?->penugasan?->siklus;
        if (! $siklus) {
            return null;
        }

        // Reksa default milik lembaga siklus ini — reksa lembaga lain
        // tidak boleh dipakai, honor-nya akan masuk ke AP yang salah.
        $akun = $this->reksa->userFor($siklus->lembaga_id);
        if (! $akun) {
            \Log::warning('rekomendator.default.not_set', [
                'laporan_verifikasi_id' => $lv->id,
                'siklus_id' => $siklus->id,
                'lembaga_id' => $siklus->lembaga_id,
            ]);

            return null;
        }
        $ta = $akun->tenagaAhliTanpaScope();

        // Idempotent: cek apakah sudah pernah ada entry rekomendator untuk siklus ini + penerima ini
        $existing = LedgerEntry::where('siklus_id', $siklus->id)
            ->where('tipe', LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR)
            ->when(
                $ta,
                fn ($q) => $q->where('penerima_tenaga_ahli_id', $ta->id),
                fn ($q) => $q->whereNull('penerima_tenaga_ahli_id')
                    ->where('detail->akun_pengguna_id', $akun->id),
            )
            ->first();
        if ($existing) {
            return $existing;
        }

        // Lookup bruto dari master biaya
        $tipeFaskes = $siklus->faskes?->jenisFaskes?->kode;
        $master = $tipeFaskes
            ? MasterBiayaTenagaAhli::resolveBruto('rekomendator', $tipeFaskes)
            : null;
        $bruto = (float) ($master?->tarif_dasar ?? self::HONOR_SURVEIOR_DEFAULT);

        if (! $ta) {
            \Log::warning('rekomendator.tanpa_tenaga_ahli', [
                'laporan_verifikasi_id' => $lv->id,
                'akun_pengguna_id' => $akun->id,
            ]);
        }

        return $this->createHonorEntry(
            penugasan: $lv->verifikasiPenugasan, // untuk siklus_id + tanggal acuan
            tipe: LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
            bruto: $bruto,
            laporanVerifikasi: $lv,
            overrideTenagaAhliId: $ta?->id,
            overridePenerimaKosong: ! $ta,
            detailTambahan: [
                'akun_pengguna_id' => $akun->id,
                'penerima_nama' => $akun->nama,
                // Snapshot data transfer — dipakai AP Honor saat reksa tidak
                // tertaut ke tenaga_ahli (rekening hanya ada di tenaga_ahli).
                'no_rekening' => $ta?->no_rekening,
                'nama_bank' => $ta?->nama_bank,
                'atas_nama_rekening' => $ta?->atas_nama_rekening,
            ],
        );
    }

    /**
     * Cek apakah entry honor sudah pernah dibuat untuk penugasan ini.
     * Pencarian dilakukan via JSON detail->penugasan_id (MySQL JSON path
     * supported di Laravel 13).
     */
    private function findExistingHonor(Penugasan $penugasan, string $tipe): ?LedgerEntry
    {
        $penugasanId = $penugasan->id;
        $tenagaAhliId = $penugasan->tenaga_ahli_id;

        return LedgerEntry::where('siklus_id', $penugasan->siklus_id)
            ->where('tipe', $tipe)
            ->where(function ($q) use ($penugasanId, $tenagaAhliId) {
                $q->whereJsonContains('detail->penugasan_id', $penugasanId)
                    ->orWhere('penerima_tenaga_ahli_id', $tenagaAhliId);
            })
            ->orderBy('created_at')
            ->first();
    }

    // ─────────────────────────────────────────────────────────────────────
    // FR-5.5: Penyesuaian PKS direvisi / dibatalkan setelah Invoice terbit
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Tandai Invoice lama sebagai superseded dan catat Ledger Entry
     * penyesuaian. Dipanggil saat PKS direvisi/dibatalkan setelah
     * Invoice terbit.
     *
     * Penyesuaian:
     *   - Invoice lama.status = 'superseded'
     *   - Catat Ledger Entry tipe 'penyesuaian_pks' dengan nominal = -tagihan_lama
     *     agar rekonsiliasi tidak dobel hitung
     *   - Audit trail
     *
     * `$klasifikasi` menyatakan jenis revisi (ADR-19). Tanpa klasifikasi
     * (`null`) perlakuan yang berlaku adalah pembatalan ekonomi — sama
     * seperti sebelum klasifikasi ini ada, sehingga tidak ada perubahan
     * diam-diam pada semantik operasi.
     *
     * Klasifikasi yang **tidak** boleh sampai ke sini:
     *   - `monetari` — koreksi selisih nominal belum diputuskan akuntan
     *     (ADR-19, skenario E4). Jalur itu diblokir, bukan dikira-kira.
     *   - `administratif` — revisi administratif tidak mengubah invoice
     *     dan tidak membuat jurnal sama sekali; pemanggilnya harus
     *     menjalanankan jalur revisi dokumen, bukan jalur ini.
     *
     * @throws CustomerCreditBlockedException
     */
    public function tandaiInvoiceSuperseded(
        Invoice $invoice,
        string $alasan,
        ?string $pksRevisiId = null,
        ?string $klasifikasi = null,
    ): array {
        $this->assertKlasifikasiRevisiBolehDijalankan($klasifikasi);

        $previousStatus = $invoice->status;
        $tagihan = (float) $invoice->total_tagihan;

        return DB::transaction(function () use ($invoice, $alasan, $pksRevisiId, $previousStatus, $tagihan) {
            // Urutan kunci global: header pelanggan → invoice → reservasi.
            //
            // Jalur settlement dan alokasi memakai urutan itu. Jalur
            // pembatalan ini membalik pengakuan piutang lalu menghitung
            // sisa piutang untuk dikreditkan kembali ke pelanggan — dua
            // langkah yang harus melihat keadaan yang sama. Kalau invoice
            // tidak dikunci, settlement yang jalan bersamaan bisa mengubah
            // piutang di tengah penghitungan dan kewajiban pelanggan
            // menjadi lebih besar dari kas yang benar-benar diterima.
            $siklus = $invoice->relationLoaded('siklus')
                ? $invoice->siklus
                : $invoice->siklus()->first();

            $lembagaId = (string) ($siklus?->lembaga_id ?? '');
            $faskesId = (string) ($siklus?->faskes_id ?? '');

            if ($lembagaId !== '') {
                $this->creditLock->kunciPelanggan($lembagaId, $faskesId);
            }

            Invoice::withoutGlobalScope('lembaga')
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->first();

            // Entri penyesuaian hanya boleh ada satu per invoice. Supersede
            // berulang tidak boleh menambah adjustment kedua — kalau tidak,
            // subledger piutang menghitung pengurangan piutang dua kali.
            $penyesuaianLama = LedgerEntry::withoutGlobalScope('lembaga')
                ->where('invoice_id', $invoice->id)
                ->where('tipe', LedgerEntry::TIPE_PENYESUAIAN_PKS)
                ->first();

            if ($penyesuaianLama) {
                Log::info('ledger.entry.penyesuaian_pks_sudah_ada', [
                    'invoice_id' => $invoice->id,
                    'entry_id' => $penyesuaianLama->id,
                ]);

                return [
                    'invoice' => $invoice->fresh(),
                    'adjustment_entry' => $penyesuaianLama,
                    'customer_credit_mutation' => $this->customerCredit->cariMutasiUntukInvoice(
                        (string) $this->lembagaIdOfInvoice($invoice),
                        (string) $invoice->id,
                    ),
                ];
            }

            $invoice->status = Invoice::STATUS_SUPERSEDED;
            $invoice->save();

            // Jurnal akrual pendapatan dibalik supaya pendapatan yang sudah
            // recognized tidak tetap tampil di laba rugi. Kegagalan tidak
            // boleh ditelan: kalau dibalik diam-diam, invoice tetap
            // ditandai superseded sementara pembalikannya tidak pernah
            // terbit — transaksi terlihat sukses padahal buku besarnya
            // salah.
            $pembalik = $this->accrual->reversePendapatanInvoice($invoice);

            // Nominal penyesuaian mengikuti nominal yang benar-benar
            // dibalik, bukan tagihan invoice. Kalau tagihan berubah setelah
            // pengakuan, entri penyesuaian dan jurnal pembalik harus tetap
            // berada pada nominal yang sama — kalau tidak, buku besar dan
            // subledger piutang berbeda.
            $nominalPembalikan = $pembalik
                ? round((float) $pembalik->total_debit, 2)
                : $tagihan;

            // Catat Ledger Entry penyesuaian — tipe khusus dengan nilai
            // negatif untuk menandai reversal piutang
            $adjustment = LedgerEntry::create([
                'id' => (string) Str::uuid(),
                'siklus_id' => $invoice->siklus_id,
                'invoice_id' => $invoice->id,
                'konfigurasi_pajak_id' => null,
                'tipe' => LedgerEntry::TIPE_PENYESUAIAN_PKS,
                'nominal_bruto' => $nominalPembalikan,
                'potongan_ppn' => 0,
                'potongan_pph' => 0,
                'nominal_neto' => -$nominalPembalikan, // tanda negatif = reversal
                'created_at' => now(),
            ]);

            // Reklasifikasi sisa piutang menjadi kewajiban kredit pelanggan.
            //
            // Setelah pembalikan, piutang invoice ini bernilai negatif sebesar
            // kas yang benar-benar masuk. Dana itu dikembalikan ke pelanggan
            // sebagai kredit — dipindahkan ke akun kewajiban, bukan dipotong
            // paksa dari piutang (ACC-04).
            //
            // Dilakukan setelah jurnal pembalik terbit supaya saldo piutang
            // yang dihitung benar-benar berasal dari buku besar. Bila tidak
            // ada dana pelanggan yang layak (invoice belum dibayar),
            // layanan ini tidak membuat apa-apa.
            $mutasiKredit = $this->customerCredit->reclassifyEligibleFunds($invoice);

            AuditTrail::create([
                'id' => (string) Str::uuid(),
                'aktor_id' => null,
                'aksi' => 'pks.revisi.superseded_invoice',
                'target_type' => 'Invoice',
                'target_id' => $invoice->id,
                'lembaga_id' => app(LembagaResolver::class)->resolve(
                    app(LembagaResolver::class)->fromInvoice($invoice->id)
                ),
                'data_sebelum' => ['status' => $previousStatus],
                'data_sesudah' => [
                    'status' => Invoice::STATUS_SUPERSEDED,
                    'alasan' => $alasan,
                    'pks_revisi_id' => $pksRevisiId,
                    'ledger_entry_id' => $adjustment->id,
                ],
                'ip_address' => null,
                'user_agent' => 'system:LedgerService',
            ]);

            Log::info('ledger.entry.penyesuaian_pks', [
                'invoice_id' => $invoice->id,
                'entry_id' => $adjustment->id,
                'tagihan' => $nominalPembalikan,
                'alasan' => $alasan,
            ]);

            return [
                'invoice' => $invoice->fresh(),
                'adjustment_entry' => $adjustment,
                'customer_credit_mutation' => $mutasiKredit,
            ];
        });
    }

    /**
     * Tenant dari invoice — dipakai untuk pencarian scoped yang tidak boleh
     * bergantung pada session.
     */
    private function lembagaIdOfInvoice(Invoice $invoice): ?string
    {
        $siklus = $invoice->relationLoaded('siklus') ? $invoice->siklus : $invoice->siklus()->first();

        return $siklus?->lembaga_id;
    }

    /**
     * Hanya pembatalan ekonomi yang boleh sampai ke jalur pembatalan
     * invoice. Koreksi moneter dan revisi administratif punya jalur dan
     * bukti sendiri; keduanya tidak boleh dilayani diam-diam lewat jalur
     * pembatalan.
     *
     * @throws CustomerCreditBlockedException
     */
    private function assertKlasifikasiRevisiBolehDijalankan(?string $klasifikasi): void
    {
        if ($klasifikasi === null || $klasifikasi === InvoiceRevisionClassification::EKONOMI) {
            return;
        }

        if ($klasifikasi === InvoiceRevisionClassification::MONETARI) {
            throw new CustomerCreditBlockedException(
                InvoiceRevisionClassification::PESAN_MONETARI_DIBLOKIR
            );
        }

        if ($klasifikasi === InvoiceRevisionClassification::ADMINISTRATIF) {
            throw new CustomerCreditBlockedException(
                'Revisi administratif tidak mengubah kewajiban ekonomi pelanggan: invoice tetap aktif '
                .'dan tidak ada jurnal yang dibuat. Jalur pembatalan invoice tidak dapat dipakai untuk '
                .'revisi administratif.'
            );
        }

        throw new CustomerCreditBlockedException(sprintf(
            'Klasifikasi revisi "%s" tidak dikenal.',
            $klasifikasi,
        ));
    }

    // ─────────────────────────────────────────────────────────────────────
    // FR-5.6 + AC-7: hitung PPN + PPh Pasal 21 (BERSAMAAN)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Hitung potongan pajak & buat Ledger Entry honor.
     * Memanggil HonorCalculator untuk AC-7 invariant.
     */
    private function createHonorEntry(
        Penugasan $penugasan,
        string $tipe,
        float $bruto,
        ?LaporanVerifikasi $laporanVerifikasi = null,
        ?string $overrideTenagaAhliId = null,
        bool $overridePenerimaKosong = false,
        array $detailTambahan = [],
    ): LedgerEntry {
        $hitung = $this->honorCalc->hitungHonor(
            nominalBruto: $bruto,
            tanggal: $penugasan->updated_at ?? now(),
        );

        // Pilih konfigurasi_pajak_id yang digunakan (snapshot PPN row)
        $ppnId = $hitung['pajak']['ppn']['id'] ?? null;
        $pphId = $hitung['pajak']['pph']['id'] ?? null;
        // Schema hanya mengizinkan satu FK; pilih PPN sebagai referensi
        // (informasi PPh tetap disimpan dalam audit trail + notifikasi).
        $konfigurasiPajakId = $ppnId ?? $pphId;

        $penerimaTaId = $overridePenerimaKosong
            ? null
            : ($overrideTenagaAhliId ?? $penugasan->tenaga_ahli_id);

        $entry = DB::transaction(function () use ($penugasan, $tipe, $hitung, $konfigurasiPajakId, $laporanVerifikasi, $penerimaTaId, $detailTambahan) {
            $entry = LedgerEntry::create([
                'id' => (string) Str::uuid(),
                'siklus_id' => $penugasan->siklus_id,
                'invoice_id' => null,
                'penerima_tenaga_ahli_id' => $penerimaTaId,
                'konfigurasi_pajak_id' => $konfigurasiPajakId,
                'tipe' => $tipe,
                'nominal_bruto' => $hitung['bruto'],
                'potongan_ppn' => $hitung['potongan_ppn'],
                'potongan_pph' => $hitung['potongan_pph'],
                'nominal_neto' => $hitung['nominal_neto'],
                'detail' => array_merge([
                    'penugasan_id' => $penugasan->id,
                    'tenaga_ahli_id' => $penerimaTaId,
                    'laporan_verifikasi_id' => $laporanVerifikasi?->id,
                    'tarif_snapshot' => $hitung['pajak'],
                ], $detailTambahan),
                'created_at' => now(),
            ]);

            // Catat snapshot tarif PPN+PPh yang dipakai di audit trail
            // (AC-7: tidak ada selisih yang tidak tercatat).
            AuditTrail::create([
                'id' => (string) Str::uuid(),
                'aktor_id' => null,
                'aksi' => 'ledger.entry.honor_created',
                'target_type' => 'LedgerEntry',
                'target_id' => $entry->id,
                'lembaga_id' => app(LembagaResolver::class)->resolve(
                    app(LembagaResolver::class)->fromSiklus($penugasan->siklus_id)
                ),
                'data_sebelum' => null,
                'data_sesudah' => [
                    'tipe' => $tipe,
                    'siklus_id' => $penugasan->siklus_id,
                    'penugasan_id' => $penugasan->id,
                    'tenaga_ahli_id' => $penerimaTaId,
                    'nominal_bruto' => $hitung['bruto'],
                    'potongan_ppn' => $hitung['potongan_ppn'],
                    'potongan_pph' => $hitung['potongan_pph'],
                    'nominal_neto' => $hitung['nominal_neto'],
                    'tarif_snapshot' => $hitung['pajak'],
                ],
                'ip_address' => null,
                'user_agent' => 'system:LedgerService',
            ]);

            // Trigger NotifikasiTagihan ke Keuangan untuk honor Surveior.
            // Untuk honor Verifikator, NotifikasiTagihan sudah dibuat
            // oleh VerifikasiWorkspaceController::finalize (dengan detail
            // yang lebih lengkap, termasuk `verifikator_id`) — kita tidak
            // duplikasi di sini untuk menghindari inkonsistensi field
            // dan agar test AC-4 yang mengecek field `verifikator_id` lulus.
            if ($tipe === LedgerEntry::TIPE_AP_HONOR_SURVEIOR) {
                NotifikasiTagihan::create([
                    'id' => (string) Str::uuid(),
                    'siklus_id' => $penugasan->siklus_id,
                    'penugasan_id' => $penugasan->id,
                    'jenis' => NotifikasiTagihan::JENIS_HONOR_SURVEIOR,
                    'status' => NotifikasiTagihan::STATUS_MENUNGGU,
                    'dibuat_pada' => now(),
                    'detail' => [
                        'ledger_entry_id' => $entry->id,
                        'tenaga_ahli_id' => $penugasan->tenaga_ahli_id,
                        'nominal_bruto' => $hitung['bruto'],
                        'potongan_ppn' => $hitung['potongan_ppn'],
                        'potongan_pph' => $hitung['potongan_pph'],
                        'nominal_neto' => $hitung['nominal_neto'],
                        'tarif_snapshot' => $hitung['pajak'],
                    ],
                ]);
            }

            Log::info('ledger.entry.honor', [
                'entry_id' => $entry->id,
                'tipe' => $tipe,
                'penugasan_id' => $penugasan->id,
                'bruto' => $hitung['bruto'],
                'ppn' => $hitung['potongan_ppn'],
                'pph' => $hitung['potongan_pph'],
                'neto' => $hitung['nominal_neto'],
            ]);

            return $entry;
        });

        // Jurnal akrual beban honor (Dr Beban Honor / Cr Utang Honor + Cr
        // Utang PPh 21). Kegagalan jurnal tidak boleh membatalkan entry
        // ledger — jurnal susulan bisa dibuat lewat
        // `settlement:rebuild --scope=akrual`.
        try {
            $this->accrual->recordBebanHonor($entry);
        } catch (\Throwable $e) {
            Log::warning('akrual.beban_honor.failed', [
                'ledger_entry_id' => $entry->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $entry;
    }

    /**
     * Tentukan nominal bruto honor Surveior/Verifikator untuk satu
     * penugasan. Mengambil dari KonfigurasiPenugasan (master data) bila
     * ada, fallback ke default.
     */
    private function resolveHonorBruto(Penugasan $penugasan, string $peran): float
    {
        // 1. Coba lookup dari master biaya (peran × tipe_faskes)
        $tipeFaskes = $penugasan->siklus?->faskes?->jenisFaskes?->kode;
        if ($tipeFaskes) {
            $master = MasterBiayaTenagaAhli::resolveBruto($peran, $tipeFaskes);
            if ($master) {
                return (float) $master->tarif_dasar;
            }
        }

        // 2. Fallback ke konfigurasi penugasan lama
        $key = "honor_{$peran}_default";
        $value = KonfigurasiPenugasan::value($key);
        if ($value !== null && is_numeric($value)) {
            return (float) $value;
        }

        // 3. Fallback terakhir ke constant
        return match ($peran) {
            'surveior' => self::HONOR_SURVEIOR_DEFAULT,
            'verifikator' => self::HONOR_VERIFIKATOR_DEFAULT,
            default => 0.0,
        };
    }
}
