<?php

namespace App\Models;

use App\Services\Keuangan\JurnalAmount;
use App\Traits\BelongsToLembaga;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class JurnalUmum extends Model
{
    use BelongsToLembaga, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'jurnal_umum';

    protected $fillable = [
        'nomor',
        'tanggal',
        'kategori_id',
        'keterangan',
        'ref_type',
        'ref_id',
        'total_debit',
        'total_kredit',
        'path_lampiran',
        'dibuat_oleh',
        'lembaga_id',
    ];

    protected $casts = [
        'tanggal' => 'date',
        'total_debit' => 'decimal:2',
        'total_kredit' => 'decimal:2',
    ];

    public function kategori(): BelongsTo
    {
        return $this->belongsTo(KategoriJurnal::class, 'kategori_id');
    }

    public function details(): HasMany
    {
        return $this->hasMany(JurnalUmumDetail::class, 'jurnal_umum_id');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(AkunPengguna::class, 'dibuat_oleh');
    }

    /**
     * Jurnal dianggap seimbang bila:
     *   - total_debit header = total_kredit header, dan
     *   - jumlah baris detail = total header (keduanya sisi).
     *
     * Memeriksa detail penting karena header bisa saja tersimpan seimbang
     * sementara baris detailnya berbeda — jurnal seperti itu memalsukan
     * neraca saldo.
     */
    public function isBalanced(): bool
    {
        if (! JurnalAmount::seimbang((float) $this->total_debit, (float) $this->total_kredit)) {
            return false;
        }

        $detail = DB::table('jurnal_umum_detail')
            ->where('jurnal_umum_id', $this->id)
            ->selectRaw('COALESCE(SUM(debit), 0) as d, COALESCE(SUM(kredit), 0) as k')
            ->first();

        return JurnalAmount::seimbang((float) $detail->d, (float) $this->total_debit)
            && JurnalAmount::seimbang((float) $detail->k, (float) $this->total_kredit);
    }
}
