<?php

namespace App\Services\Keuangan;

use App\Exceptions\JurnalAkrualException;
use App\Models\AuditTrail;
use App\Models\HutangPajak;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * HonorEntitlementService — pembatalan entitlement honor (bukan pembatalan
 * request pembayaran).
 *
 * Dua operasi yang sering tertukar:
 *
 *   1. Pembatalan **request pembayaran** (`ApHonorService::cancelPayment`)
 *      — permintaan untuk membayar honor yang sah dibatalkan. Entitlement
 *      tetap berlaku: beban honor, utang honor, dan kewajiban pajak tetap
 *      tercatat di buku besar. Tidak ada pergerakan kas.
 *
 *   2. Pembatalan **entitlement** (layanan ini) — hak honor itu sendiri
 *      dicabut: mis. penerima tidak memenuhi syarat sehingga pengakuan
 *      dibatalkan. Jurnal akrual asli dibalik (Dr utang honor / Cr beban
 *      honor), tanpa pergerakan kas karena honor belum pernah dibayar.
 *
 * Yang TIDAK boleh dilakukan di sini:
 *   - membalikkan akrual honor yang sudah dibayar (pemulangan honor dibayar
 *     adalah alur refund/recovery, di luar lingkup Batch C.4);
 *   - membalikkan sisi pajak tanpa policy pembatalan pajak yang disetujui;
 *   - mengoreksi periode yang sudah tertutup;
 *   - menyentuh bank: pembatalan entitlement tidak pernah menghasilkan
 *     movements kas.
 *
 * Aturan kebuntuan (fail-closed): bila kondisi di atas tidak bisa dibuktikan
 * aman, operasi DITOLAK dan semua state tetap seperti semula.
 */
class HonorEntitlementService
{
    public function __construct(
        private AccrualJournalService $accrual,
        private SettlementJournalService $journals,
    ) {}

    /**
     * Batalkan entitlement honor yang belum dibayar.
     *
     * @return array{success: bool, error?: string, info?: string, entry?: LedgerEntry, jurnal?: JurnalUmum, state_awal?: string, state_baru?: string}
     */
    public function cancelEntitlement(LedgerEntry $entry, string $userId, string $alasan): array
    {
        if (! $entry->isApHonor()) {
            return ['success' => false, 'error' => 'Entry ini bukan entitlement AP honor.'];
        }

        $tenant = app(TaxProvenanceResolver::class)->tenantDariLedgerEntry($entry->id);
        if (! $tenant) {
            return ['success' => false, 'error' => 'Kepemilikan lembaganya entry honor tidak dapat dibuktikan.'];
        }

        // Otorisasi: entitas yang cancelling harus milik lembaga yang sama
        // dengan entry. Idempotensi dan konsistensi tenant bergantung pada
        // pemeriksaan ini, jadi tidak dilewati.
        $lembagaAktif = session('lembaga_id');
        if ($lembagaAktif !== null && (string) $lembagaAktif !== (string) $tenant) {
            Log::warning('honor.entitlement.cancel_tenant_lain', [
                'ledger_entry_id' => $entry->id,
                'tenant_entry' => $tenant,
                'tenant_aktor' => $lembagaAktif,
            ]);

            return ['success' => false, 'error' => 'Entitlement honor ini milik lembaga lain.'];
        }

        return DB::transaction(function () use ($entry, $userId, $alasan, $tenant) {
            // Kunci baris request pembayaran lebih dulu, baru entry honor.
            // Urutan ini sama dengan `ApHonorService::approvePayment()`
            // (request → entry), jadi dua jalur tidak saling menyalip.
            $detailIds = PembayaranHonorDetail::query()
                ->where('ledger_entry_id', $entry->id)
                ->pluck('pembayaran_honor_id')
                ->unique()
                ->sort()
                ->values();

            if ($detailIds->isNotEmpty()) {
                PembayaranHonor::whereIn('id', $detailIds->toArray())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }

            $entryBaru = LedgerEntry::withoutGlobalScope('lembaga')
                ->whereKey($entry->id)
                ->lockForUpdate()
                ->first();

            if (! $entryBaru) {
                return ['success' => false, 'error' => 'Entry honor tidak ditemukan.'];
            }

            $stateAwal = $entryBaru->status_pembayaran;

            // Sudah dibatalkan → operasi idempoten. Tidak ada jurnal baru.
            if ($entryBaru->isDibatalkan()) {
                return [
                    'success' => true,
                    'info' => 'Entitlement honor ini sudah dibatalkan sebelumnya.',
                    'entry' => $entryBaru,
                    'jurnal' => $this->reversalJurnal($entryBaru),
                    'state_awal' => $stateAwal,
                    'state_baru' => $stateAwal,
                ];
            }

            // Entitlement yang sudah dibayar (lunas) atau dibayar sebagian
            // tidak boleh dibatalkan: pemulangan honor yang sudah dibayar
            // adalah alur refund/recovery yang belum ada (ADR-08).
            //
            // Flag `status_pembayaran` dipertahankan sebagai penjaga
            // (kontrak yang sudah diuji), dan dilengkapi dengan bukti
            // yang lebih kuat: jurnal settlement (Bank Keluar) yang sudah
            // ter-commit. Jadi "sudah dibayar" di sini berarti flag
            // tersebut ATAU ada bukti kas keluar yang benar-benar
            // tercatat di buku besar.
            if ($entryBaru->isLunas() || $entryBaru->status_pembayaran === LedgerEntry::STATUS_SEBAGIAN) {
                return [
                    'success' => false,
                    'error' => 'Entitlement honor ini sudah dibayar, sehingga tidak boleh dibatalkan. '
                        .'Pembatalan honor yang sudah dibayar memerlukan alur pemulangan dana yang belum tersedia.',
                ];
            }

            if ($this->sudahDibayar($entryBaru)) {
                return [
                    'success' => false,
                    'error' => 'Entitlement honor ini sudah dibayar, sehingga tidak boleh dibatalkan. '
                        .'Pembatalan honor yang sudah dibayar memerlukan alur pemulangan dana yang belum tersedia.',
                ];
            }

            if ($entryBaru->status_pembayaran !== LedgerEntry::STATUS_BELUM_DIBAYAR) {
                return [
                    'success' => false,
                    'error' => 'Status entitlement honor ini ("'.$entryBaru->status_pembayaran.'") tidak bisa dibatalkan.',
                ];
            }

            if ($error = $this->cekPembayaranAktif($entryBaru)) {
                return ['success' => false, 'error' => $error];
            }

            if ($error = $this->cekPajakBelumBerpolicy($entryBaru)) {
                return ['success' => false, 'error' => $error];
            }

            $jurnalAsli = $this->journals->existingJurnal(
                AccrualJournalService::REF_BEBAN_HONOR,
                $entryBaru->id,
                (string) $tenant,
            );
            if (! $jurnalAsli) {
                return [
                    'success' => false,
                    'error' => 'Jurnal akrual beban honor asli untuk entitlement ini tidak ditemukan; '
                        .'pembatalan ditolak sampai jurnal asal ditemukan atau diinvestigasi.',
                ];
            }

            try {
                $jurnalPembalik = $this->accrual->reverseBebanHonor($entryBaru, $userId, $alasan);
            } catch (JurnalAkrualException $e) {
                Log::warning('honor.entitlement.cancel_ditolak', [
                    'ledger_entry_id' => $entryBaru->id,
                    'reason' => $e->getMessage(),
                ]);

                return ['success' => false, 'error' => $e->getMessage()];
            }

            $entryBaru->forceFill([
                'status_pembayaran' => LedgerEntry::STATUS_DIBATALKAN,
                'tanggal_dibayar' => null,
            ])->save();

            AuditTrail::create([
                'id' => (string) Str::uuid(),
                'aktor_id' => $userId,
                'aksi' => 'ap_honor.entitlement_cancelled',
                'target_type' => 'LedgerEntry',
                'target_id' => $entryBaru->id,
                'data_sebelum' => [
                    'status_pembayaran' => $stateAwal,
                    'tipe' => $entryBaru->tipe,
                    'nominal_bruto' => (string) $entryBaru->nominal_bruto,
                    'nominal_neto' => (string) $entryBaru->nominal_neto,
                ],
                'data_sesudah' => [
                    'status_pembayaran' => LedgerEntry::STATUS_DIBATALKAN,
                    'jurnal_akrual_id' => $jurnalAsli->id,
                    'jurnal_akrual_nomor' => $jurnalAsli->nomor,
                    'jurnal_pembalik_id' => $jurnalPembalik->id,
                    'jurnal_pembalik_nomor' => $jurnalPembalik->nomor,
                    'tanggal_jurnal' => $jurnalPembalik->tanggal,
                    'total_debit' => (string) $jurnalPembalik->total_debit,
                    'total_kredit' => (string) $jurnalPembalik->total_kredit,
                    'alasan' => $alasan,
                    'event_key' => 'entitlement_cancel:'.$entryBaru->id,
                    'idempotensi' => 'dibuat',
                ],
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent() ?? 'system:HonorEntitlementService',
                'lembaga_id' => (string) $tenant,
            ]);

            Log::info('honor.entitlement.cancelled', [
                'ledger_entry_id' => $entryBaru->id,
                'jurnal_pembalik' => $jurnalPembalik->nomor,
                'total' => (string) $jurnalPembalik->total_debit,
            ]);

            return [
                'success' => true,
                'entry' => $entryBaru->fresh(),
                'jurnal' => $jurnalPembalik,
                'state_awal' => $stateAwal,
                'state_baru' => LedgerEntry::STATUS_DIBATALKAN,
            ];
        });
    }

    /**
     * Entitlement honor sudah dicabut?
     *
     * Sumber kebenaran: status entry. Jurnal pembalik adalah buktinya,
     * tapi statuslah yang dipakai pembaca (daftar outstanding, pemilihan
     * entry untuk pembayaran).
     */
    public function entitlementDibatalkan(LedgerEntry $entry): bool
    {
        return $entry->isDibatalkan();
    }

    /**
     * Jurnal pembalik pengakuan beban honor untuk sebuah entry (null bila
     * belum pernah dibalik).
     */
    public function reversalJurnal(LedgerEntry $entry): ?JurnalUmum
    {
        return $this->journals->existingJurnal(
            AccrualJournalService::REF_BEBAN_HONOR_REVERSAL,
            $entry->id,
            null,
        );
    }

    /**
     * Entry honor yang sudah masuk request pembayaran aktif tidak boleh
     * dibatalkan: pembatalannya akan bertentangan dengan request yang
     * sedang berjalan (atau sudah disetujui).
     */
    /**
     * Apakah honor ini **sudah dibayar** — dibuktikan dari jurnal
     * settlement (Bank Keluar) yang sudah ter-commit.
     *
     * Flag `ledger_entries.status_pembayaran` tidak dipakai: flag itu
     * ditulis `lunas` sejak pembayaran **disetujui**, sehingga memakainya
     * berarti menganggap honor yang kasnya belum keluar sebagai sudah
     * dibayar. Pembatalan settlement sendiri sudah ditutup (Batch C.4),
     * jadi jurnal settlement yang ada berarti kas keluar tetap terjadi.
     */
    private function sudahDibayar(LedgerEntry $entry): bool
    {
        $pembayarans = PembayaranHonor::withoutGlobalScope('lembaga')
            ->whereHas('details', fn ($q) => $q->where('ledger_entry_id', $entry->id))
            ->get();

        foreach ($pembayarans as $pembayaran) {
            if ($pembayaran->status === PembayaranHonor::STATUS_DIBATALKAN) {
                continue;
            }

            $settlement = $this->journals->existingJurnal(
                SettlementJournalService::REF_AP_HONOR_SETTLEMENT,
                $pembayaran->id,
            );

            if ($settlement) {
                return true;
            }
        }

        return false;
    }

    private function cekPembayaranAktif(LedgerEntry $entry): ?string
    {
        $pembayarans = PembayaranHonor::withoutGlobalScope('lembaga')
            ->whereHas('details', fn ($q) => $q->where('ledger_entry_id', $entry->id))
            ->get();

        foreach ($pembayarans as $p) {
            if ($p->status === PembayaranHonor::STATUS_DIBATALKAN) {
                continue;
            }

            if ($p->status === PembayaranHonor::STATUS_DISETUJUI) {
                return 'Entitlement honor ini sudah disetujui pembayarannya, sehingga tidak boleh dibatalkan. '
                    .'Pembatalan honor yang sudah dibayar memerlukan alur pemulangan (refund) yang terpisah.';
            }

            return 'Entitlement honor ini sedang ada di request pembayaran aktif ('
                .$p->nomor_pembayaran.'). Batalkan request pembayarannya dulu.';
        }

        return null;
    }

    /**
     * Kewajiban pajak yang masih hidup untuk entry ini membuat pembatalan
     * tidak aman: sisi GL (Utang PPh 21) dan subledger (`hutang_pajak`)
     * haruscloses bersamaan, dan policy pembatalan pajak belum disetujui
     * (ACC-17/49/50/53 masih pending).
     */
    private function cekPajakBelumBerpolicy(LedgerEntry $entry): ?string
    {
        $hutang = HutangPajak::withoutGlobalScope('lembaga')
            ->where('ledger_entry_id', $entry->id)
            ->get();

        if ($hutang->isEmpty()) {
            return null;
        }

        $adaBelumDibayar = $hutang->contains(
            fn (HutangPajak $h) => $h->status !== HutangPajak::STATUS_DIBAYAR
        );

        if (! $adaBelumDibayar) {
            return null;
        }

        return 'Pengakuan honor ini menghasilkan kewajiban PPh 21 yang belum diselesaikan. '
            .'Pembatalan kewajiban pajak belum memiliki policy akuntansi yang disetujui, '
            .'sehingga pembatalan entitlement ditolak.';
    }
}
