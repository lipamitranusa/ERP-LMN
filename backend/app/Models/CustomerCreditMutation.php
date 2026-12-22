<?php

namespace App\Models;

use App\Exceptions\CustomerCreditException;
use App\Traits\BelongsToLembaga;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mutasi kewajiban kredit pelanggan — **append-only**.
 *
 * Setiap mutasi yang sudah diposting adalah bukti keuangan: ia menunjuk
 * satu jurnal umum yang valid dan seimbang.
 *
 * - `tipe` = jenis pergerakan
 * - `arah` = arah pergerakan pada saldo pelanggan
 * - `nominal` = selalu positif; arah ditentukan oleh `arah`
 * - `saldo_sebelum` / `saldo_setelah` = potret saldo sebelum/sesudah
 * - `idempotency_key` = unik per tenant, mengidentifikasi peristiwa sumber
 * - `jurnal_umum_id` = jurnal yang membawa pergerakan (NOT NULL)
 *
 * Karena riwayat bersifat append-only, mutasi yang sudah diposting
 * **tidak boleh** diubah atau dihapus. Koreksi dibuat dengan mutasi
 * kompensasi (tipe `koreksi` / `pembatalan`), bukan dengan menulis ulang
 * riwayat.
 */
class CustomerCreditMutation extends Model
{
    use BelongsToLembaga, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'customer_credit_mutation';

    /** The table has no `updated_at` column. */
    public const UPDATED_AT = null;

    // ── Types of movement ─────────────────────────────────────────────
    public const TIPE_TERIMA = 'terima';

    public const TIPE_TAHAN = 'tahan';

    public const TIPE_ALOKASI = 'alokasi';

    public const TIPE_REFUND = 'refund';

    public const TIPE_KOREKSI = 'koreksi';

    public const TIPE_PEMBATALAN = 'pembatalan';

    // ── Directions ─────────────────────────────────────────────────────
    public const ARAH_TAMBAH = 'tambah';

    public const ARAH_KURANG = 'kurang';

    // ── Source events ──────────────────────────────────────────────────
    public const SOURCE_INVOICE = 'invoice';

    public const SOURCE_BUKTI_PEMBAYARAN = 'bukti_pembayaran';

    public const SOURCE_REFUND_REQUEST = 'refund_request';

    public const SOURCE_SETTLEMENT = 'settlement';

    public const SOURCE_KOREKSI = 'koreksi';

    /**
     * Peristiwa berasal dari eksekusi reservasi.
     *
     * `source_id` menunjuk id reservasinya. Pasangan
     * `(lembaga_id, source_type, source_id)` punya unique index, jadi
     * satu reservasi hanya bisa menghasilkan satu mutasi — tanpa perlu
     * kolom `reservation_id` baru.
     */
    public const SOURCE_RESERVASI = 'reservasi_alokasi';

    /**
     * Peristiwa berasal dari eksekusi reservasi **refund**.
     *
     * Nilai dipisah dari `reservasi_alokasi` supaya sumber mutasi di
     * database menjelaskan sendiri peristiwanya: pengembalian dana bukan
     * alokasi ke invoice lain. Aturan indexnya sama — `source_id` menunjuk
     * id reservasinya, jadi satu reservasi hanya bisa menghasilkan satu
     * mutasi.
     */
    public const SOURCE_RESERVASI_REFUND = 'reservasi_refund';

    /**
     * Columns that may be filled via mass-assignment.
     *
     * `saldo_sebelum`, `saldo_setelah`, `jurnal_umum_id`, `idempotency_key`
     * and `source_id` are written explicitly by
     * `CustomerCreditPostingService` inside one transaction. They are not
     * excluded here only because the service is the single writer; the
     * append-only guard below prevents any later tampering.
     */
    protected $fillable = [
        'customer_credit_id',
        'tipe',
        'arah',
        'nominal',
        'saldo_sebelum',
        'saldo_setelah',
        'idempotency_key',
        'source_type',
        'source_id',
        'invoice_id',
        'jurnal_umum_id',
        'disetujui_oleh',
        'disetujui_pada',
        'catatan',
    ];

    protected $casts = [
        'nominal' => 'decimal:2',
        'saldo_sebelum' => 'decimal:2',
        'saldo_setelah' => 'decimal:2',
        'disetujui_pada' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (empty($model->lembaga_id)) {
                throw new CustomerCreditException(
                    'Mutasi customer credit wajib memiliki identitas tenant (lembaga_id) yang disebutkan eksplisit.'
                );
            }
        });

        // Append-only: a posted mutation must not be modified.
        static::updating(function (self $model): void {
            throw new CustomerCreditException(
                'Mutasi customer credit yang sudah diposting tidak boleh diubah. '
                .'Koreksi dibuat lewat mutasi kompensasi (tipe koreksi atau pembatalan).'
            );
        });

        // Append-only: a posted mutation must not be deleted.
        static::deleting(function (self $model): void {
            throw new CustomerCreditException(
                'Mutasi customer credit yang sudah diposting tidak boleh dihapus. '
                .'Koreksi dibuat lewat mutasi kompensasi (tipe koreksi atau pembatalan).'
            );
        });
    }

    public function customerCredit(): BelongsTo
    {
        return $this->belongsTo(CustomerCredit::class, 'customer_credit_id');
    }

    public function jurnalUmum(): BelongsTo
    {
        return $this->belongsTo(JurnalUmum::class, 'jurnal_umum_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    /**
     * Signed amount of this mutation: positive for `tambah`, negative for
     * `kurang`.
     */
    public function nominalBertanda(): string
    {
        $nominal = (string) $this->nominal;

        return $this->arah === self::ARAH_KURANG ? '-'.$nominal : $nominal;
    }
}
