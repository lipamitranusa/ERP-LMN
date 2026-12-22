<?php

namespace App\Models;

use App\Traits\BelongsToLembaga;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class KonfigurasiPenugasan extends Model
{
    use BelongsToLembaga;

    protected $table = 'konfigurasi_penugasan';

    public $timestamps = true;

    protected $fillable = ['lembaga_id', 'kunci', 'nilai', 'deskripsi'];

    /**
     * Query konfigurasi tanpa global scope 'lembaga' — helper ini selalu
     * menunjuk lemma secara eksplisit, jadi tidak boleh dibatasi session.
     */
    private static function unscoped(): Builder
    {
        return static::withoutGlobalScope('lembaga');
    }

    /**
     * Ambil nilai konfigurasi. Tanpa lembaga_id: cari row global
     * (lembaga_id NULL). Dengan lembaga_id: cari row per-lembaga
     * tersebut — fallback ke global jika tidak ada.
     */
    public static function value(string $kunci, ?string $lembagaId = null): ?string
    {
        $lembagaId ??= session('lembaga_id');

        // 1) Cari per-lembaga dulu (jika ada session lembaga)
        if ($lembagaId !== null) {
            $row = static::unscoped()
                ->where('kunci', $kunci)
                ->where('lembaga_id', $lembagaId)
                ->first();
            if ($row) {
                return $row->nilai;
            }
        }

        // 2) Fallback ke global (lembaga_id NULL)
        $row = static::unscoped()
            ->where('kunci', $kunci)
            ->whereNull('lembaga_id')
            ->first();

        return $row?->nilai;
    }

    /**
     * Nilai konfigurasi milik satu lembaga secara ketat — tanpa fallback
     * ke row global. Dipakai untuk pengaturan yang sifatnya per-lembaga
     * (mis. default reksa): nilai milik lembaga lain tidak boleh bocor.
     */
    public static function nilaiPerLembaga(string $kunci, ?string $lembagaId): ?string
    {
        if ($lembagaId === null) {
            return static::unscoped()->where('kunci', $kunci)->whereNull('lembaga_id')->value('nilai');
        }

        return static::unscoped()
            ->where('kunci', $kunci)
            ->where('lembaga_id', $lembagaId)
            ->value('nilai');
    }

    /**
     * Set/upsert nilai konfigurasi. Jika lembagaId null, set sebagai
     * global (lembaga_id NULL). Jika tidak, simpan per-lembaga.
     *
     * Pencarian row dibatasi persis pada lemma target — row milik lemma
     * lain tidak boleh ikut ter-update (menyMembuat setting satu lembaga
     * menimpa setting lembaga lain).
     */
    public static function set(string $kunci, ?string $nilai, ?string $lembagaId = null, ?string $deskripsi = null): void
    {
        $query = static::unscoped()->where('kunci', $kunci);
        if ($lembagaId === null) {
            $query->whereNull('lembaga_id');
        } else {
            $query->where('lembaga_id', $lembagaId);
        }

        $row = $query->first();

        if ($row) {
            $row->forceFill([
                'nilai' => $nilai,
                'lembaga_id' => $lembagaId,
                'deskripsi' => $deskripsi ?? $row->deskripsi,
            ])->save();
        } else {
            static::create([
                'kunci' => $kunci,
                'nilai' => $nilai,
                'lembaga_id' => $lembagaId,
                'deskripsi' => $deskripsi,
            ]);
        }
    }

    public const PERIOD_KEYS = ['batas_periode_aktif', 'batas_periode_nilai'];

    public static function periodSettings(string $lembagaId): array
    {
        $rows = static::unscoped()->whereIn('kunci', self::PERIOD_KEYS)
            ->where(fn ($q) => $q->whereNull('lembaga_id')->orWhere('lembaga_id', $lembagaId))
            ->get()->groupBy('kunci');
        $settings = [];
        foreach (self::PERIOD_KEYS as $key) {
            $options = $rows->get($key, collect());
            $row = $options->firstWhere('lembaga_id', $lembagaId) ?? $options->first();
            $valid = $key === 'batas_periode_aktif'
                ? in_array($row?->nilai, ['0', '1'], true)
                : filter_var($row?->nilai, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]) !== false;
            abort_unless($valid, 422, 'Konfigurasi batas periode belum tersedia atau tidak valid.');
            $settings[$key] = $row;
        }

        return $settings;
    }

    public static function boolValue(string $kunci, ?string $lembagaId = null): bool
    {
        return static::value($kunci, $lembagaId) === '1';
    }

    public static function intValue(string $kunci, int $default = 0, ?string $lembagaId = null): int
    {
        $v = static::value($kunci, $lembagaId);

        return $v !== null ? (int) $v : $default;
    }

    public static function allSettings(): array
    {
        return static::pluck('nilai', 'kunci')->all();
    }
}
