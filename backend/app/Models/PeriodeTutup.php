<?php

namespace App\Models;

use App\Traits\BelongsToLembaga;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PeriodeTutup — penanda satu bulan buku sudah ditutup (final).
 *
 * Satu baris mewakili satu bulan pada satu lembaga. Baris tidak dihapus
 * saat periode dibuka kembali; statusnya berubah ke STATUS_DIBUKA agar
 * riwayat reopen tetap tersimpan.
 */
class PeriodeTutup extends Model
{
    use BelongsToLembaga, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'periode_tutup';

    protected $fillable = [
        'lembaga_id',
        'tahun',
        'bulan',
        'status',
        'catatan',
        'ditutup_oleh',
        'ditutup_pada',
        'dibuka_oleh',
        'dibuka_pada',
        'alasan_buka',
    ];

    protected $casts = [
        'tahun' => 'integer',
        'bulan' => 'integer',
        'ditutup_pada' => 'datetime',
        'dibuka_pada' => 'datetime',
    ];

    public const STATUS_TERTUTUP = 'tertutup';

    public const STATUS_DIBUKA = 'dibuka';

    public function ditutupOleh(): BelongsTo
    {
        return $this->belongsTo(AkunPengguna::class, 'ditutup_oleh');
    }

    public function dibukaOleh(): BelongsTo
    {
        return $this->belongsTo(AkunPengguna::class, 'dibuka_oleh');
    }

    public function isTertutup(): bool
    {
        return $this->status === self::STATUS_TERTUTUP;
    }
}
