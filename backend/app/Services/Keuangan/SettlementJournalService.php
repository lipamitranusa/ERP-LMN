<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditCoaMappingException;
use App\Exceptions\JurnalKonteksLembagaException;
use App\Models\AuditTrail;
use App\Models\BuktiPembayaran;
use App\Models\Coa;
use App\Models\HutangPajak;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\KategoriJurnal;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\PembayaranHonor;
use App\Services\LembagaResolver;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SettlementJournalService — membuat Jurnal Umum otomatis saat
 * piutang (AR) atau hutang (AP) dilunasi, sesuai prinsip double-entry
 * akuntansi.
 *
 * Tiga titik settlement yang ditangani:
 *
 *   1. AR — BuktiPembayaran diterima
 *      Dr. Kas/Bank  (default_bank_coa)
 *      Cr. Piutang Usaha Survei (113/114 - sesuai jenis faskes)
 *
 *   2. AP Honor — PembayaranHonor disetujui
 *      Dr. Utang Honor (302/303/304 - sesuai peran honor)
 *      Cr. Kas/Bank  (default_bank_coa)
 *
 *   3. AP Pajak — HutangPajak ditandai dibayar (setor ke Ditjen Pajak)
 *      Dr. Utang PPh 21 (309)
 *      Cr. Kas/Bank   (default_bank_coa)
 *
 * Prinsip:
 *   - Idempotent: jurnal yang sama untuk ref_type + ref_id yang sama
 *     TIDAK dibuat dua kali (lihat existingJurnal()).
 *   - Atomic: dipanggil dari dalam DB::transaction() milik caller, sehingga
 *     jurnal ikut ter-rollback jika settlement gagal.
 *   - ref_type di-set pada JurnalUmum — ini membuat deleteJurnal() yang
 *     ada menolaknya (existing guard: "Jurnal berasal dari transaksi
 *     sistem. Tidak dapat dihapus."). Cocok dengan sifat immutable
 *     settlement journal.
 *   - Akun Kas/Bank ditentukan dari Lembaga.default_bank_coa_id; bila
 *     NULL, fallback ke COA kode '111' (Kas Bank Mandiri) → '112' (Kas Kecil).
 */
class SettlementJournalService
{
    // ─── Konstanta COA yang dipakai ──────────────────────────────────────
    // Master: Daftar Kode Akun LMN (QA/Daftar-Kode-Akun.xlsx).
    public const COA_PIUTANG_USAHA = '113';

    public const COA_UTANG_HONOR = '302';

    public const COA_UTANG_PPH21 = '309';

    public const COA_KAS = '112';

    public const COA_BANK_BCA = '111';

    /** Akun utang honor per peran honor. */
    public const COA_UTANG_HONOR_PERAN = [
        LedgerEntry::TIPE_AP_HONOR_SURVEIOR => '302',
        LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR => '303',
        LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR => '304',
    ];

    // ─── ref_type di JurnalUmum.ref_type (penanda settlement) ────────────
    public const REF_PIUTANG_SETTLEMENT = 'settlement_piutang';

    public const REF_AP_HONOR_SETTLEMENT = 'settlement_ap_honor';

    public const REF_AP_PAJAK_SETTLEMENT = 'settlement_ap_pajak';

    public const REF_AP_HONOR_REVERSAL = 'settlement_ap_honor_reversal';

    public function __construct(
        private PeriodeTutupService $periodeTutup,
        private JurnalNomorService $jurnalNomor,
        private OverpaymentService $overpayment,
        private ?JurnalRefService $jurnalRef = null,
        private ?TanggalTransaksiBankService $tanggalTransaksi = null,
        private ?CustomerCreditLockService $customerCreditLock = null,
        private ?CoaAkunResolver $coaResolver = null,
    ) {}

    /**
     * Resolver akun — opsional supaya instance yang dibuat tanpa constructor
     * (partial mock pada tes) tetap bisa dipakai.
     */
    private function resolver(): CoaAkunResolver
    {
        return $this->coaResolver ??= app(CoaAkunResolver::class);
    }

    /**
     * Layanan kunci header kredit pelanggan.
     *
     * Opsional supaya instance yang dibuat tanpa constructor (partial mock
     * pada tes) tetap bisa dipakai.
     */
    private function lock(): CustomerCreditLockService
    {
        return $this->customerCreditLock ??= app(CustomerCreditLockService::class);
    }

    /**
     * Layanan tanggal transaksi bank.
     *
     * Opsional supaya instance yang dibuat tanpa constructor (partial mock
     * pada tes) tetap bisa dipakai.
     */
    private function tanggalTransaksiBank(): TanggalTransaksiBankService
    {
        return $this->tanggalTransaksi ??= app(TanggalTransaksiBankService::class);
    }

    /**
     * Settlement 1 — AR (Piutang) lunas sebagian/penuh.
     *
     * Dipanggil saat Kas Masuk pada AR diposting — baik lewat tombol
     * "Buat Jurnal Bank Masuk" (SettlementJournalController::bankMasuk)
     * maupun rebuild jurnal settlement.
     *
     * Satu penerimaan kas = satu jurnal: Dr Kas/Bank, Cr Piutang Usaha.
     * Parsial maupun full, kas masuk dan piutang berkurang harus ter-record
     * di buku besar.
     *
     * ## Kelebihan bayar (ACC-12 / ADR-14)
     *
     * Kalau kas yang masuk **lebih besar** dari piutang yang tercatat,
     * kelebihan itu direklasifikasi menjadi kewajiban kredit pelanggan:
     *
     * ```
     *   Settlement    Dr Kas/Bank        120.000.000
     *                    Cr Piutang Usaha 120.000.000
     *   Reklasifikasi Dr Piutang Usaha   20.000.000
     *                    Cr Kewajiban Kredit Pelanggan 20.000.000
     * ```
     *
     * Kalau kewajiban itu tidak bisa direklasifikasi — akun kendali belum
     * dipetakan, atau pelanggannya belum dapat ditentukan — kas **tidak
     * diposting**. Piutang negatif lebih buruk daripada kas yang belum
     * tercatat: yang pertama merusak neraca tanpa ada liabilitas
     * penyeimbang, sedangkan yang kedua bisa dicari dan diulang.
     */
    public function recordArSettlement(
        BuktiPembayaran $bukti,
        ?string $bankCoaId = null,
        ?string $userId = null,
    ): ?JurnalUmum {
        $amount = (float) $bukti->nominal;
        if ($amount <= 0) {
            return null;
        }

        // Invoice + siklus di-eager-load eksplisit: method ini juga dipanggil
        // dari luar (rebuild, scheduler) tanpa relasi ter-load, dan lazy loading
        // dimatikan di environment non-produksi.
        $invoice = $bukti->relationLoaded('invoice')
            ? $bukti->invoice
            : $bukti->invoice()->with('siklus')->first();
        $lembagaId = $invoice?->siklus?->lembaga_id;

        $bankCoa = $this->resolveBankCoa($lembagaId, $bankCoaId);
        $piutangCoa = $this->resolver()->piutangSurvey(
            $this->resolver()->jenisFaskesDariInvoice($invoice),
            $lembagaId,
        ) ?? $this->getCoaByKode(self::COA_PIUTANG_USAHA, $lembagaId);
        if (! $bankCoa || ! $piutangCoa) {
            Log::warning('settlement.ar.skipped', [
                'bukti_id' => $bukti->id,
                'reason' => 'COA bank atau piutang tidak ditemukan',
                'bank_coa_id' => $bankCoa?->id,
                'piutang_coa_id' => $piutangCoa?->id,
            ]);

            return null;
        }

        // Tanggal akuntansi (ADR-15): tanggal transaksi bank yang
        // terverifikasi. Kalau belum ada, dipakai stempel verifikasi bukti —
        // sumbernya dicatat eksplisit supaya jejaknya jelas.
        $dasarTanggal = $this->tanggalTransaksiBank()->untukSettlement($bukti, $lembagaId);
        $tanggal = $dasarTanggal['tanggal'];
        $nominal = Desimal::dari((string) $bukti->nominal, 'nominal settlement');

        $faskesId = (string) ($invoice?->siklus?->faskes_id ?? '');

        // Settlement dan alokasi kredit pelanggan sama-sama mengurangi
        // piutang invoice, jadi keduanya harus mengunci baris yang sama.
        //
        // Urutan kunci global: header pelanggan → invoice → reservasi. Jalur
        // alokasi dan refund sudah memakai urutan itu. Kalau settlement
        // mengunci invoice lebih dulu lalu baru header (lewat reklasifikasi
        // kelebihan), dua jalur itu saling menyalip dan bisa saling
        // menunggu kunci — deadlock.
        return DB::transaction(function () use (
            $bukti, $amount, $bankCoa, $piutangCoa, $invoice, $lembagaId, $userId,
            $tanggal, $nominal, $faskesId, $dasarTanggal,
        ) {
            $this->lock()->kunciPelanggan((string) $lembagaId, $faskesId);

            // Kunci baris invoice. Pembacaan sisa piutang di bawah terjadi
            // setelah kunci ini diambil, jadi tidak ada snapshot basi
            // (REPEATABLE READ) yang dipakai untuk mengurangi piutang yang
            // sama dua kali.
            if ($invoice) {
                Invoice::withoutGlobalScope('lembaga')
                    ->whereKey($invoice->id)
                    ->lockForUpdate()
                    ->first();
            }

            // Kelebihan bayar dihitung terhadap piutang yang **tercatat di buku
            // besar** — bukan terhadap `invoice.total_tagihan`.
            $kelebihan = $invoice
                ? $this->overpayment->hitungKelebihan($invoice, $bukti, $nominal)
                : ['ada' => false, 'nominal' => Desimal::nol()];

            if ($kelebihan['ada']) {
                try {
                    $this->overpayment->assertSiapMencatat($invoice, (string) $lembagaId);
                } catch (CustomerCreditBlockedException|CustomerCreditCoaMappingException $e) {
                    Log::warning('settlement.ar.kelebihan_diblokir', [
                        'bukti_id' => $bukti->id,
                        'invoice_id' => $invoice->id,
                        'lembaga_id' => $lembagaId,
                        'kelebihan' => $kelebihan['nominal'],
                        'reason' => $e->getMessage(),
                    ]);

                    return null;
                }
            }

            $jurnal = $this->createBalancedJurnal(
                tanggal: $tanggal,
                kategoriJenis: KategoriJurnal::JENIS_BKM,
                keterangan: sprintf(
                    'Penerimaan kas dari Faskes — Invoice %s — Bukti #%s',
                    $invoice?->nomor_invoice ?? '—',
                    substr((string) $bukti->id, 0, 8),
                ),
                refType: self::REF_PIUTANG_SETTLEMENT,
                refId: $bukti->id,
                lembagaId: $lembagaId,
                userId: $userId,
                sumberTanggal: $dasarTanggal['sumber'],
                details: [
                    ['coa_id' => $bankCoa->id, 'debit' => $amount, 'kredit' => 0, 'keterangan' => 'Kas/Bank — '.$bankCoa->nama],
                    ['coa_id' => $piutangCoa->id, 'debit' => 0, 'kredit' => $amount, 'keterangan' => 'Piutang Usaha — Invoice '.($invoice?->nomor_invoice ?? '—')],
                ],
            );

            if ($jurnal && $kelebihan['ada'] && $invoice) {
                $this->overpayment->reclassify(
                    $invoice,
                    $bukti,
                    $kelebihan['nominal'],
                    Carbon::parse($jurnal->tanggal),
                    $userId,
                );
            }

            return $jurnal;
        }, 3);
    }

    /**
     * Buat jurnal Bank Masuk untuk seluruh penerimaan kas pada satu
     * Invoice AR yang belum punya jurnal settlement.
     *
     * Satu jurnal per bukti pembayaran — bukan satu jurnal per invoice.
     * Alasan akuntansi: satu penerimaan kas = satu mutasi rekening bank.
     * Menggabungkannya jadi satu jurnal per invoice menghapus jejak
     *rekonsiliasi bank per transaksi dan menyulitkan audit.
     *
     * jurnal yang sudah ada (ref_type + ref_id sama) DILEWATI — pemanggilan
     * berulang aman dan tidak menghasilkan dobel posted.
     *
     * @return array{created: array<int, JurnalUmum>, skipped: array<int, string>, errors: array<int, array>}
     */
    public function recordArBankMasuk(
        Invoice $invoice,
        ?string $bankCoaId = null,
        ?string $userId = null,
        ?string $buktiId = null,
        ?string $tanggalTransaksi = null,
    ): array {
        $created = [];
        $skipped = [];
        $errors = [];

        // Tanggal transaksi bank menempel pada satu bukti. Tanpa bukti yang
        // ditunjuk, tanggalnya tidak punya pemilik — pencatatan ditolak
        // daripada memakai tebakan.
        if ($tanggalTransaksi !== null && $buktiId === null) {
            return [
                'created' => [],
                'skipped' => [],
                'errors' => [[
                    'bukti_id' => null,
                    'error' => 'Tanggal transaksi bank hanya boleh diisi bersama bukti pembayaran yang ditunjuk.',
                ]],
            ];
        }

        $query = BuktiPembayaran::where('invoice_id', $invoice->id)
            ->where('status_verifikasi', BuktiPembayaran::STATUS_DITERIMA);

        if ($buktiId) {
            $query->where('id', $buktiId);
        }

        // Urutan bersifat deterministik: tanggal verifikasi, lalu id. Dua
        // bukti dengan tanggal yang sama tetap punya urutan yang sama —
        // pemrosesan yang tidak deterministik membuat perhitungan kelebihan
        // bayar menghasilkan nominal berbeda untuk bukti yang sama.
        $buktiList = $query->orderBy('tanggal_verifikasi')->orderBy('id')->get();

        $lembagaId = $invoice->siklus?->lembaga_id;

        foreach ($buktiList as $bukti) {
            if ($this->existingJurnal(self::REF_PIUTANG_SETTLEMENT, $bukti->id)) {
                $skipped[] = $bukti->id;

                continue;
            }

            try {
                if ($tanggalTransaksi !== null && $bukti->id === $buktiId && $lembagaId) {
                    // Tanggal transaksi bank dicatat lebih dulu: tanggal ini
                    // adalah fakta dari rekening koran, bukan bagian dari
                    // jurnal. Kalau jurnal gagal dibuat, buktinya tetap ada.
                    $this->tanggalTransaksiBank()->catat(
                        lembagaId: (string) $lembagaId,
                        aktorId: $userId,
                        targetType: TanggalTransaksiBankService::TARGET_BUKTI,
                        targetId: (string) $bukti->id,
                        tanggal: Carbon::parse($tanggalTransaksi),
                        sumber: TanggalTransaksiBankService::SUMBER_REKONSILIASI_BANK,
                        bukti: [
                            'nomor_referensi' => $bukti->nomor_referensi,
                            'dari_rekening' => $bukti->dari_rekening,
                        ],
                    );
                }

                $jurnal = $this->recordArSettlement($bukti, $bankCoaId, $userId);
                if ($jurnal) {
                    $created[] = $jurnal;
                } else {
                    $errors[] = [
                        'bukti_id' => $bukti->id,
                        'error' => 'Akun kas/bank atau piutang usaha belum tersedia. '
                            .'Set akun kas/bank default pada menu Pengaturan Settlement.',
                    ];
                }
            } catch (\Throwable $e) {
                $errors[] = ['bukti_id' => $bukti->id, 'error' => $e->getMessage()];
            }
        }

        return ['created' => $created, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * Settlement 2 — AP Honor dibayar (Surveior/Verifikator/Rekomendator).
     *
     * Dipanggil dari SettlementJournalController::bankKeluar() saat tim
     * Keuangan menekan tombol "Buat Jurnal Bank Keluar" pada pembayaran
     * honor yang sudah disetujui. Mencatat: Dr Utang Honor, Cr Bank.
     */
    public function recordApHonorSettlement(
        PembayaranHonor $pembayaran,
        ?string $bankCoaId = null,
        ?string $userId = null,
    ): ?JurnalUmum {
        $amount = (float) $pembayaran->total_nominal;
        if ($amount <= 0) {
            return null;
        }

        $lembagaId = $this->resolveLembagaIdFromPembayaran($pembayaran);
        $bankCoa = $this->resolveBankCoa($lembagaId, $bankCoaId);
        $barisUtang = $this->barisUtangHonor($pembayaran, $lembagaId, $amount);
        if (! $bankCoa || $barisUtang === []) {
            Log::warning('settlement.ap_honor.skipped', [
                'pembayaran_id' => $pembayaran->id,
                'reason' => 'COA bank atau utang honor tidak ditemukan',
            ]);

            return null;
        }

        return $this->createBalancedJurnal(
            tanggal: $pembayaran->tanggal_pembayaran ?? now(),
            kategoriJenis: KategoriJurnal::JENIS_BKK,
            keterangan: sprintf(
                'Pelunasan honor Surveior/Verifikator/Rekomendator — %s',
                $pembayaran->nomor_pembayaran,
            ),
            refType: self::REF_AP_HONOR_SETTLEMENT,
            refId: $pembayaran->id,
            lembagaId: $lembagaId,
            userId: $userId ?? $pembayaran->disetujui_oleh,
            details: [
                ...$barisUtang,
                ['coa_id' => $bankCoa->id, 'debit' => 0, 'kredit' => $amount, 'keterangan' => 'Kas/Bank — '.$bankCoa->nama],
            ],
        );
    }

    /**
     * Baris debit utang honor untuk satu pembayaran — **satu baris per peran**.
     *
     * Master memisahkan utang honor per peran (302-305). Pembayaran yang
     * menanggung satu peran menghasilkan satu baris; pembayaran yang
     * menanggung beberapa peran dipecah per peran supaya kewajiban yang
     * dilunasi tercatat pada akun yang benar.
     *
     * Bila nominal per peran tidak bisa dipertahankan — detail pembayaran
     * tidak ada, atau jumlah detail tidak sama dengan total pembayaran —
     * satu akun utang honor default dipakai dan selisihnya dicatat di log.
     * Jurnal yang gagal mencatat pelunasan lebih berbahaya daripada satu
     * baris dengan akun default.
     *
     * @return array<int, array{coa_id: string, debit: float, kredit: float, keterangan: string}>
     */
    private function barisUtangHonor(PembayaranHonor $pembayaran, ?string $lembagaId, float $amount): array
    {
        $bagi = $this->resolver()->bagiHonorPerPeran($pembayaran);

        if ($bagi === [] || abs(array_sum($bagi) - $amount) > 0.01) {
            Log::warning('settlement.ap_honor.peran_tidak_jelas', [
                'pembayaran_id' => $pembayaran->id,
                'reason' => 'Nominal per peran honor tidak dapat dipertahankan',
                'total_peran' => array_sum($bagi),
                'total_pembayaran' => $amount,
            ]);

            $coa = $this->getCoaByKode(self::COA_UTANG_HONOR, $lembagaId);

            return $coa ? [[
                'coa_id' => $coa->id,
                'debit' => $amount,
                'kredit' => 0,
                'keterangan' => $coa->nama.' — '.$pembayaran->nomor_pembayaran,
            ]] : [];
        }

        $baris = [];

        foreach ($bagi as $tipe => $nominal) {
            $coa = $this->resolver()->utangHonor((string) $tipe, $lembagaId)
                ?? $this->getCoaByKode(self::COA_UTANG_HONOR, $lembagaId);

            if (! $coa) {
                return [];
            }

            $baris[] = [
                'coa_id' => $coa->id,
                'debit' => (float) $nominal,
                'kredit' => 0,
                'keterangan' => $coa->nama.' — '.$pembayaran->nomor_pembayaran,
            ];
        }

        return $baris;
    }

    /**
     * Buat jurnal Bank Keluar untuk satu pembayaran AP honor yang sudah
     * disetujui (honor sudah dibayar).
     *
     * Pasangan dari recordArBankMasuk() untuk sisi AP: jurnal kas keluar
     * dibuat EKSPLISIT oleh tim Keuangan lewat tombol "Buat Jurnal Bank
     * Keluar", bukan otomatis saat pembayaran disetujui. Alasan akuntansi
     * simetris dengan AR — kredit bank hanya sah setelah pengeluaran kas
     * benar-benar terjadi dan dikonfirmasi terhadap mutasi rekening
     * (rekonsiliasi bank).
     *
     * Satu pembayaran honor = satu mutasi bank = satu jurnal.
     * Idempotent: ref_type + ref_id yang sama tidak menghasilkan jurnal
     * ganda, jadi tombol aman diklik berulang tanpa dobel posted.
     *
     * @return array{created: array<int, JurnalUmum>, skipped: array<int, string>, errors: array<int, array>}
     */
    public function recordApBankKeluar(
        PembayaranHonor $pembayaran,
        ?string $bankCoaId = null,
        ?string $userId = null,
    ): array {
        if ($this->existingJurnal(self::REF_AP_HONOR_SETTLEMENT, $pembayaran->id)) {
            return ['created' => [], 'skipped' => [$pembayaran->id], 'errors' => []];
        }

        try {
            $jurnal = $this->recordApHonorSettlement($pembayaran, $bankCoaId, $userId);
            if ($jurnal) {
                return ['created' => [$jurnal], 'skipped' => [], 'errors' => []];
            }

            return ['created' => [], 'skipped' => [], 'errors' => [[
                'pembayaran_id' => $pembayaran->id,
                'error' => 'Akun kas/bank atau utang honor belum tersedia. '
                    .'Set akun kas/bank default pada menu Pengaturan Settlement.',
            ]]];
        } catch (\Throwable $e) {
            return ['created' => [], 'skipped' => [], 'errors' => [[
                'pembayaran_id' => $pembayaran->id,
                'error' => $e->getMessage(),
            ]]];
        }
    }

    /**
     * Batalkan jurnal Bank Keluar untuk pembayaran honor — DITUTUP.
     *
     * Jalur lama membalik jurnal settlement dengan membuat Dr Kas/Bank dan
     * Cr Utang Honor. Itu berarti membukukan uang masuk ke rekening —
     * padahal tidak ada bukti dana yang benar-benar masuk. Jurnal seperti
     * ini menciptakan kas di pembukuan: saldo bank bergerak tanpa mutasi
     * rekening yang mendasarinya.
     *
     * Batch C.4 menutup jalur ini (fail-closed):
     *   - pembatalan request pembayaran yang BELUM punya jurnal settlement
     *     tetap dapat dilakukan, dan tidak menyentuh bank sama sekali;
     *   - request yang sudah punya jurnal settlement berarti kas keluar sudah
     *     tercatat — pengembalian dana (refund/recovery honor) adalah alur
     *     terpisah yang membutuhkan bukti dana masuk dan policy pemulangan,
     *     dan alur itu belum ada;
     *   - pembatalan entitlement (membalik akrual honor) juga tidak pernah
     *     menyentuh bank, karena entitlement yang dicabut belum dibayar.
     *
     * Metode ini sengaja tetap ada sebagai tempat penolakan yang jelas:
     * pemanggil yang mencoba membalikkan settlement menerima penjelasan,
     * bukan jurnal palsu.
     *
     * @throws \RuntimeException selalu — pembalikan settlement honor belum didukung.
     */
    public function reverseApHonorSettlement(
        PembayaranHonor $pembayaran,
        ?string $bankCoaId = null,
        ?string $userId = null,
    ): ?JurnalUmum {
        Log::warning('settlement.ap_honor.reversal_ditutup', [
            'pembayaran_id' => $pembayaran->id,
            'reason' => 'Pembalikan settlement honor membutuhkan alur pemulangan dana yang belum tersedia',
        ]);

        throw new \RuntimeException(sprintf(
            'Pembatalan jurnal Bank Keluar honor tidak dapat dilakukan. '
            .'Jurnal settlement merekam pengeluaran kas yang sudah terjadi, sehingga pembalikannya memerlukan '
            .'bukti dana yang benar-benar masuk ke rekening (alur pemulangan honor) yang belum tersedia. '
            .'Pembayaran honor %s dibatalkan lewat jalur pembatalan request pembayaran, yang tidak menyentuh kas.',
            $pembayaran->nomor_pembayaran,
        ));
    }

    /**
     * Settlement 3 — AP PPh 21 dibayar (setor ke Ditjen Pajak).
     *
     * Dipanggil dari HutangPajakService::markAsPaid() setelah status
     * hutang berubah ke dibayar. Mencatat: Dr Utang PPh 21, Cr Bank.
     */
    public function recordApPajakSettlement(
        HutangPajak $hutang,
        ?string $bankCoaId = null,
        ?string $userId = null,
    ): ?JurnalUmum {
        // Perhitungan nominal pakai desimal string (BCMath), bukan
        // float — supaya pembandingannya eksak.
        $amount = TaxAngka::uang((string) $hutang->jumlah_pajak, 'nominal PPh 21');
        if (bccomp($amount, '0', TaxAngka::SCALA_UANG) <= 0) {
            return null;
        }

        $lembagaId = $this->resolveLembagaIdFromHutang($hutang);

        // PPh 21 baru menjadi hutang ke negara setelah honor dibayar dan
        // pajaknya dipotong. Kewajiban yang baru diakui di GL (akrual)
        // belum boleh disetor.
        //
        // Cek ini dilakukan sebelum resolusi akun kas/bank supaya
        // alasan penolakan yang muncul ke pengguna adalah alasan yang
        // sebenarnya, bukan error turunan (mis. "akun milik lembaga lain").
        if (! $hutang->pembayaran_honor_id) {
            throw new \RuntimeException(sprintf(
                'PPh 21 pada hutang #%s belum dipotong (belum masuk siklus pembayaran honor) sehingga tidak bisa disetor.',
                $hutang->id,
            ));
        }

        // Fail-closed: kewajiban yang tidak bisa dikaitkan dengan lemma
        // tidak boleh dijurnalkan, karena jurnal tanpa lemma bisa
        // terpakai lintas tenant.
        if (! $lembagaId) {
            throw new \RuntimeException(sprintf(
                'Kewajiban PPh 21 #%s tidak bisa dikaitkan dengan lemma sehingga setor tidak bisa dicatat.',
                $hutang->id,
            ));
        }

        // Idempotensi: kalau jurnal settlement untuk kewajiban ini sudah
        // ada, setor sudah tercatat. Jurnal yang ada dikembalikan apa
        // adanya tanpa memeriksa ulang sisa kewajiban — kalau tidak,
        // pemanggilan kedua (mis. dua proses yang berlompotan) akan
        // salah dibaca sebagai overpayment.
        $sudahAda = $this->existingJurnal(self::REF_AP_PAJAK_SETTLEMENT, $hutang->id, $lembagaId);
        if ($sudahAda) {
            return $sudahAda;
        }

        // Bukti setor yang sudah diverifikasi wajib ada. Tanpa bukti,
        // kredit bank hanya akan jadi pengakuan kas yang tidak
        // terverifikasi.
        $bukti = app(TaxRemittanceEvidenceService::class)->cari($hutang);

        if ($bukti === null) {
            throw new \RuntimeException(sprintf(
                'Setor PPh 21 pada hutang #%s tidak bisa dicatat: bukti setor yang sudah diverifikasi belum tersedia.',
                $hutang->id,
            ));
        }

        // Kewajiban harus sudah ditandai lunas. Bukti setor bisa ada
        // lebih dulu (setor happened, verifikasi menyusul), tapi jurnal
        // hanya boleh dibuat setelah kewajiban berstatus dibayar.
        if ($hutang->status !== HutangPajak::STATUS_DIBAYAR) {
            throw new \RuntimeException(sprintf(
                'Setor PPh 21 pada hutang #%s tidak bisa dicatat: kewajiban belum ditandai lunas.',
                $hutang->id,
            ));
        }

        // Tanggal jurnal adalah tanggal setor aktual yang terverifikasi.
        // `now()` tidak pernah dipakai sebagai pengganti: kalau tanggal
        // setor tidak diketahui, jurnal tidak boleh dibuat.
        $tanggalSetor = Carbon::parse($bukti->tanggalSetor);

        // Periode tertutup: setor di bulan yang sudah ditutup tidak
        // boleh diposting, dan tanggalnya tidak digeser ke periode
        // terbuka.
        $this->periodeTutup()->assertTerbuka($tanggalSetor, $lembagaId);

        $bankCoa = $this->resolveBankCoa($lembagaId, $bankCoaId);
        $utangCoa = $this->getCoaByKode(self::COA_UTANG_PPH21, $lembagaId);
        if (! $bankCoa || ! $utangCoa) {
            Log::warning('settlement.ap_pajak.gagal', [
                'hutang_id' => $hutang->id,
                'reason' => 'COA bank atau utang PPh 21 tidak ditemukan',
            ]);

            // Fail-closed: tidak ada akun berarti tidak boleh ada jurnal.
            // Mengembalikan `null` di sini pernah disembunyikan sebagai
            // "tidak terjadi apa-apa" padahal pemanggilnya menganggap
            // setor sudah tercatat.
            throw new \RuntimeException(sprintf(
                'Setor PPh 21 pada hutang #%s tidak bisa dicatat: akun kas/bank atau akun utang PPh 21 tidak tersedia untuk lemma ini.',
                $hutang->id,
            ));
        }

        // Sisa kewajiban **level kewajiban ini** — berbeda dari saldo
        // agregat tenant. Tanpa cek ini, satu kewajiban bisa disetor
        // lebih dari nilai kewajibannya asalkan saldo agregat tenant
        // masih cukup.
        //
        // Pengecekan sisa dan pembuatan jurnal harus terjadi dalam satu
        // transaksi dengan urutan kunci yang sama untuk semua pemanggil:
        // (1) baris periode, (2) baris akun kewajiban, (3) penghitung
        // nomor jurnal. Tanpa kunci akun kewajiban, dua setor yang
        // berlompotan pada kewajiban berbeda bisa sama-sama melihat
        // saldo agregat yang sama dan menutupi overpayment.
        return DB::transaction(function () use ($hutang, $bankCoa, $utangCoa, $lembagaId, $amount, $tanggalSetor, $userId) {
            // (1) baris periode
            $this->periodeTutup()->assertTerbukaDenganLock($tanggalSetor, $lembagaId);

            // (2) baris akun kewajiban
            Coa::withoutGlobalScope('lembaga')
                ->where('id', $utangCoa->id)
                ->lockForUpdate()
                ->first();

            // Jurnal mungkin sudah dibuat oleh proses lain yang menang
            // balapan ini. Setelah baris akun kewajiban terkunci, cek
            // ulang supaya proses kedua mengembalikan jurnal yang sama
            // alih-alih salah dibaca sebagai overpayment.
            $sudahAda = $this->existingJurnal(self::REF_AP_PAJAK_SETTLEMENT, $hutang->id, $lembagaId, true);
            if ($sudahAda) {
                return $sudahAda;
            }

            $sisaKewajiban = $this->sisaKewajibanPPh21($utangCoa->id, $lembagaId, $tanggalSetor);
            if (bccomp($sisaKewajiban, $amount, TaxAngka::SCALA_UANG) < 0) {
                throw new \RuntimeException(sprintf(
                    'Sisa Utang PPh 21 yang diakui di buku besar (%s) tidak menutup setor sebesar %s.',
                    $sisaKewajiban,
                    $amount,
                ));
            }

            $sisaKewajibanIni = $this->sisaKewajibanKewajiban($hutang);
            if (bccomp($amount, $sisaKewajibanIni, TaxAngka::SCALA_UANG) > 0) {
                throw new \RuntimeException(sprintf(
                    'Setor sebesar %s melebihi sisa kewajiban ini (%s).',
                    $amount,
                    $sisaKewajibanIni,
                ));
            }

            // (3) penghitung nomor jurnal — di dalam `createBalancedJurnal`.
            return $this->createBalancedJurnal(
                tanggal: $tanggalSetor,
                kategoriJenis: KategoriJurnal::JENIS_BKK,
                keterangan: sprintf(
                    'Setor PPh 21 — %s — NPWP %s',
                    $hutang->nama_wajib_pajak ?? '—',
                    $hutang->nomor_pokok_wajib_pajak ?? '—',
                ),
                refType: self::REF_AP_PAJAK_SETTLEMENT,
                refId: $hutang->id,
                lembagaId: $lembagaId,
                userId: $userId ?? $hutang->dibayar_oleh,
                details: [
                    ['coa_id' => $utangCoa->id, 'debit' => $amount, 'kredit' => 0, 'keterangan' => 'Utang PPh 21 — '.($hutang->nama_wajib_pajak ?? '—')],
                    ['coa_id' => $bankCoa->id, 'debit' => 0, 'kredit' => $amount, 'keterangan' => 'Kas/Bank — '.$bankCoa->nama],
                ],
            );
        });
    }

    /**
     * Sisa kewajiban pada level satu kewajiban PPh 21.
     *
     * Nilai kewajiban dikurangi seluruh jurnal settlement yang sudah
     * dibuat untuk kewajiban itu. Dipakai sebagai pagar agar satu
     * kewajiban tidak bisa disetor melebihi nilainya sendiri.
     */
    private function sisaKewajibanKewajiban(HutangPajak $hutang): string
    {
        $nilai = TaxAngka::uang((string) $hutang->jumlah_pajak, 'nilai kewajiban');
        $lembagaId = $this->resolveLembagaIdFromHutang($hutang);
        $coaUtang = $this->getCoaByKode(self::COA_UTANG_PPH21, $lembagaId);

        $sudahDisetor = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.ref_type', self::REF_AP_PAJAK_SETTLEMENT)
            ->where('jurnal_umum.ref_id', $hutang->id)
            ->when($coaUtang !== null, fn ($q) => $q->where('jurnal_umum_detail.coa_id', '!=', $coaUtang->id))
            ->selectRaw('COALESCE(SUM(jurnal_umum_detail.kredit), 0) as k')
            ->value('k');

        return TaxAngka::uang(
            Desimal::kurang($nilai, (string) $sudahDisetor),
            'sisa kewajiban',
        );
    }

    /**
     * Layanan tutup periode.
     */
    private function periodeTutup(): PeriodeTutupService
    {
        return app(PeriodeTutupService::class);
    }

    /**
     * Buat jurnal Bank Keluar untuk satu hutang pajak PPh 21 yang SUDAH
     * dibayar (status = dibayar).
     *
     * Mirrors recordApBankKeluar() untuk sisi AP honor: satu setor pajak =
     * satu mutasi bank = satu jurnal. Idempotent — hutang yang sudah punya
     * jurnal settlement dilewati, jadi tombol aman diklik berulang tanpa
     * dobel posted.
     *
     * @return array{created: array<int, JurnalUmum>, skipped: array<int, string>, errors: array<int, array>}
     */
    public function recordApPajakBankKeluar(
        HutangPajak $hutang,
        ?string $bankCoaId = null,
        ?string $userId = null,
    ): array {
        if ($this->existingJurnal(self::REF_AP_PAJAK_SETTLEMENT, $hutang->id)) {
            return ['created' => [], 'skipped' => [$hutang->id], 'errors' => []];
        }

        try {
            $jurnal = $this->recordApPajakSettlement($hutang, $bankCoaId, $userId);
            if ($jurnal) {
                return ['created' => [$jurnal], 'skipped' => [], 'errors' => []];
            }

            return ['created' => [], 'skipped' => [], 'errors' => [[
                'hutang_pajak_id' => $hutang->id,
                'error' => 'Nominal setor tidak valid sehingga jurnal tidak bisa dibuat.',
            ]]];
        } catch (\Throwable $e) {
            return ['created' => [], 'skipped' => [], 'errors' => [[
                'hutang_pajak_id' => $hutang->id,
                'error' => $e->getMessage(),
            ]]];
        }
    }

    /**
     * Lookup jurnal settlement yang sudah ada untuk ref tertentu.
     * Dipakai untuk idempotency check.
     *
     * Pencarian jurnal terpusat di `JurnalRefService` supaya layanan lain
     * (mis. `InvoiceArService`) bisa memakainya tanpa membentuk lingkaran
     * ketergantungan dengan layanan settlement.
     */
    public function existingJurnal(string $refType, string $refId, ?string $lembagaId = null, bool $lock = false): ?JurnalUmum
    {
        // Dependency-nya opsional: partial mock pada tes membuat instance
        // tanpa constructor, jadi properti promoted tidak terinisialisasi.
        // Lookup jurnal tetap harus jalan di jalur itu.
        $jurnalRef = $this->jurnalRef ??= app(JurnalRefService::class);

        return $jurnalRef->existingJurnal($refType, $refId, $lembagaId, $lock);
    }

    /**
     * Buat Jurnal Umum balanced (Dr = Cr) dengan multiple detail baris.
     * Idempotent berdasarkan ref_type + ref_id: kalau sudah ada, kembalikan
     * yang existing tanpa membuat duplikat.
     *
     * Dipakai juga oleh AccrualJournalService untuk jurnal akrual.
     */
    public function createBalancedJurnal(
        Carbon $tanggal,
        string $kategoriJenis,
        string $keterangan,
        string $refType,
        string $refId,
        ?string $lembagaId,
        ?string $userId,
        array $details,
        ?string $sumberTanggal = null,
    ): JurnalUmum {
        // Fail-closed: jurnal tanpa lemma tidak boleh dibuat. Global scope
        // hanya aktif bila session punya lemma, sehingga jurnal tanpa
        // lemma berarti jurnal lintas tenant yang tidak bisa dibatasi.
        if (! $lembagaId) {
            throw new JurnalKonteksLembagaException(
                'Konteks lembaga tidak tersedia, jurnal settlement tidak dapat dibuat.'
            );
        }

        // Idempotency guard
        $existing = $this->existingJurnal($refType, $refId, $lembagaId);
        if ($existing) {
            return $existing;
        }

        $barisNominalBuruk = JurnalAmount::barisNominalTidakValid($details);
        if ($barisNominalBuruk !== null) {
            throw new \RuntimeException(sprintf(
                'Baris detail ke-%d jurnal settlement memiliki nominal yang tidak valid (ref=%s/%s).',
                $barisNominalBuruk, $refType, $refId,
            ));
        }

        $normalisasi = JurnalAmount::normalize($details);
        $baris = $normalisasi['baris'];
        $totalDebit = $normalisasi['total_debit'];
        $totalKredit = $normalisasi['total_kredit'];

        if (JurnalAmount::adaDriftPembulatan($details, $totalDebit, $totalKredit)) {
            throw new \RuntimeException(sprintf(
                'Nominal jurnal settlement harus maksimal 2 desimal (ref=%s/%s).',
                $refType, $refId,
            ));
        }

        if (! JurnalAmount::seimbang($totalDebit, $totalKredit)) {
            throw new \RuntimeException(sprintf(
                'Settlement jurnal tidak balanced: debit=%.2f kredit=%.2f (ref=%s/%s)',
                $totalDebit, $totalKredit, $refType, $refId,
            ));
        }
        if ($totalDebit <= 0) {
            throw new \RuntimeException('Settlement jurnal nominal tidak boleh nol.');
        }

        $barisGanda = JurnalAmount::barisTidakValid($baris);
        if ($barisGanda !== null) {
            throw new \RuntimeException(sprintf(
                'Baris detail ke-%d jurnal settlement harus berisi debit atau kredit saja (ref=%s/%s).',
                $barisGanda, $refType, $refId,
            ));
        }

        // Validasi COA: ada, aktif, dan milik lembaga yang sama (atau master
        // bersama). Tanpa ini, jalur settlement/akrual bisa memakai akun milik
        // lembaga lain — jurnal lintas tenant.
        $coaIds = collect($baris)->pluck('coa_id')->unique()->filter()->values();
        if ($coaIds->isEmpty()) {
            throw new \RuntimeException('Jurnal settlement tidak boleh tanpa akun.');
        }

        $coas = Coa::withoutGlobalScope('lembaga')->whereIn('id', $coaIds)->get();
        if ($coas->count() !== $coaIds->count()) {
            throw new \RuntimeException('Sebagian akun pada jurnal settlement tidak ditemukan.');
        }

        foreach ($coas as $coa) {
            if (! $coa->is_aktif) {
                throw new \RuntimeException(sprintf(
                    'Akun %s (%s) tidak aktif, jurnal tidak dapat dibuat.',
                    $coa->kode,
                    $coa->nama,
                ));
            }

            if (! $this->milikLembaga($coa, $lembagaId)) {
                throw new \RuntimeException(sprintf(
                    'Akun %s (%s) bukan milik lembaga aktif, jurnal tidak dapat dibuat.',
                    $coa->kode,
                    $coa->nama,
                ));
            }
        }

        $kategori = KategoriJurnal::where('jenis', $kategoriJenis)
            ->when($lembagaId, fn ($q) => $q->where('lembaga_id', $lembagaId))
            ->first();

        try {
            return DB::transaction(function () use (
                $tanggal, $keterangan, $refType, $refId, $lembagaId, $userId,
                $baris, $kategori, $totalDebit, $totalKredit, $kategoriJenis,
                $sumberTanggal,
            ) {
                // Periode tertutup ditolak DI DALAM transaksi, dengan baris
                // periode terkunci — supaya penutupan periode tidak bisa
                // menyalip di antara pemeriksaan dan pencatatan.
                $this->periodeTutup->assertTerbukaDenganLock($tanggal, $lembagaId);

                $nomor = $this->jurnalNomor->generate(
                    (string) $lembagaId,
                    JurnalNomorPrefix::dariJenis($kategoriJenis),
                    $tanggal,
                );

                $jurnal = JurnalUmum::create([
                    'id' => (string) Str::uuid(),
                    'nomor' => $nomor,
                    'tanggal' => $tanggal->toDateString(),
                    'kategori_id' => $kategori?->id,
                    'keterangan' => $keterangan,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'total_debit' => $totalDebit,
                    'total_kredit' => $totalKredit,
                    'dibuat_oleh' => $userId,
                    'lembaga_id' => $lembagaId,
                ]);

                foreach ($baris as $d) {
                    JurnalUmumDetail::create([
                        'id' => (string) Str::uuid(),
                        'jurnal_umum_id' => $jurnal->id,
                        'coa_id' => $d['coa_id'],
                        'debit' => $d['debit'],
                        'kredit' => $d['kredit'],
                        'keterangan' => $d['keterangan'] ?? null,
                    ]);
                }

                AuditTrail::create([
                    'id' => (string) Str::uuid(),
                    'aktor_id' => $userId,
                    'aksi' => 'settlement.jurnal_created',
                    'target_type' => 'JurnalUmum',
                    'target_id' => $jurnal->id,
                    'data_sebelum' => null,
                    'data_sesudah' => [
                        'ref_type' => $refType,
                        'ref_id' => $refId,
                        'nomor' => $nomor,
                        'total_debit' => round($totalDebit, 2),
                        'total_kredit' => round($totalKredit, 2),
                        'sumber_tanggal' => $sumberTanggal,
                    ],
                    'ip_address' => request()?->ip(),
                    'user_agent' => request()?->userAgent() ?? 'system:SettlementJournalService',
                    'lembaga_id' => $lembagaId,
                ]);

                Log::info('settlement.jurnal_created', [
                    'jurnal_id' => $jurnal->id,
                    'nomor' => $nomor,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'total' => $totalDebit,
                ]);

                return $jurnal;
            });
        } catch (QueryException $e) {
            // Balapan: request lain membuat jurnal untuk ref yang sama lebih
            // dulu dan(unique ref_type+ref_id) menolak insert ini. Kembalikan
            // jurnal yang sudah ada daripada meledak jadi 500.
            //
            // Pembacaan di sini dikunci: pada MySQL repeatable-read,
            // pembacaan biasa di dalam transaksi masih melihat snapshot
            // lama, sehingga jurnal yang baru saja di-commit proses lain
            // tidak terlihat dan galat unique key tetap bocor ke pengguna.
            $existing = $this->existingJurnal($refType, $refId, $lembagaId, true);
            if ($existing) {
                return $existing;
            }
            throw $e;
        }
    }

    /**
     * Tentukan akun Kas/Bank yang dipakai.
     * Prioritas:
     *   1. Override eksplisit ($bankCoaId)
     *   2. Lembaga.default_bank_coa_id
     *   3. Fallback: COA kode '111' (Kas Bank Mandiri)
     *   4. Fallback akhir: COA kode '112' (Kas Kecil)
     *
     * Override eksplisit yang tidak bisa dipakai (tidak ada, tidak aktif,
     * atau milik lembaga lain) **ditolak**, bukan diganti diam-diam dengan
     * akun lain. Memilih akun yang berbeda dari yang diminta pemanggil
     * berarti kas masuk dicatat ke rekening yang tidak dipilih pemanggil —
     * dan pemanggil tidak diberi tahu. Penolakan dilakukan dengan
     * exception supaya pemanggil tahu persis akun mana yang bermasalah.
     */
    public function resolveBankCoa(?string $lembagaId, ?string $bankCoaId): ?Coa
    {
        if ($bankCoaId) {
            $coa = Coa::withoutGlobalScope('lembaga')->find($bankCoaId);

            if ($coa && $coa->is_aktif && $this->milikLembaga($coa, $lembagaId)) {
                return $coa;
            }

            Log::warning('settlement.bank_coa_ditolak', [
                'bank_coa_id' => $bankCoaId,
                'lembaga_id' => $lembagaId,
                'reason' => $coa && ! $coa->is_aktif ? 'COA tidak aktif' : 'COA milik lembaga lain',
            ]);

            throw new \RuntimeException(sprintf(
                'Akun kas/bank yang dipilih (%s) tidak dapat dipakai: %s.',
                $bankCoaId,
                $coa
                    ? ($coa->is_aktif ? 'akun milik lembaga lain' : 'akun tidak aktif')
                    : 'akun tidak ditemukan',
            ));
        }

        if ($lembagaId) {
            $lembaga = Lembaga::find($lembagaId);
            if ($lembaga?->default_bank_coa_id) {
                $coa = Coa::withoutGlobalScope('lembaga')->find($lembaga->default_bank_coa_id);
                if ($coa && $coa->is_aktif && $this->milikLembaga($coa, $lembagaId)) {
                    return $coa;
                }
            }
        }

        // Fallback ke default COA berdasarkan kode — lookup per-lembaga dulu,
        // jika tidak ada ambil yang lembaga_id null (shared/global).
        $fallback = $this->getCoaByKode(self::COA_BANK_BCA, $lembagaId)
            ?? $this->getCoaByKode(self::COA_KAS, $lembagaId);

        return $fallback;
    }

    /**
     * Lookup COA berdasarkan kode akuntansi (mis. '309' = Utang PPh 21).
     * Prioritas: COA dengan lembaga_id yang match → fallback ke lembaga_id NULL.
     */
    public function getCoaByKode(string $kode, ?string $lembagaId): ?Coa
    {
        return $this->resolver()->getCoaByKode($kode, $lembagaId);
    }

    /**
     * Apakah COA boleh dipakai oleh lembaga ini? COA milik lembaga lain
     * tidak boleh dipakai; COA master bersama (lembaga_id NULL) boleh.
     */
    public function milikLembaga(?Coa $coa, ?string $lembagaId): bool
    {
        if (! $coa) {
            return false;
        }

        if ($coa->lembaga_id === null) {
            return true;
        }

        if (! $lembagaId) {
            return false;
        }

        return (string) $coa->lembaga_id === (string) $lembagaId;
    }

    private function resolveLembagaIdFromPembayaran(PembayaranHonor $p): ?string
    {
        // PembayaranHonor tidak menyimpan lembaga_id langsung — ambil
        // dari siklus.faskes di ledger entry pertama.
        return app(LembagaResolver::class)->fromPembayaranHonor($p->id);
    }

    private function resolveLembagaIdFromHutang(HutangPajak $h): ?string
    {
        // HutangPajak tidak punya kolom lembaga_id — scoped lewat
        // PembayaranHonor → detail → ledger entry → siklus.
        // Relasi di-eager-load eksplisit: method ini dipanggil dari luar
        // (rebuild, scheduler, controller) tanpa relasi ter-load, dan lazy
        // loading dimatikan di environment non-produksi.
        return app(LembagaResolver::class)->fromHutangPajak($h->id);
    }

    /**
     * Lembaga pemilik sebuah hutang pajak (null bila tidak bisa ditelusuri).
     * Dipakai controller untuk guard: hutang hanya boleh di-journal dari
     * session lembaga yang sama.
     */
    public function hutangLembagaId(HutangPajak $hutang): ?string
    {
        return $this->resolveLembagaIdFromHutang($hutang);
    }

    /**
     * Sisa kewajiban Utang PPh 21 yang diakui di buku besar untuk satu
     * lemma sampai tanggal tertentu (kredit dikurangi debit).
     *
     * Dipakai sebagai pagar setor: setor PPh tidak boleh melebihi
     * kewajiban yang benar-benar tercatat di GL.
     */
    private function sisaKewajibanPPh21(string $coaId, ?string $lembagaId, Carbon $sampaiTanggal): string
    {
        $query = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum_detail.coa_id', $coaId)
            ->where('jurnal_umum.tanggal', '<=', $sampaiTanggal->toDateString());

        if ($lembagaId) {
            $query->where('jurnal_umum.lembaga_id', $lembagaId);
        }

        $row = $query->selectRaw(
            'COALESCE(SUM(jurnal_umum_detail.kredit), 0) as k, COALESCE(SUM(jurnal_umum_detail.debit), 0) as d'
        )->first();

        return Desimal::kurang((string) $row->k, (string) $row->d);
    }
}
