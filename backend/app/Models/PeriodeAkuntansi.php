<?php

namespace App\Models;

use App\Traits\BelongsToLembaga;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PeriodeAkuntansi — master periode akuntansi per lembaga.
 *
 * Satu baris = satu bulan buku pada satu lembaga, beserta rentang
 * tanggalnya dan status pendaftaran master.
 *
 * Bedakan dengan `PeriodeTutup`:
 *   - `PeriodeAkuntansi` = master. Menjelaskan periode apa saja yang
 *     terdaftar dan boleh dipakai untuk pencatatan.
 *   - `PeriodeTutup` = catatan pembekuan. Satu-satunya sumber kebenaran
 *     apakah angka sebuah periode sudah "final".
 */
class PeriodeAkuntansi extends Model
{
    use BelongsToLembaga, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'periode_akuntansi';

    protected $fillable = [
        'lembaga_id',
        'tahun',
        'bulan',
        'tanggal_mulai',
        'tanggal_selesai',
        'status',
        'catatan',
        'dibuat_oleh',
    ];

    protected $casts = [
        'tahun' => 'integer',
        'bulan' => 'integer',
        'tanggal_mulai' => 'date',
        'tanggal_selesai' => 'date',
    ];

    /** Periode terdaftar di master dan boleh dipakai untuk pencatatan. */
    public const STATUS_TERDAFTAR = 'terdaftar';

    /** Periode dinonaktifkan dari master — pencatatan baru ditolak. */
    public const STATUS_NONAKTIF = 'nonaktif';

    public function dibuatOleh(): BelongsTo
    {
        return $this->belongsTo(AkunPengguna::class, 'dibuat_oleh');
    }

    public function isNonaktif(): bool
    {
        return $this->status === self::STATUS_NONAKTIF;
    }
}
