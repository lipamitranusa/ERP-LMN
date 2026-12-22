<?php

namespace App\Models;

use App\Exceptions\CustomerCreditException;
use App\Traits\BelongsToLembaga;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Header saldo kewajiban kredit pelanggan — satu baris per pelanggan per tenant.
 *
 * `saldo` pada baris ini adalah **cache**, bukan sumber kebenaran. Sumber
 * kebenaran adalah jumlah bertanda dari seluruh mutasi yang sudah diposting
 * (`customer_credit_mutation`). Cache disimpan supaya daftar saldo pelanggan
 * tidak perlu menjumlahkan seluruh mutasi setiap kali dibuka, tetapi
 * selisih antara keduanya harus dilaporkan oleh rekonsiliasi — bukan
 * ditimpa.
 *
 * `faskes_id` yang NULL berarti dana **belum teridentifikasi**. Jalur dana
 * belum teridentifikasi masih BLOCKED (kode akunnya belum diputuskan), jadi
 * baris seperti itu tidak boleh dibuat oleh layanan mana pun saat ini.
 */
class CustomerCredit extends Model
{
    use BelongsToLembaga, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'customer_credit';

    public const STATUS_AKTIF = 'aktif';

    public const STATUS_NOL = 'nol';

    public const STATUS_BELUM_TERIDENTIFIKASI = 'belum_teridentifikasi';

    public const STATUS_DITUTUP = 'ditutup';

    /**
     * Kolom yang boleh diisi lewat mass-assignment.
     *
     * `saldo` **tidak** ada di sini: saldo hanya boleh diubah oleh
     * `CustomerCreditPostingService` yang menulisnya secara eksplisit
     * sebagai bagian dari satu transaksi yang sama dengan mutasinya.
     */
    protected $fillable = [
        'faskes_id',
        'no_referensi',
        'kode_pajak',
        'nama_pelanggan',
    ];

    protected $casts = [
        'saldo' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        // Tenant harus selalu disebutkan eksplisit. Bila session tidak punya
        // lemma dan pemanggil lupa mengisinya, baris tidak boleh dibuat
        // tanpa identitas tenant.
        static::creating(function (self $model): void {
            if (empty($model->lembaga_id)) {
                throw new CustomerCreditException(
                    'Customer credit wajib memiliki identitas tenant (lembaga_id) yang disebutkan eksplisit.'
                );
            }
        });
    }

    public function faskes(): BelongsTo
    {
        return $this->belongsTo(Faskes::class, 'faskes_id');
    }

    public function mutations(): HasMany
    {
        return $this->hasMany(CustomerCreditMutation::class, 'customer_credit_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(CustomerCreditReservation::class, 'customer_credit_id');
    }

    /**
     * Apakah baris ini mewakili dana yang belum teridentifikasi.
     */
    public function isBelumTeridentifikasi(): bool
    {
        return $this->faskes_id === null
            || $this->status === self::STATUS_BELUM_TERIDENTIFIKASI;
    }
}
