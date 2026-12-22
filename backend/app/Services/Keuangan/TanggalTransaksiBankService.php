<?php

namespace App\Services\Keuangan;

use App\Exceptions\TanggalTransaksiBankException;
use App\Models\AuditTrail;
use App\Models\BuktiPembayaran;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * TanggalTransaksiBankService — dasar tanggal akuntansi untuk arus kas
 * (ADR-15).
 *
 * ## Prinsip
 *
 * Tanggal akuntansi arus kas adalah **tanggal transaksi bank yang
 * terverifikasi** — rekening koran atau bukti transfer yang sudah
 * dicocokkan. Bukan tanggal hari ini, bukan tanggal unggah bukti, dan bukan
 * stempel waktu verifikasi.
 *
 * Karena `bukti_pembayaran` belum punya kolom tanggal transaksi bank
 * (usulan migrasi M-10, belum diotorisasi), tanggal yang terverifikasi
 * disimpan sebagai **bukti durable di `audit_trail`** — ledger operasi yang
 * sudah dipakai C.2B untuk jejak refund. Jejak ini append-only, ter-scope
 * tenant, dan bertahan ketika proses mati.
 *
 * ## Bukti yang dipakai
 *
 * | Sumber | Kapan dicatat |
 * | --- | --- |
 * | `rekonsiliasi_bank` | Finance mencocokkan mutasi rekening lalu mencatat tanggal transaksi |
 * | `gateway_settlement` | Notifikasi penyedia memuat waktu settlement/transaksi |
 * | `konfirmasi_penyedia` | Penyedia mengonfirmasi pengembalian dana |
 *
 * ## Fail-closed
 *
 *   - Tanggal di masa depan **ditolak** — bukti transaksi di masa depan tidak
 *     didukung sumber mana pun.
 *   - Dua tanggal yang berbeda untuk satu bukti **ditolak** — bukti yang
 *     bertentangan tidak boleh dipilih diam-diam.
 *   - Tanggal tanpa sumber (provenance) **ditolak** — tanggal tanpa asal
 *     usul tidak bisa diaudit.
 *
 * ## Fallback
 *
 * Kalau belum ada tanggal transaksi bank yang terverifikasi, jalur yang
 * sudah berjalan sebelumnya (stempel verifikasi bukti) tetap dipakai —
 * dengan sumber dicatat eksplisit sebagai `stempel_verifikasi_bukti` supaya
 * bedanya dari tanggal yang benar-benar terverifikasi tetap terlihat di jejak
 * audit. Cut-off kas yang benar (rekening koran) belum tersedia di sistem —
 * ini gap yang tercatat di ACC-22/ACC-52 dan usulan M-10.
 */
class TanggalTransaksiBankService
{
    /** Jejak tanggal transaksi bank yang terverifikasi. */
    public const AKSI_TERVERIFIKASI = 'transaksi_bank.tanggal_terverifikasi';

    /** Tanggal diambil dari mutasi rekening yang dicocokkan finance. */
    public const SUMBER_REKONSILIASI_BANK = 'rekonsiliasi_bank';

    /** Tanggal diambil dari notifikasi penyedia pembayaran. */
    public const SUMBER_GATEWAY = 'gateway_settlement';

    /** Tanggal diambil dari konfirmasi penyedia saat pengembalian dana. */
    public const SUMBER_KONFIRMASI_PENYEDIA = 'konfirmasi_penyedia';

    /**
     * Tanggal fallback: stempel waktu verifikasi bukti.
     *
     * Bukan tanggal transaksi bank — hanya dipakai kalau tidak ada tanggal
     * transaksi bank yang terverifikasi.
     */
    public const SUMBER_STEMPEL_VERIFIKASI = 'stempel_verifikasi_bukti';

    /** Target type untuk bukti pembayaran. */
    public const TARGET_BUKTI = 'bukti_pembayaran';

    /**
     * Catat tanggal transaksi bank yang terverifikasi.
     *
     * Pemanggilan dengan tanggal yang sama untuk target yang sama bersifat
     * idempoten — notifikasi penyedia yang terkirim ulang tidak menghasilkan
     * jejak ganda. Tanggal yang **berbeda** ditolak: dua bukti yang
     * bertentangan tidak boleh diam-diam memilih salah satu.
     *
     * @param  array<string, mixed>  $bukti  Rincian sumber (mis. nomor
     *                                       referensi, rekening sumber).
     *
     * @throws TanggalTransaksiBankException
     */
    public function catat(
        string $lembagaId,
        ?string $aktorId,
        string $targetType,
        string $targetId,
        Carbon $tanggal,
        string $sumber,
        array $bukti = [],
    ): void {
        if ($sumber === '') {
            throw new TanggalTransaksiBankException(
                'Tanggal transaksi bank harus punya sumber bukti yang jelas.'
            );
        }

        $tanggal = $this->normalisasi($tanggal);

        if ($tanggal->toDateString() > now()->toDateString()) {
            throw new TanggalTransaksiBankException(sprintf(
                'Tanggal transaksi bank %s berada di masa depan dan tidak didukung bukti mana pun.',
                $tanggal->toDateString(),
            ));
        }

        $tersimpan = $this->untuk($lembagaId, $targetType, $targetId);

        if ($tersimpan) {
            if ($tersimpan['tanggal']->toDateString() !== $tanggal->toDateString()) {
                throw new TanggalTransaksiBankException(sprintf(
                    'Bukti tanggal transaksi bank bertentangan untuk %s: %s (sumber %s) vs %s (sumber %s). '
                    .'Pencatatan ditolak sampai bukti yang bertentangan diselesaikan.',
                    $targetType,
                    $tersimpan['tanggal']->toDateString(),
                    $tersimpan['sumber'],
                    $tanggal->toDateString(),
                    $sumber,
                ));
            }

            // Tanggal sama → idempoten, tidak perlu jejak baru.
            return;
        }

        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $aktorId,
            'aksi' => self::AKSI_TERVERIFIKASI,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'data_sebelum' => null,
            'data_sesudah' => [
                'tanggal' => $tanggal->toDateString(),
                'sumber' => $sumber,
                ...$bukti,
            ],
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ?? 'system:TanggalTransaksiBankService',
            'lembaga_id' => $lembagaId,
            'created_at' => now(),
        ]);

        Log::info('transaksi_bank.tanggal_terverifikasi', [
            'lembaga_id' => $lembagaId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'tanggal' => $tanggal->toDateString(),
            'sumber' => $sumber,
        ]);
    }

    /**
     * Tanggal transaksi bank yang terverifikasi untuk satu target.
     *
     * @return array{tanggal: Carbon, sumber: string, tercatat_pada: Carbon|null}|null
     *
     * @throws TanggalTransaksiBankException bila ada bukti yang bertentangan
     */
    public function untuk(string $lembagaId, string $targetType, string $targetId): ?array
    {
        $catatan = AuditTrail::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('aksi', self::AKSI_TERVERIFIKASI)
            ->orderBy('created_at')
            ->get();

        if ($catatan->isEmpty()) {
            return null;
        }

        $tanggal = null;
        $sumber = null;
        $tercatatPada = null;

        foreach ($catatan as $baris) {
            $isi = $baris->data_sesudah ?? [];
            $tanggalBaris = $this->normalisasi($this->parseTanggal($isi['tanggal'] ?? null));

            if ($tanggal === null) {
                $tanggal = $tanggalBaris;
                $sumber = (string) ($isi['sumber'] ?? '');
                $tercatatPada = $baris->created_at;

                continue;
            }

            if ($tanggal->toDateString() !== $tanggalBaris->toDateString()) {
                throw new TanggalTransaksiBankException(sprintf(
                    'Bukti tanggal transaksi bank bertentangan untuk %s: %s vs %s. '
                    .'Pencatatan ditolak sampai bukti yang bertentangan diselesaikan.',
                    $targetType,
                    $tanggal->toDateString(),
                    $tanggalBaris->toDateString(),
                ));
            }
        }

        if ($tanggal === null) {
            return null;
        }

        return [
            'tanggal' => $tanggal,
            'sumber' => (string) $sumber,
            'tercatat_pada' => $tercatatPada,
        ];
    }

    /**
     * Tanggal akuntansi untuk jurnal settlement penerimaan kas.
     *
     * @return array{tanggal: Carbon, sumber: string, terverifikasi: bool}
     *
     * @throws TanggalTransaksiBankException
     */
    public function untukSettlement(BuktiPembayaran $bukti, ?string $lembagaId): array
    {
        return $this->untukSettlementId(
            (string) $bukti->id,
            $lembagaId,
            $bukti->tanggal_verifikasi,
            $bukti->tanggal_submit,
        );
    }

    /**
     * Tanggal akuntansi settlement berdasarkan identitas bukti.
     *
     * Dipakai juga oleh pemeriksaan kesiapan tutup buku, yang bekerja pada
     * baris mentah database tanpa memuat model bukti.
     *
     * @return array{tanggal: Carbon, sumber: string, terverifikasi: bool}
     *
     * @throws TanggalTransaksiBankException
     */
    public function untukSettlementId(
        string $buktiId,
        ?string $lembagaId,
        ?Carbon $tanggalVerifikasi = null,
        ?Carbon $tanggalSubmit = null,
    ): array {
        $lembagaId = $lembagaId ?: session('lembaga_id');

        if ($lembagaId) {
            $terverifikasi = $this->untuk($lembagaId, self::TARGET_BUKTI, $buktiId);

            if ($terverifikasi) {
                return [
                    'tanggal' => $terverifikasi['tanggal'],
                    'sumber' => $terverifikasi['sumber'],
                    'terverifikasi' => true,
                ];
            }
        }

        // Belum ada tanggal transaksi bank yang terverifikasi — pakai stempel
        // verifikasi bukti seperti sebelumnya, tapi sumbernya dicatat
        // eksplisit supaya bedanya tetap terlihat di jejak audit.
        $fallback = $tanggalVerifikasi ?? $tanggalSubmit;

        return [
            'tanggal' => $fallback
                ? $this->normalisasi(Carbon::parse($fallback))
                : now()->startOfDay(),
            'sumber' => self::SUMBER_STEMPEL_VERIFIKASI,
            'terverifikasi' => false,
        ];
    }

    /**
     * Baca tanggal dari bukti mentah (notifikasi penyedia, rekening koran).
     *
     * Offset waktu pada string **dihormati** — tanggal transaksi bank adalah
     * tanggal lokal bank, bukan tanggal UTC. Tanggal tanpa offset dibaca
     * memakai zona waktu aplikasi.
     */
    public function parseTanggal(?string $raw): ?Carbon
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($raw));
        } catch (\Throwable $e) {
            Log::warning('transaksi_bank.tanggal_tidak_baca', [
                'nilai' => $raw,
                'pesan' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function normalisasi(Carbon $tanggal): Carbon
    {
        return $tanggal->copy()->startOfDay();
    }
}
