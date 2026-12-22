<?php

namespace App\Models;

use App\Exceptions\CustomerCreditException;
use App\Traits\BelongsToLembaga;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reservasi atas kewajiban kredit pelanggan — permintaan yang **belum**
 * menjadi mutasi.
 *
 * Reservasi berbeda dari mutasi: reservasi tidak pernah menyentuh saldo
 * terposting dan tidak pernah membuat jurnal. Yang dilakukan reservasi
 * hanya **mengunci** dana — dan berdasarkan keputusan Product Owner pada
 * Batch C.1B-M (Opsi A), dana baru terkunci ketika reservasi berstatus
 * `disetujui`. Jurnal lahir pada **eksekusi**, dalam satu transaksi
 * bersama pengurangan saldo.
 *
 * Batch C.1B **tidak** mengimplementasikan persetujuan maupun eksekusi
 * reservasi (§18). Model ini ada supaya skema M-7 punya padanan yang
 * jujur, dan supaya alur persetujuan berikutnya tidak perlu mengubah
 * skema.
 *
 * `reservasi_ref` menunjuk `refund_requests` bila reservasi dibuat untuk
 * pengembalian dana. Foreign key-nya sengaja ditunda ke Batch C.2 — kolom
 * tersebut tidak punya constraint database, dan penambahan constraint
 * adalah migrasi baru yang **tidak** diizinkan pada batch ini.
 */
class CustomerCreditReservation extends Model
{
    use BelongsToLembaga, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'customer_credit_reservation';

    // ── Types of reservation ───────────────────────────────────────────
    public const TIPE_ALOKASI = 'alokasi';

    public const TIPE_REFUND = 'refund';

    // ── Lifecycle ──────────────────────────────────────────────────────
    public const STATUS_MENUNGGU = 'menunggu';

    public const STATUS_DISETUJUI = 'disetujui';

    public const STATUS_DITOLAK = 'ditolak';

    public const STATUS_DIBATALKAN = 'dibatalkan';

    public const STATUS_DIEXECUTE = 'dieksekusi';

    // ── Evidence source ────────────────────────────────────────────────
    public const SUMBER_BUKTI_PEMBAYARAN = 'bukti_pembayaran';

    public const SUMBER_BUKTI_MUTASI_BANK = 'mutasi_bank';

    public const SUMBER_BUKTI_MANUAL = 'manual';

    protected $fillable = [
        'customer_credit_id',
        'tipe',
        'nominal',
        'status',
        'idempotency_key',
        'invoice_id',
        'reservasi_ref',
        'requested_by',
        'decided_by',
        'decided_at',
        'alasan',
        'sumber_bukti',
    ];

    protected $casts = [
        'nominal' => 'decimal:2',
        'decided_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (empty($model->lembaga_id)) {
                throw new CustomerCreditException(
                    'Reservasi customer credit wajib memiliki identitas tenant (lembaga_id) yang disebutkan eksplisit.'
                );
            }
        });
    }

    public function customerCredit(): BelongsTo
    {
        return $this->belongsTo(CustomerCredit::class, 'customer_credit_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    /**
     * Apakah reservasi ini mengunci dana.
     *
     * Hanya status `disetujui` yang mengunci (Opsi A). Reservasi `menunggu`
     * tidak menahan dana, dan reservasi yang sudah dieksekusi sudah
     * berubah menjadi mutasi.
     */
    public function mengunciDana(): bool
    {
        return $this->status === self::STATUS_DISETUJUI;
    }
}
