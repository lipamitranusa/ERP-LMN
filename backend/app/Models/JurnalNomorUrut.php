<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Counter persisten untuk urutan nomor jurnal (Batch B).
 *
 * Satu baris mewakili satu partisi sekuens:
 * (lembaga_id, prefix, tahun, bulan).
 *
 * Model ini sengaja TIDAK memakai scope `BelongsToLembaga`: counter
 * diakses dengan `lembaga_id` eksplisit (CLI rebuild, proses antrean,
 * dan service level tidak selalu punya session tenant aktif).
 */
class JurnalNomorUrut extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'jurnal_nomor_urut';

    protected $fillable = [
        'lembaga_id',
        'prefix',
        'tahun',
        'bulan',
        'nomor_urut',
    ];

    protected $casts = [
        'tahun' => 'integer',
        'bulan' => 'integer',
        'nomor_urut' => 'integer',
    ];

    public function lemma(): BelongsTo
    {
        return $this->belongsTo(Lembaga::class, 'lembaga_id', 'id');
    }
}
