<?php

namespace App\Services\Keuangan;

use App\Models\HutangPajak;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * HonorReconciliationService — rekonsiliasi GL ↔ honor (read-only).
 *
 * Dua sisi dibandingkan secara INDEPENDEN:
 *
 *   - sisi GL: jurnal_umum + jurnal_umum_detail yang sudah ter-posting
 *     (akrual honor, pembalik akrual, settlement honor);
 *   - sisi honor: entitlement (ledger_entries), request pembayaran
 *     (pembayaran_honor + detail), dan bukti pembayaran (jurnal
 *     settlement sebagai jejak kas keluar).
 *
 * Sisi honor tidak disalin dari GL: kalau semua sisi diambil dari jurnal,
 * ketidaksesuaian tidak akan pernah terlihat.
 *
 * Layanan ini hanya MEMBACA. Tidak ada jalur yang menulis apa pun — laporan
 * dijalankan berulang kali harus menghasilkan hasil yang sama persis.
 */
class HonorReconciliationService
{
    public const ISSUE_AKRUAL_TIDAK_ADA = 'akrual_tidak_ada';

    public const ISSUE_AKRUAL_GANDA = 'akrual_ganda';

    public const ISSUE_PEMBALIK_TANPA_ASLI = 'pembalik_tanpa_asli';

    public const ISSUE_ASLI_TANPA_PEMBALIK = 'asli_tanpa_pembalik';

    public const ISSUE_ENTITLEMENT_TIDAK_KONSISTEN = 'entitlement_tidak_konsisten';

    public const ISSUE_PEMBAYARAN_TANPA_JURNAL = 'pembayaran_tanpa_jurnal';

    public const ISSUE_JURNAL_TANPA_PEMBAYARAN = 'jurnal_tanpa_pembayaran';

    public const ISSUE_PAJAK_TIDAK_KONSISTEN = 'pajak_tidak_konsisten';

    public const ISSUE_KEPEMILIKAN_TIDAK_DIKETAHUI = 'kepemilikan_tidak_diketahui';

    /**
     * Jalankan rekonsiliasi untuk satu lembaga.
     *
     * @param  string|null  $lembagaId  tenant yang direkonsiliasi; null =
     *                                  pakai lembaga dari session
     * @return array{lembaga_id: string|null, as_of: string, ringkasan: array<string, int>, temuan: array<int, array<string, mixed>>}
     */
    public function rekonsiliasi(?string $lembagaId = null, ?string $asOf = null): array
    {
        $lembagaId = $lembagaId ?? session('lembaga_id');
        $asOf = $asOf ?? now()->toDateString();

        $temuan = [];

        $entries = $this->entriesHonor($lembagaId);
        $akrual = $this->jurnalPerRef(AccrualJournalService::REF_BEBAN_HONOR, $lembagaId);
        $pembalik = $this->jurnalPerRef(AccrualJournalService::REF_BEBAN_HONOR_REVERSAL, $lembagaId);
        $settlement = $this->jurnalPerRef(SettlementJournalService::REF_AP_HONOR_SETTLEMENT, $lembagaId);
        $settlementLama = $this->jurnalPerRef(SettlementJournalService::REF_AP_HONOR_REVERSAL, $lembagaId);

        // ── Sisi honor: entitlement, request pembayaran, bukti pembayaran ──
        $detailEntry = PembayaranHonorDetail::withoutGlobalScope('lembaga')
            ->whereIn('ledger_entry_id', $entries->keys())
            ->get();

        $pembayaran = PembayaranHonor::withoutGlobalScope('lembaga')
            ->whereIn('id', $detailEntry->pluck('pembayaran_honor_id')->unique())
            ->get()
            ->keyBy('id');

        $entryPembayaran = [];
        foreach ($detailEntry as $d) {
            $entryPembayaran[$d->ledger_entry_id][] = $d->pembayaran_honor_id;
        }

        foreach ($entries as $entryId => $entry) {
            $tenant = app(TaxProvenanceResolver::class)->tenantDariLedgerEntry($entryId);
            if (! $tenant) {
                $temuan[] = $this->temuan(self::ISSUE_KEPEMILIKAN_TIDAK_DIKETAHUI, [
                    'ledger_entry_id' => $entryId,
                    'pesan' => 'Kepemilikan lembaga entry honor tidak dapat dibuktikan dari siklusnya.',
                ]);

                continue;
            }

            if ($lembagaId !== null && (string) $tenant !== (string) $lembagaId) {
                continue;
            }

            $jumlahAkrual = $akrual[$entryId] ?? [];
            $jumlahPembalik = $pembalik[$entryId] ?? [];

            // Akrual hilang: honor diakui di subledger tapi tidak ada di GL.
            if ($jumlahAkrual === []) {
                $temuan[] = $this->temuan(self::ISSUE_AKRUAL_TIDAK_ADA, [
                    'ledger_entry_id' => $entryId,
                    'tipe' => $entry->tipe,
                    'nominal_bruto' => (string) $entry->nominal_bruto,
                    'pesan' => 'Entry honor tidak punya jurnal akrual beban honor di buku besar.',
                ]);
            }

            // Akrual ganda: dua pengakuan untuk satu entitlement.
            if (count($jumlahAkrual) > 1) {
                $temuan[] = $this->temuan(self::ISSUE_AKRUAL_GANDA, [
                    'ledger_entry_id' => $entryId,
                    'jurnal' => $jumlahAkrual,
                    'pesan' => 'Entry honor punya lebih dari satu jurnal akrual beban honor.',
                ]);
            }

            // Status entitlement harus cocok dengan jejak pembalikan.
            $dibatalkan = $entry->status_pembayaran === LedgerEntry::STATUS_DIBATALKAN;
            $punyaPembalik = $jumlahPembalik !== [];

            if ($dibatalkan && ! $punyaPembalik) {
                $temuan[] = $this->temuan(self::ISSUE_ENTITLEMENT_TIDAK_KONSISTEN, [
                    'ledger_entry_id' => $entryId,
                    'status_pembayaran' => $entry->status_pembayaran,
                    'pesan' => 'Entitlement berstatus dibatalkan tapi tidak punya jurnal pembalik akrual.',
                ]);
            }

            if (! $dibatalkan && $punyaPembalik) {
                $temuan[] = $this->temuan(self::ISSUE_ENTITLEMENT_TIDAK_KONSISTEN, [
                    'ledger_entry_id' => $entryId,
                    'status_pembayaran' => $entry->status_pembayaran,
                    'jurnal_pembalik' => $jumlahPembalik,
                    'pesan' => 'Entitlement punya jurnal pembalik akrual tapi statusnya bukan "dibatalkan".',
                ]);
            }

            // Pembayaran pada entry: apakah bukti kas keluar-nya ada?
            foreach ($entryPembayaran[$entryId] ?? [] as $pembayaranId) {
                $p = $pembayaran->get($pembayaranId);
                if (! $p) {
                    continue;
                }

                $adaSettlement = isset($settlement[$pembayaranId]);
                $adaJurnalLama = isset($settlementLama[$pembayaranId]);

                if ($p->status === PembayaranHonor::STATUS_DISETUJUI && ! $adaSettlement && ! $adaJurnalLama) {
                    $temuan[] = $this->temuan(self::ISSUE_PEMBAYARAN_TANPA_JURNAL, [
                        'ledger_entry_id' => $entryId,
                        'pembayaran_id' => $pembayaranId,
                        'nomor_pembayaran' => $p->nomor_pembayaran,
                        'pesan' => 'Pembayaran honor disetujui tapi jurnal settlement-nya belum ada: akuntansi belum lengkap.',
                    ]);
                }

                if ($p->status === PembayaranHonor::STATUS_DIBATALKAN && ($adaSettlement || $adaJurnalLama)) {
                    $temuan[] = $this->temuan(self::ISSUE_JURNAL_TANPA_PEMBAYARAN, [
                        'ledger_entry_id' => $entryId,
                        'pembayaran_id' => $pembayaranId,
                        'nomor_pembayaran' => $p->nomor_pembayaran,
                        'pesan' => 'Pembayaran honor dibatalkan tapi jurnal settlement-nya masih ada.',
                    ]);
                }
            }

            // Pajak: nilai di subledger harus sama dengan kredit pajak di GL.
            $temuan = array_merge($temuan, $this->cekPajak($entry, $jumlahAkrual));
        }

        // ── Sisi GL: jurnal settlement tanpa pembayaran yang cocok ──────────
        foreach ($settlement as $pembayaranId => $jurnalIds) {
            $p = $pembayaran->get($pembayaranId);
            if (! $p) {
                $temuan[] = $this->temuan(self::ISSUE_JURNAL_TANPA_PEMBAYARAN, [
                    'pembayaran_id' => $pembayaranId,
                    'jurnal' => $jurnalIds,
                    'pesan' => 'Jurnal settlement honor tidak punya request pembayaran yang cocok.',
                ]);

                continue;
            }

            if ($p->status !== PembayaranHonor::STATUS_DISETUJUI) {
                $temuan[] = $this->temuan(self::ISSUE_JURNAL_TANPA_PEMBAYARAN, [
                    'pembayaran_id' => $pembayaranId,
                    'nomor_pembayaran' => $p->nomor_pembayaran,
                    'status_request' => $p->status,
                    'pesan' => 'Jurnal settlement honor ada, tetapi request pembayarannya bukan status disetujui.',
                ]);
            }
        }

        // Pembalik entitlement tanpa jurnal akrual asli.
        foreach ($pembalik as $entryId => $jurnalIds) {
            if (($akrual[$entryId] ?? []) === []) {
                $temuan[] = $this->temuan(self::ISSUE_PEMBALIK_TANPA_ASLI, [
                    'ledger_entry_id' => $entryId,
                    'jurnal' => $jurnalIds,
                    'pesan' => 'Jurnal pembalik akrual honor ada, tapi jurnal akrual aslinya tidak ditemukan.',
                ]);
            }
        }

        $ringkasan = [];
        foreach ($temuan as $t) {
            $ringkasan[$t['kode']] = ($ringkasan[$t['kode']] ?? 0) + 1;
        }
        ksort($ringkasan);

        return [
            'lembaga_id' => $lembagaId,
            'as_of' => $asOf,
            'ringkasan' => $ringkasan,
            'temuan' => $temuan,
        ];
    }

    /**
     * Entry honor milik satu lembaga.
     *
     * @return Collection<string, LedgerEntry>
     */
    private function entriesHonor(?string $lembagaId): Collection
    {
        $query = LedgerEntry::withoutGlobalScope('lembaga')
            ->whereIn('tipe', [
                LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
                LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
                LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
            ]);

        if ($lembagaId) {
            $query->whereHas('siklus', fn ($s) => $s->where('lembaga_id', $lembagaId));
        }

        return $query->get()->keyBy('id');
    }

    /**
     * Jurnal untuk satu ref_type, dikelompokkan per ref_id.
     *
     * @return array<string, array<int, string>> ref_id → daftar id jurnal
     */
    private function jurnalPerRef(string $refType, ?string $lembagaId): array
    {
        $query = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', $refType);

        if ($lembagaId) {
            $query->where('lembaga_id', $lembagaId);
        }

        $result = [];
        foreach ($query->get(['id', 'ref_id']) as $jurnal) {
            $result[(string) $jurnal->ref_id][] = (string) $jurnal->id;
        }

        return $result;
    }

    /**
     * Cocokkan nilai pajak di subledger dengan kredit pajak pada jurnal
     * akrual.
     *
     * @param  array<int, string>  $jurnalIds
     * @return array<int, array<string, mixed>>
     */
    private function cekPajak(LedgerEntry $entry, array $jurnalIds): array
    {
        $hutang = HutangPajak::withoutGlobalScope('lembaga')
            ->where('ledger_entry_id', $entry->id)
            ->get();

        if ($hutang->isEmpty()) {
            return [];
        }

        $totalSubledger = Desimal::jumlah($hutang->map(fn ($h) => (string) $h->jumlah_pajak));

        $kreditPajak = '0.00';
        if ($jurnalIds !== []) {
            $kreditPajak = Desimal::jumlah(
                DB::table('jurnal_umum_detail')
                    ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
                    ->whereIn('jurnal_umum.id', $jurnalIds)
                    ->whereIn('jurnal_umum_detail.coa_id', $this->coaIdKewajibanPajak())
                    ->selectRaw('COALESCE(SUM(jurnal_umum_detail.kredit), 0) as k')
                    ->pluck('k')
            );
        }

        if (Desimal::samaDengan($totalSubledger, $kreditPajak)) {
            return [];
        }

        return [$this->temuan(self::ISSUE_PAJAK_TIDAK_KONSISTEN, [
            'ledger_entry_id' => $entry->id,
            'pajak_subledger' => $totalSubledger,
            'pajak_gl' => $kreditPajak,
            'pesan' => 'Nilai kewajiban PPh 21 di subledger tidak sama dengan kredit pajak pada jurnal akrual.',
        ])];
    }

    /**
     * Id akun kewajiban pajak (Utang PPh 21 / Utang PPN) untuk seluruh lembaga.
     *
     * @return array<int, string>
     */
    private function coaIdKewajibanPajak(): array
    {
        return DB::table('coa')
            ->whereIn('kode', [
                SettlementJournalService::COA_UTANG_PPH21,
                AccrualJournalService::COA_UTANG_PPN,
            ])
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function temuan(string $kode, array $data): array
    {
        return array_merge(['kode' => $kode], $data);
    }
}
