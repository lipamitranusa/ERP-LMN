<?php

namespace App\Services\Refund;

use App\Models\AuditTrail;
use Illuminate\Support\Str;

/**
 * Catatan operasi pengembalian dana yang bertahan ketika proses mati.
 *
 * ## Masalah yang dipecahkan
 *
 * Pengembalian dana punya dua sisi: uang keluar di penyedia pembayaran, dan
 * jurnal di database. Dua-duanya tidak bisa berada dalam satu transaksi,
 * karena panggilan ke penyedia terjadi **di luar** database. Kalau proses
 * mati di antara keduanya, database tidak tahu apa pun tentang uang yang
 * sudah keluar — dan percobaan ulang akan mengirim uang **dua kali**.
 *
 * Jejak dispatch yang ditulis di dalam transaksi ikut hilang bersama
 * transaksinya. Karena itu jejak percobaan ditulis di **transaksi sendiri**
 * yang sudah ter-commit, sebelum panggilan ke penyedia dilakukan.
 *
 * ## Status operasi
 *
 * ```
 *   (belum ada) ──mulai──▶ terbuka ──terkonfirmasi──▶ selesai
 *                            │
 *                            ├──gagal─────▶ boleh dicoba lagi
 *                            └──tidak pasti──▶ harus direkonsiliasi
 * ```
 *
 * `terbuka`, `tidak pasti`, dan `selesai` **menahan** percobaan berikutnya:
 * uang mungkin sudah keluar, dan mengulangi panggilan berarti dana keluar
 * dua kali. `gagal` melepas kunci karena uang dipastikan **tidak** keluar.
 *
 * ## Penomoran percobaan
 *
 * Setiap percobaan diberi nomor urut di dalam `data_sesudah.percobaan`.
 * Nomor inilah yang menentukan percobaan mana yang **terakhir** — bukan
 * `created_at`, yang hanya presisi detik dan bisa seri pada percobaan
 * beruntun.
 */
class RefundOperationLedger
{
    /** Percobaan dispatch dimulai. */
    public const AKSI_DIMULAI = 'refund.dispatch_started';

    /** Penyedia mengonfirmasi refund; jurnal ikut tercatat. */
    public const AKSI_TERKONFIRMASI = 'refund.dispatch_confirmed';

    /** Penyedia menolak dengan pasti; uang tidak keluar. */
    public const AKSI_GAGAL = 'refund.dispatch_failed';

    /** Hasil tidak diketahui; uang mungkin sudah keluar. */
    public const AKSI_TIDAK_PASTI = 'refund.dispatch_unknown';

    /** Percobaan tercatat, hasilnya belum diketahui. */
    public const STATUS_TERBUKA = 'terbuka';

    /** Refund selesai dan tercatat. */
    public const STATUS_SELESAI = 'selesai';

    /** Refund ditolak pasti; percobaan ulang aman. */
    public const STATUS_GAGAL = 'gagal';

    /** Hasil tidak diketahui; perlu rekonsiliasi manual. */
    public const STATUS_TIDAK_PASTI = 'tidak_pasti';

    /**
     * Status penyedia yang berarti refund **gagal pasti**.
     *
     * Status lain — `pending`, kosong, atau apa pun yang tidak dikenal —
     * berarti hasil belum diketahui, bukan berarti uang tidak keluar.
     */
    public const STATUS_GATEWAY_GAGAL_PASTI = [
        'failed',
        'denied',
        'rejected',
        'error',
        'cancelled',
        'canceled',
        'expired',
    ];

    /**
     * Status operasi terakhir untuk sebuah target.
     *
     * @return array{percobaan: int, status: string}|null null bila belum
     *                                                    ada percobaan
     */
    public function statusTerakhir(string $lembagaId, string $targetType, string $targetId): ?array
    {
        $catatan = AuditTrail::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->whereIn('aksi', [
                self::AKSI_DIMULAI,
                self::AKSI_TERKONFIRMASI,
                self::AKSI_GAGAL,
                self::AKSI_TIDAK_PASTI,
            ])
            ->get();

        $percobaan = [];

        foreach ($catatan as $baris) {
            $nomor = (int) (data_get($baris->data_sesudah, 'percobaan') ?? 0);

            if ($nomor < 1) {
                continue;
            }

            $percobaan[$nomor] ??= ['terminal' => null];

            if ($baris->aksi !== self::AKSI_DIMULAI) {
                $percobaan[$nomor]['terminal'] = (string) $baris->aksi;
            }
        }

        if ($percobaan === []) {
            return null;
        }

        $terakhir = max(array_keys($percobaan));

        $status = match ($percobaan[$terakhir]['terminal']) {
            self::AKSI_TERKONFIRMASI => self::STATUS_SELESAI,
            self::AKSI_GAGAL => self::STATUS_GAGAL,
            self::AKSI_TIDAK_PASTI => self::STATUS_TIDAK_PASTI,
            default => self::STATUS_TERBUKA,
        };

        return [
            'percobaan' => $terakhir,
            'status' => $status,
        ];
    }

    /**
     * Catat bahwa percobaan dispatch dimulai.
     *
     * Panggilan ini harus berada di **transaksi sendiri** yang sudah
     * ter-commit, sebelum penyedia dipanggil. Jejak inilah yang bertahan
     * ketika proses mati di tengah jalan.
     *
     * @param  array<string, mixed>  $data
     */
    public function catatMulai(
        string $lembagaId,
        ?string $aktorId,
        string $targetType,
        string $targetId,
        int $percobaan,
        array $data = [],
    ): void {
        $this->catat($lembagaId, $aktorId, self::AKSI_DIMULAI, $targetType, $targetId, [
            'percobaan' => $percobaan,
            ...$data,
        ]);
    }

    /**
     * Catat hasil percobaan dispatch.
     *
     * @param  array<string, mixed>  $data
     */
    public function catatHasil(
        string $lembagaId,
        ?string $aktorId,
        string $aksi,
        string $targetType,
        string $targetId,
        int $percobaan,
        array $data = [],
    ): void {
        $this->catat($lembagaId, $aktorId, $aksi, $targetType, $targetId, [
            'percobaan' => $percobaan,
            ...$data,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function catat(
        string $lembagaId,
        ?string $aktorId,
        string $aksi,
        string $targetType,
        string $targetId,
        array $data,
    ): void {
        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $aktorId,
            'aksi' => $aksi,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'data_sebelum' => null,
            'data_sesudah' => $data,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ?? 'system:RefundOperationLedger',
            'lembaga_id' => $lembagaId,
            'created_at' => now(),
        ]);
    }
}
