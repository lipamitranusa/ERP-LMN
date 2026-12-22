<?php

namespace App\Services\Keuangan;

use App\Exceptions\JurnalAkrualException;
use App\Models\AuditTrail;
use App\Models\Coa;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\KategoriJurnal;
use App\Models\LedgerEntry;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * AccrualJournalService — jurnal akrual pendapatan & beban.
 *
 * Jurnal settlement (BKM/BKK) hanya mencatat perpindahan kas. Tanpa jurnal
 * akrual, akun pendapatan & beban kosong sehingga laporan laba rugi selalu
 * nol dan akun piutang/utang tidak pernah punya saldo awal — buku besar
 * tidak merepresentasikan kondisi keuangan.
 *
 * Pasangan jurnal yang dihasilkan:
 *
 *   1. Pendapatan (invoice terbit)
 *      Dr. Piutang Usaha Survei (113/114 — sesuai jenis faskes)
 *      Cr. Pendapatan Survei (601/602 — sesuai jenis faskes)
 *      → dilunasi oleh jurnal settlement BKM (Dr Bank / Cr Piutang).
 *
 *   2. Beban honor (honor terakru, Ledger Entry dibuat)
 *      Dr. Beban Honor Surveior/Rekomendator/Verifikator (702/703/704)
 *      Cr. Utang Honor Surveior/Rekomendator/Verifikator (302/303/304)
 *      Cr. Utang PPh 21 (309)
 *      → dilunasi oleh jurnal settlement BKK (Dr Utang Honor / Cr Bank)
 *        dan BKK pajak (Dr Utang PPh 21 / Cr Bank).
 *
 *   3. Pembalik pendapatan (invoice superseded karena PKS direvisi)
 *      Dr. Pendapatan (601/602)
 *      Cr. Piutang Usaha Survei (113/114)
 *
 * Semua jurnal bersifat idempotent (ref_type + ref_id unik) dan memakai
 * kategori 'adjustment' — akrual bukan perpindahan kas, jadi tidak boleh
 * bernomor BKM/BKK.
 */
class AccrualJournalService
{
    // ─── ref_type di JurnalUmum.ref_type (penanda jurnal akrual) ─────────
    public const REF_PENDAPATAN_INVOICE = 'akrual_pendapatan_invoice';

    public const REF_PENDAPATAN_REVERSAL = 'akrual_pendapatan_reversal';

    public const REF_BEBAN_HONOR = 'akrual_beban_honor';

    /**
     * Jurnal pembalik pengakuan beban honor (entitlement dicabut).
     *
     * Berkaitan dengan jurnal akrual asli (REF_BEBAN_HONOR) untuk entry
     * honor yang sama. `ref_type` terpisah supaya jurnal pembalik tidak
     * bentrok dengan jurnal asli pada penjaga idempotensi, dan tetap
     * terbaca sebagai jejak audit pembatalan entitlement.
     */
    public const REF_BEBAN_HONOR_REVERSAL = 'akrual_beban_honor_reversal';

    // ─── Kode COA yang dipakai ────────────────────────────────────────────
    // Master: Daftar Kode Akun LMN (QA/Daftar-Kode-Akun.xlsx).
    public const COA_PIUTANG_USAHA = '113';

    public const COA_UTANG_HONOR = '302';

    public const COA_UTANG_PPH21 = '309';

    public const COA_UTANG_PPN = '308';

    public const COA_PENDAPATAN = '601';

    /** Akun beban honor per jenis ledger entry. */
    public const COA_BEBAN_HONOR = [
        LedgerEntry::TIPE_AP_HONOR_SURVEIOR => '702',
        LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR => '703',
        LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR => '704',
    ];

    /** Akun utang honor per jenis ledger entry. */
    public const COA_UTANG_HONOR_PERAN = [
        LedgerEntry::TIPE_AP_HONOR_SURVEIOR => '302',
        LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR => '303',
        LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR => '304',
    ];

    public function __construct(
        private SettlementJournalService $journals,
        private PeriodeTutupService $periodeTutup,
        private HutangPajakService $hutangPajak,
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
     * Pengakuan pendapatan saat invoice diterbitkan.
     *
     * Idempotent: invoice yang sama tidak menghasilkan dua jurnal akrual.
     */
    public function recordPendapatanInvoice(Invoice $invoice, ?string $userId = null): ?JurnalUmum
    {
        $amount = (float) $invoice->total_tagihan;
        if ($amount <= 0) {
            return null;
        }

        $lembagaId = $this->lembagaIdOf($invoice);

        $existing = $this->journals->existingJurnal(self::REF_PENDAPATAN_INVOICE, $invoice->id, $lembagaId);
        if ($existing) {
            return $existing;
        }

        if (! $lembagaId) {
            throw new JurnalAkrualException(
                'Konteks lembaga invoice tidak dapat ditentukan, jurnal akrual pendapatan tidak dapat dibuat.'
            );
        }

        [$piutang, $pendapatan] = $this->coaPendapatan($lembagaId, $invoice);
        if (! $piutang || ! $pendapatan) {
            // Kegagalan tidak boleh ditelan: invoice tanpa pengakuan
            // pendapatan membuat neraca saldo salah, dan pemanggil akan
            // melihat transaksi "sukses" padahal tidak terbukukan.
            Log::warning('akrual.pendapatan.gagal', [
                'invoice_id' => $invoice->id,
                'reason' => 'COA piutang usaha atau pendapatan tidak ditemukan',
                'piutang_coa_id' => $piutang?->id,
                'pendapatan_coa_id' => $pendapatan?->id,
            ]);

            throw new JurnalAkrualException(
                'Jurnal akrual pendapatan tidak dapat dibuat. '
                .'Pastikan akun piutang usaha survei (113/114) dan pendapatan survei (601/602) '
                .'tersedia dan aktif untuk lembaga ini.'
            );
        }

        return $this->journals->createBalancedJurnal(
            tanggal: $invoice->diterbitkan_pada ? Carbon::parse($invoice->diterbitkan_pada) : now(),
            kategoriJenis: KategoriJurnal::JENIS_ADJUSTMENT,
            keterangan: sprintf(
                'Pengakuan pendapatan — Invoice %s',
                $invoice->nomor_invoice ?? '—',
            ),
            refType: self::REF_PENDAPATAN_INVOICE,
            refId: $invoice->id,
            lembagaId: $lembagaId,
            userId: $userId ?? $invoice->dibuat_oleh,
            details: [
                ['coa_id' => $piutang->id, 'debit' => $amount, 'kredit' => 0, 'keterangan' => 'Piutang Usaha — Invoice '.($invoice->nomor_invoice ?? '—')],
                ['coa_id' => $pendapatan->id, 'debit' => 0, 'kredit' => $amount, 'keterangan' => 'Pendapatan — '.$pendapatan->nama],
            ],
        );
    }

    /**
     * Jurnal pembalik pengakuan pendapatan — dipakai saat invoice di-
     * supersede (PKS direvisi/dibatalkan) supaya pendapatan tidak tetap
     * recognized.
     *
     * Nominal dan akun pembalik diambil dari **detail jurnal akrual asli**,
     * bukan dari `invoice.total_tagihan` yang bisa berubah setelah pengakuan
     * (mis. karena invoice direvisi). Pembalikan harus membalik apa yang
     * sebenarnya dibukukan.
     *
     * Tidak ada jurnal pembalik bila jurnal akrual aslinya tidak pernah
     * dibuat (invoice yang belum pernah dibukukan). Bila pengakuan pernah
     * dibukukan tetapi jurnalnya hilang, pembalikan **ditolak** — bukan
     * dilewati diam-diam (ADR-06).
     */
    public function reversePendapatanInvoice(Invoice $invoice, ?string $userId = null): ?JurnalUmum
    {
        $lembagaId = $this->lembagaIdOf($invoice);

        if (! $lembagaId) {
            throw new JurnalAkrualException(
                'Konteks lembaga invoice tidak dapat ditentukan, jurnal pembalik pendapatan tidak dapat dibuat.'
            );
        }

        // Jurnal akrual atau pembalik yang tercatat untuk invoice ini milik
        // tenant lain tidak boleh disentuh — pembalikan lintas tenant berarti
        // membalik buku besar lembaga lain.
        foreach ([self::REF_PENDAPATAN_INVOICE, self::REF_PENDAPATAN_REVERSAL] as $refType) {
            if ($this->jurnalMilikTenantLain($refType, $invoice->id, $lembagaId)) {
                Log::warning('akrual.pendapatan.reversal_tenant_lain', [
                    'invoice_id' => $invoice->id,
                    'lembaga_id' => $lembagaId,
                    'ref_type' => $refType,
                    'reason' => 'Jurnal dengan referensi ini tercatat pada lembaga lain',
                ]);

                throw new JurnalAkrualException(
                    'Jurnal pembalik pengakuan pendapatan tidak dapat dibuat. '
                    .'Jurnal akrual pendapatan untuk invoice ini tercatat pada lembaga lain.'
                );
            }
        }

        // Sudah pernah dibalik — pembalikan kedua tidak boleh dibuat.
        $existing = $this->journals->existingJurnal(self::REF_PENDAPATAN_REVERSAL, $invoice->id, $lembagaId);
        if ($existing) {
            return $existing;
        }

        $original = $this->journals->existingJurnal(self::REF_PENDAPATAN_INVOICE, $invoice->id, $lembagaId);
        if (! $original) {
            // Tidak ada jurnal akrual asli untuk dibalik. Dua keadaan yang
            // harus dibedakan:
            //   a) pengakuan pendapatan memang pernah dibukukan, lalu
            //      jurnalnya hilang → jurnal WAJIB ada, jadi pembalikan
            //      ditolak dan perlu investigasi (ADR-06);
            //   b) pengakuan pendapatan tidak pernah terjadi → tidak ada
            //      yang dibalik, pembalikan dilewati (kebijakan Batch A.1).
            if ($this->pengakuanPernahDibukukan($invoice)) {
                Log::warning('akrual.pendapatan.reversal_asli_hilang', [
                    'invoice_id' => $invoice->id,
                    'lembaga_id' => $lembagaId,
                    'reason' => 'Jejak audit pengakuan pendapatan ada, tetapi jurnal akrual aslinya tidak ditemukan',
                ]);

                throw new JurnalAkrualException(
                    'Jurnal pembalik pengakuan pendapatan tidak dapat dibuat. '
                    .'Pengakuan pendapatan untuk invoice ini pernah dibukukan, tetapi jurnal akrual aslinya '
                    .'tidak ditemukan. Pembalikan ditolak sampai jurnal asal ditemukan atau diinvestigasi.'
                );
            }

            Log::warning('akrual.pendapatan.reversal_tanpa_asli', [
                'invoice_id' => $invoice->id,
                'reason' => 'Pengakuan pendapatan tidak pernah dibukukan, tidak ada yang dibalik',
            ]);

            return null;
        }

        // Baris pembalik diturunkan dari jurnal asli: akun sama, nominal
        // dibalik sisi debit-kredit. Akun dan nominal jurnal asal yang tidak
        // valid membuat pembalikan ditolak.
        $detailPembalik = $this->susunDetailPembalik($original, $lembagaId);

        // Pembalikan adalah koreksi atas pengakuan di periode asal, jadi
        // tanggalnya mengikuti jurnal akrual aslinya — bukan hari ini.
        // Bila periode asal sudah tertutup, pembalikan diletakkan di
        // periode berjalan; kalau periode berjalan juga tertutup,
        // assertTerbuka menolaknya dan pemanggil wajib diberi tahu.
        $tanggal = $original->tanggal ? Carbon::parse($original->tanggal) : now();
        if ($this->periodeTutup->isTutup($tanggal, $lembagaId)) {
            $tanggal = now();
        }

        return $this->journals->createBalancedJurnal(
            tanggal: $tanggal,
            kategoriJenis: KategoriJurnal::JENIS_ADJUSTMENT,
            keterangan: sprintf(
                'Pembalik pengakuan pendapatan — Invoice %s (superseded)',
                $invoice->nomor_invoice ?? '—',
            ),
            refType: self::REF_PENDAPATAN_REVERSAL,
            refId: $invoice->id,
            lembagaId: $lembagaId,
            userId: $userId,
            details: $detailPembalik,
        );
    }

    /**
     * Susun baris detail pembalik dari detail jurnal akrual asli.
     *
     * @return array<int, array{coa_id: string, debit: float, kredit: float, keterangan: string}>
     */
    private function susunDetailPembalik(JurnalUmum $original, string $lembagaId): array
    {
        $details = $original->details()->orderBy('id')->get();

        if ($details->isEmpty()) {
            throw new JurnalAkrualException(
                'Jurnal pembalik pengakuan pendapatan tidak dapat dibuat. '
                .'Jurnal akrual pendapatan asli tidak memiliki baris detail.'
            );
        }

        $totalDebit = round((float) $details->sum('debit'), 2);
        $totalKredit = round((float) $details->sum('kredit'), 2);

        if (! JurnalAmount::seimbang($totalDebit, $totalKredit)) {
            throw new JurnalAkrualException(
                'Jurnal pembalik pengakuan pendapatan tidak dapat dibuat. '
                .'Jurnal akrual pendapatan asli tidak seimbang.'
            );
        }

        if (! JurnalAmount::seimbang($totalDebit, (float) $original->total_debit)
            || ! JurnalAmount::seimbang($totalKredit, (float) $original->total_kredit)) {
            throw new JurnalAkrualException(
                'Jurnal pembalik pengakuan pendapatan tidak dapat dibuat. '
                .'Total header jurnal akrual pendapatan asli tidak sama dengan total baris detailnya.'
            );
        }

        if ($totalDebit <= 0) {
            throw new JurnalAkrualException(
                'Jurnal pembalik pengakuan pendapatan tidak dapat dibuat. '
                .'Jurnal akrual pendapatan asli memiliki nominal nol.'
            );
        }

        $this->assertAkunPembalikDapatDipakai($details->pluck('coa_id')->unique()->values(), $lembagaId);

        return $details->map(fn ($d) => [
            'coa_id' => $d->coa_id,
            'debit' => (float) $d->kredit,
            'kredit' => (float) $d->debit,
            'keterangan' => 'Pembalik — '.($d->keterangan ?: 'Akrual pendapatan'),
        ])->values()->all();
    }

    /**
     * Akun pada jurnal akrual asli harus ada, aktif, dan milik lembaga yang
     * sama. Akun yang tidak aktif atau milik tenant lain tidak boleh dipakai
     * untuk pembalikan — kalau dibiarkan, pembalikan diam-diam memakai akun
     * yang tidak relating dengan pengakuan aslinya.
     *
     * @param  Collection<int, string>  $coaIds
     */
    private function assertAkunPembalikDapatDipakai($coaIds, string $lembagaId): void
    {
        $coas = Coa::withoutGlobalScope('lembaga')->whereIn('id', $coaIds->all())->get()->keyBy('id');

        foreach ($coaIds as $coaId) {
            $coa = $coas->get($coaId);

            if (! $coa) {
                throw new JurnalAkrualException(
                    'Jurnal pembalik pengakuan pendapatan tidak dapat dibuat. '
                    .'Akun pada jurnal akrual pendapatan asli tidak ditemukan.'
                );
            }

            if (! $coa->is_aktif) {
                throw new JurnalAkrualException(sprintf(
                    'Jurnal pembalik pengakuan pendapatan tidak dapat dibuat. Akun %s (%s) tidak aktif.',
                    $coa->kode,
                    $coa->nama,
                ));
            }

            if (! $this->journals->milikLembaga($coa, $lembagaId)) {
                throw new JurnalAkrualException(sprintf(
                    'Jurnal pembalik pengakuan pendapatan tidak dapat dibuat. Akun %s (%s) bukan milik lembaga aktif.',
                    $coa->kode,
                    $coa->nama,
                ));
            }
        }
    }

    /**
     * Apakah pengakuan pendapatan untuk invoice ini pernah dibukukan?
     *
     * Buktinya jejak audit jurnal yang menandai pembuatan jurnal akrual.
     * Jejak ini ditulis bersama jurnalnya, jadi jejaknya ada tanpa jurnal
     * berarti jurnal wajib ada lalu hilang.
     */
    private function pengakuanPernahDibukukan(Invoice $invoice): bool
    {
        return AuditTrail::withoutGlobalScope('lembaga')
            ->where('aksi', 'settlement.jurnal_created')
            ->where('data_sesudah->ref_type', self::REF_PENDAPATAN_INVOICE)
            ->where('data_sesudah->ref_id', $invoice->id)
            ->exists();
    }

    /**
     * Apakah jurnal dengan referensi tertentu tercatat pada lemma lain?
     *
     * Hanya keberadaannya yang diperiksa — isi jurnal milik tenant lain
     * tidak pernah dimuat ke pesan error maupun log.
     */
    private function jurnalMilikTenantLain(string $refType, string $refId, string $lembagaId): bool
    {
        $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', $refType)
            ->where('ref_id', $refId)
            ->first();

        return $jurnal !== null
            && $jurnal->lembaga_id !== null
            && $jurnal->lembaga_id !== $lembagaId;
    }

    /**
     * Pengakuan beban honor saat Ledger Entry honor dibuat (honor terakru).
     *
     * Beban = bruto honor. Kewajiban = utangnya ke penerima honor (neto)
     * ditambah PPh 21 yang dipotong untuk disetor ke negara.
     */
    public function recordBebanHonor(LedgerEntry $entry, ?string $userId = null): ?JurnalUmum
    {
        $bruto = (float) $entry->nominal_bruto;
        if ($bruto <= 0) {
            return null;
        }

        $lembagaId = $this->lembagaIdOf($entry);

        $existing = $this->journals->existingJurnal(self::REF_BEBAN_HONOR, $entry->id, $lembagaId);
        if ($existing) {
            return $existing;
        }

        $pph = (float) $entry->potongan_pph;
        $ppn = (float) $entry->potongan_ppn;

        $kodeBeban = self::COA_BEBAN_HONOR[$entry->tipe] ?? MasterCoaDaftar::kodeBebanHonor($entry->tipe);
        $beban = $this->journals->getCoaByKode($kodeBeban, $lembagaId)
            ?? $this->firstCoaByJenis(Coa::JENIS_BEBAN, $lembagaId);
        $utangHonor = $this->resolver()->utangHonor($entry->tipe, $lembagaId)
            ?? $this->journals->getCoaByKode(self::COA_UTANG_HONOR, $lembagaId);

        if (! $beban || ! $utangHonor) {
            Log::warning('akrual.beban_honor.gagal', [
                'ledger_entry_id' => $entry->id,
                'reason' => 'COA beban honor atau utang honor tidak ditemukan',
                'beban_coa_id' => $beban?->id,
                'utang_honor_coa_id' => $utangHonor?->id,
            ]);

            throw new JurnalAkrualException(
                'Jurnal akrual beban honor tidak dapat dibuat. '
                .'Pastikan akun beban honor dan utang honor (302-305) tersedia dan aktif untuk lembaga ini.'
            );
        }

        // Utang ke penerima honor = bruto - PPh - PPN (nilainya sama dengan
        // nominal neto yang dibayarkan saat settlement).
        $utangPenerima = round($bruto - $pph - $ppn, 2);

        $details = [
            ['coa_id' => $beban->id, 'debit' => $bruto, 'kredit' => 0, 'keterangan' => $beban->nama],
            ['coa_id' => $utangHonor->id, 'debit' => 0, 'kredit' => $utangPenerima, 'keterangan' => 'Utang Honor'],
        ];

        if ($pph > 0) {
            $utangPph = $this->journals->getCoaByKode(self::COA_UTANG_PPH21, $lembagaId);
            if (! $utangPph) {
                Log::warning('akrual.beban_honor.gagal', [
                    'ledger_entry_id' => $entry->id,
                    'reason' => 'COA Utang PPh 21 tidak ditemukan',
                ]);

                throw new JurnalAkrualException(
                    'Jurnal akrual beban honor tidak dapat dibuat. '
                    .'Pastikan akun 309 (Utang PPh 21) tersedia dan aktif untuk lembaga ini.'
                );
            }
            $details[] = [
                'coa_id' => $utangPph->id, 'debit' => 0, 'kredit' => $pph,
                'keterangan' => 'Utang PPh 21',
            ];
        }

        if ($ppn > 0) {
            $utangPpn = $this->journals->getCoaByKode(self::COA_UTANG_PPN, $lembagaId);
            if (! $utangPpn) {
                Log::warning('akrual.beban_honor.gagal', [
                    'ledger_entry_id' => $entry->id,
                    'reason' => 'COA Utang PPN tidak ditemukan',
                ]);

                throw new JurnalAkrualException(
                    'Jurnal akrual beban honor tidak dapat dibuat. '
                    .'Pastikan akun 308 (PPN Keluaran) tersedia dan aktif untuk lembaga ini.'
                );
            }
            $details[] = [
                'coa_id' => $utangPpn->id, 'debit' => 0, 'kredit' => $ppn,
                'keterangan' => 'Utang PPN',
            ];
        }

        $tanggal = $entry->created_at ? Carbon::parse($entry->created_at) : now();
        $kategoriJenis = KategoriJurnal::JENIS_ADJUSTMENT;
        $keterangan = sprintf(
            'Pengakuan beban honor — %s',
            $this->keteranganHonor($entry),
        );

        return DB::transaction(function () use ($entry, $userId, $lembagaId, $tanggal, $kategoriJenis, $keterangan, $details) {
            $jurnal = $this->journals->createBalancedJurnal(
                tanggal: $tanggal,
                kategoriJenis: $kategoriJenis,
                keterangan: $keterangan,
                refType: self::REF_BEBAN_HONOR,
                refId: $entry->id,
                lembagaId: $lembagaId,
                userId: $userId,
                details: $details,
            );

            // Kewajiban PPh 21 di subledger lahir pada event yang sama
            // dengan pengakuan GL: satu event ekonomi, satu catatan di
            // kedua sisi. Baris subledger yang gagal membuat jurnal ikut
            // digulung — tidak boleh ada kewajiban di GL tanpa rincian
            // di subledger (ACC-07).
            $this->hutangPajak->sinkronkanDariAkrual($entry, $jurnal, $userId);

            return $jurnal;
        });
    }

    /**
     * Pembalik pengakuan beban honor — dipakai ketika entitlement honor
     * dicabut sebelum dibayar (ADR-08).
     *
     * Prinsip pembalikan:
     *   - sumber pembalikan adalah jurnal akrual ASLI (REF_BEBAN_HONOR untuk
     *     entry yang sama). Baris pembalik diturunkan dari detail jurnal
     *     asli: akun sama, sisi debit-kredit ditukar;
     *   - jurnal asli tidak pernah diedit, dihapus, atau dipakai ulang
     *     nomornya; pembalikan adalah jurnal baru;
     *   - tidak ada pergerakan kas. Entitlement yang dicabut belum pernah
     *     dibayar, jadi tidak ada yang perlu masuk atau keluar dari bank;
     *   - jurnal akrual yang menyentuh kewajiban pajak (309/308) TIDAK
     *     boleh dibalik di sini: pembalikan pajak butuh policy pajak yang
     *     belum disetujui (ACC-17/49/50/53 pending).
     *
     * Idempotent: entitlement yang sama tidak menghasilkan dua pembalikan.
     *
     * @throws JurnalAkrualException bila jurnal asli tidak ada/tidak valid,
     *                               periode asal sudah tertutup, atau akrual
     *                               menyentuh kewajiban pajak.
     */
    public function reverseBebanHonor(LedgerEntry $entry, ?string $userId = null, ?string $alasan = null): JurnalUmum
    {
        if (! $entry->isApHonor()) {
            throw new JurnalAkrualException(
                'Jurnal pembalik beban honor hanya boleh dibuat untuk entry AP honor.'
            );
        }

        $lembagaId = $this->lembagaIdOf($entry);
        if (! $lembagaId) {
            throw new JurnalAkrualException(
                'Konteks lembaga entry honor tidak dapat ditentukan, jurnal pembalik beban honor tidak dapat dibuat.'
            );
        }

        // Jurnal akrual atau pembalik yang tercatat untuk entry ini milik
        // tenant lain tidak boleh disentuh — pembalikan lintas tenant berarti
        // membalik buku besar lembaga lain.
        foreach ([self::REF_BEBAN_HONOR, self::REF_BEBAN_HONOR_REVERSAL] as $refType) {
            if ($this->jurnalMilikTenantLain($refType, $entry->id, $lembagaId)) {
                throw new JurnalAkrualException(
                    'Jurnal pembalik beban honor tidak dapat dibuat. '
                    .'Jurnal akrual beban honor untuk entry ini tercatat pada lembaga lain.'
                );
            }
        }

        // Sudah pernah dibalik — pembalikan kedua tidak dibuat, jurnal yang
        // sudah ada dikembalikan apa adanya (idempoten).
        $existing = $this->journals->existingJurnal(self::REF_BEBAN_HONOR_REVERSAL, $entry->id, $lembagaId);
        if ($existing) {
            return $existing;
        }

        $original = $this->journals->existingJurnal(self::REF_BEBAN_HONOR, $entry->id, $lembagaId);
        if (! $original) {
            Log::warning('akrual.beban_honor.reversal_tanpa_asli', [
                'ledger_entry_id' => $entry->id,
                'lembaga_id' => $lembagaId,
                'reason' => 'Jurnal akrual beban honor asli tidak ditemukan, pembalikan ditolak',
            ]);

            throw new JurnalAkrualException(
                'Jurnal pembalik beban honor tidak dapat dibuat. '
                .'Jurnal akrual beban honor asli untuk entry ini tidak ditemukan; '
                .'pembalikan ditolak sampai jurnal asal ditemukan atau diinvestigasi.'
            );
        }

        $detailPembalik = $this->susunDetailPembalikHonor($original, $lembagaId);

        // Pembalikan adalah koreksi atas pengakuan di periode asal, jadi
        // tanggalnya mengikuti jurnal akrual aslinya. Bila periode asal
        // sudah tertutup, koreksi periode tertutup DITOLAK (ADR-08) —
        // pembalikan tidak dipindahkan ke periode berjalan diam-diam.
        $tanggal = $original->tanggal ? Carbon::parse($original->tanggal) : now();
        if ($this->periodeTutup->isTutup($tanggal, $lembagaId)) {
            throw new JurnalAkrualException(
                'Jurnal pembalik beban honor tidak dapat dibuat. '
                .'Periode pengakuan beban honor asal sudah tertutup, sehingga koreksi periode tertutup ditolak.'
            );
        }

        $jurnal = $this->journals->createBalancedJurnal(
            tanggal: $tanggal,
            kategoriJenis: KategoriJurnal::JENIS_ADJUSTMENT,
            keterangan: sprintf(
                'Pembalik pengakuan beban honor — %s',
                $this->keteranganHonor($entry),
            ),
            refType: self::REF_BEBAN_HONOR_REVERSAL,
            refId: $entry->id,
            lembagaId: $lembagaId,
            userId: $userId,
            details: $detailPembalik,
            sumberTanggal: $alasan !== null ? 'pembatalan_entitlement: '.$alasan : 'pembatalan_entitlement',
        );

        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $userId,
            'aksi' => 'akrual.beban_honor.reversed',
            'target_type' => 'LedgerEntry',
            'target_id' => $entry->id,
            'data_sebelum' => [
                'jurnal_id' => $original->id,
                'jurnal_nomor' => $original->nomor,
                'tanggal' => $original->tanggal,
                'total_debit' => $original->total_debit,
                'total_kredit' => $original->total_kredit,
            ],
            'data_sesudah' => [
                'jurnal_id' => $jurnal->id,
                'jurnal_nomor' => $jurnal->nomor,
                'tanggal' => $jurnal->tanggal,
                'total_debit' => $jurnal->total_debit,
                'total_kredit' => $jurnal->total_kredit,
                'alasan' => $alasan,
            ],
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ?? 'system:AccrualJournalService',
            'lembaga_id' => $lembagaId,
        ]);

        return $jurnal;
    }

    /**
     * Susun baris detail pembalik beban honor dari detail jurnal akrual
     * asli: akun sama, sisi debit-kredit ditukar, nominal diteruskan
     * sebagai string desimal apa adanya (tanpa pembulatan di tangan).
     *
     * @return array<int, array{coa_id: string, debit: string, kredit: string, keterangan: string}>
     */
    private function susunDetailPembalikHonor(JurnalUmum $original, string $lembagaId): array
    {
        $details = $original->details()->orderBy('id')->get();

        if ($details->isEmpty()) {
            throw new JurnalAkrualException(
                'Jurnal pembalik beban honor tidak dapat dibuat. '
                .'Jurnal akrual beban honor asli tidak memiliki baris detail.'
            );
        }

        $totalDebit = Desimal::jumlah($details->map(fn ($d) => (string) $d->debit));
        $totalKredit = Desimal::jumlah($details->map(fn ($d) => (string) $d->kredit));

        if (! Desimal::samaDengan($totalDebit, $totalKredit)) {
            throw new JurnalAkrualException(
                'Jurnal pembalik beban honor tidak dapat dibuat. '
                .'Jurnal akrual beban honor asli tidak seimbang.'
            );
        }

        if (! Desimal::samaDengan($totalDebit, (string) $original->total_debit)
            || ! Desimal::samaDengan($totalKredit, (string) $original->total_kredit)) {
            throw new JurnalAkrualException(
                'Jurnal pembalik beban honor tidak dapat dibuat. '
                .'Total header jurnal akrual beban honor asli tidak sama dengan total baris detailnya.'
            );
        }

        if (Desimal::bandingkan($totalDebit, Desimal::nol()) <= 0) {
            throw new JurnalAkrualException(
                'Jurnal pembalik beban honor tidak dapat dibuat. '
                .'Jurnal akrual beban honor asli memiliki nominal nol.'
            );
        }

        $coaIds = $details->pluck('coa_id')->unique()->values();
        $this->assertAkunPembalikHonorDapatDipakai($coaIds, $lembagaId);

        // Akun kewajiban pajak tidak boleh ikut dibalik: pembalikan
        // kewajiban pajak butuh policy pajak yang belum disetujui, dan
        // membalik GL pajak tanpa memperbarui subledger pajak meninggalkan
        // dua sisi yang bertentangan.
        $this->assertTidakMenyentuhKewajibanPajak($coaIds, $lembagaId);

        return $details->map(fn ($d) => [
            'coa_id' => $d->coa_id,
            'debit' => Desimal::dari((string) $d->kredit, 'kredit jurnal akrual asal'),
            'kredit' => Desimal::dari((string) $d->debit, 'debit jurnal akrual asal'),
            'keterangan' => 'Pembalik — '.($d->keterangan ?: 'Akrual beban honor'),
        ])->values()->all();
    }

    /**
     * Akun pada jurnal akrual honor asli harus ada, aktif, dan milik
     * lembaga yang sama.
     *
     * @param  Collection<int, string>  $coaIds
     */
    private function assertAkunPembalikHonorDapatDipakai(Collection $coaIds, string $lembagaId): void
    {
        $coas = Coa::withoutGlobalScope('lembaga')->whereIn('id', $coaIds->all())->get()->keyBy('id');

        foreach ($coaIds as $coaId) {
            $coa = $coas->get($coaId);

            if (! $coa) {
                throw new JurnalAkrualException(
                    'Jurnal pembalik beban honor tidak dapat dibuat. '
                    .'Akun pada jurnal akrual beban honor asli tidak ditemukan.'
                );
            }

            if (! $coa->is_aktif) {
                throw new JurnalAkrualException(sprintf(
                    'Jurnal pembalik beban honor tidak dapat dibuat. Akun %s (%s) tidak aktif.',
                    $coa->kode,
                    $coa->nama,
                ));
            }

            if (! $this->journals->milikLembaga($coa, $lembagaId)) {
                throw new JurnalAkrualException(sprintf(
                    'Jurnal pembalik beban honor tidak dapat dibuat. Akun %s (%s) bukan milik lembaga aktif.',
                    $coa->kode,
                    $coa->nama,
                ));
            }
        }
    }

    /**
     * Akun kewajiban pajak (Utang PPh 21 / Utang PPN) tidak boleh ikut
     * dibalik oleh pembalikan akrual honor.
     *
     * Policy pembatalan pajak belum disetujui (ACC-17/49/50/53 pending),
     * dan membalik sisi GL pajak tanpa menutup subledger hutang_pajak akan
     * meninggalkan dua sisi yang saling bertentangan.
     *
     * @param  Collection<int, string>  $coaIds
     */
    private function assertTidakMenyentuhKewajibanPajak(Collection $coaIds, string $lembagaId): void
    {
        $kodePajak = [self::COA_UTANG_PPH21, self::COA_UTANG_PPN];

        $terdampak = Coa::withoutGlobalScope('lembaga')
            ->whereIn('id', $coaIds->all())
            ->whereIn('kode', $kodePajak)
            ->get();

        if ($terdampak->isNotEmpty()) {
            Log::warning('akrual.beban_honor.reversal_berpajak_ditolak', [
                'lembaga_id' => $lembagaId,
                'kode' => $terdampak->pluck('kode')->all(),
                'reason' => 'Pembalikan akrual honor yang menyentuh kewajiban pajak belum punya policy',
            ]);

            throw new JurnalAkrualException(
                'Jurnal pembalik beban honor tidak dapat dibuat. '
                .'Pengakuan beban honor ini menghasilkan kewajiban pajak, dan pembatalan kewajiban pajak '
                .'belum memiliki policy akuntansi yang disetujui. Batalkan lewat jalur yang menangani pajak, '
                .'atau selesaikan policy pajak terlebih dahulu.'
            );
        }
    }

    /**
     * Keterangan jurnal beban honor — pakai nama penerima bila tersedia.
     */
    private function keteranganHonor(LedgerEntry $entry): string
    {
        $nama = $entry->detail['penerima_nama'] ?? null;
        $peran = match ($entry->tipe) {
            LedgerEntry::TIPE_AP_HONOR_SURVEIOR => 'Surveior',
            LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR => 'Verifikator',
            LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR => 'Rekomendator',
            default => 'Honor',
        };

        return $nama
            ? sprintf('%s — %s (bruto %s)', $peran, $nama, number_format((float) $entry->nominal_bruto, 0, ',', '.'))
            : sprintf('%s (bruto %s)', $peran, number_format((float) $entry->nominal_bruto, 0, ',', '.'));
    }

    /**
     * COA aktif pertama dengan jenis tertentu — fallback ketika kode
     * standar (mis. 702) tidak ada di lembaga tersebut.
     *
     * Akun kelompok (header) dan akun non-posting lain tidak pernah dipakai
     * sebagai fallback: fallback harus pos buku besar, bukan pengelompokan
     * laporan.
     */
    private function firstCoaByJenis(string $jenis, ?string $lembagaId): ?Coa
    {
        // Fallback jenis hanya boleh memakai akun lembaga sendiri atau
        // master bersama — akun lembaga lain tidak boleh dipakai.
        $q = Coa::withoutGlobalScope('lembaga')->aktif()->where('jenis', $jenis)
            ->whereNotIn('kode', MasterCoaDaftar::KODE_NON_POSTING);

        if ($lembagaId) {
            $coa = (clone $q)->where('lembaga_id', $lembagaId)->orderBy('kode')->first();
            if ($coa) {
                return $coa;
            }
        }

        return $q->whereNull('lembaga_id')->orderBy('kode')->first();
    }

    /**
     * Pasangan akun piutang usaha survei & akun pendapatan survei.
     *
     * Kode piutang & pendapatan bergantung jenis faskes yang disurvei
     * (puskesmas atau klinik), jadi invoice ikut dibawa ke resolusi akun.
     *
     * @return array{0: ?Coa, 1: ?Coa}
     */
    private function coaPendapatan(?string $lembagaId, ?Invoice $invoice = null): array
    {
        $jenisFaskes = $this->resolver()->jenisFaskesDariInvoice($invoice);

        $piutang = $this->resolver()->piutangSurvey($jenisFaskes, $lembagaId)
            ?? $this->journals->getCoaByKode(self::COA_PIUTANG_USAHA, $lembagaId);

        $pendapatan = $this->resolver()->pendapatanSurvey($jenisFaskes, $lembagaId)
            ?? $this->journals->getCoaByKode(self::COA_PENDAPATAN, $lembagaId)
            ?? $this->firstCoaByJenis(Coa::JENIS_PENDAPATAN, $lembagaId);

        return [$piutang, $pendapatan];
    }

    /**
     * ID lembaga pemilik dokumen. Relasi siklus dimuat eksplisit —
     * lazy loading dimatikan di environment non-produksi.
     */
    private function lembagaIdOf(Invoice|LedgerEntry $model): ?string
    {
        $siklus = $model->relationLoaded('siklus')
            ? $model->siklus
            : $model->siklus()->first();

        return $siklus?->lembaga_id;
    }

    // ─── Pemeriksa (untuk backfill idempotent) ─────────────────────────────

    public function sudahAdaJurnalPendapatan(Invoice $invoice): bool
    {
        return $this->journals->existingJurnal(
            self::REF_PENDAPATAN_INVOICE,
            $invoice->id,
            $this->lembagaIdOf($invoice),
        ) !== null;
    }

    public function sudahAdaJurnalPembalikPendapatan(Invoice $invoice): bool
    {
        return $this->journals->existingJurnal(
            self::REF_PENDAPATAN_REVERSAL,
            $invoice->id,
            $this->lembagaIdOf($invoice),
        ) !== null;
    }

    public function sudahAdaJurnalBebanHonor(LedgerEntry $entry): bool
    {
        return $this->journals->existingJurnal(
            self::REF_BEBAN_HONOR,
            $entry->id,
            $this->lembagaIdOf($entry),
        ) !== null;
    }
}
