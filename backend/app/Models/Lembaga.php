<?php

namespace App\Models;

use App\Exceptions\JurnalKodePenomoranException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lembaga extends Model
{
    use HasFactory, HasUuids;

    /**
     * Panjang maksimum kode penomoran jurnal.
     */
    public const PANJANG_KODE_PENOMORAN = 12;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'lembaga';

    public $timestamps = false;

    protected $fillable = [
        'nama',
        'nama_pt',
        'alamat',
        'kota',
        'telepon',
        'email',
        'website',
        'nama_cp',
        'telepon_cp',
        'deskripsi',
        'logo_path',
        'status',
        'nama_pejabat',
        'jabatan_pejabat',
        'npwp',
        'kode_kpp',
        'alamat_pajak',
        'kota_pajak',
        'nama_pejabat_pajak',
        'jabatan_pejabat_pajak',
        'npwp_diverifikasi_at',
        'default_bank_coa_id',
        'no_rekening',
        'nama_bank',
        'atas_nama_rekening',
    ];

    protected $casts = [
        'npwp_diverifikasi_at' => 'datetime',
    ];

    protected $appends = ['logo_url'];

    /**
     * Penjaga immutabilitas kode penomoran jurnal di level Eloquent.
     *
     * Ini lapisan kedua: trigger database (migrasi
     * `add_kode_penomoran_jurnal_to_lembaga_table`) tetap menjadi
     * penjaga utama karena ia juga menutup jalur bypass lewat
     * query builder dan update massal.
     */
    protected static function booted(): void
    {
        // Tenant baru selalu memiliki kode penomoran jurnal: kode diturunkan
        // dari identifier tenant (UUID, immutable) sehingga perubahan nama
        // tidak memengaruhi nomor jurnal. Kode yang diberikan eksplisit
        // (mis. oleh operator) dipakai apa adanya.
        static::creating(function (Lembaga $lembaga): void {
            if (is_string($lembaga->kode_penomoran_jurnal) && trim($lembaga->kode_penomoran_jurnal) !== '') {
                return;
            }

            $lembaga->kode_penomoran_jurnal = static::usulkanKodePenomoranJurnal((string) $lembaga->id);
        });

        static::updating(function (Lembaga $lembaga): void {
            if (! $lembaga->isDirty('kode_penomoran_jurnal')) {
                return;
            }

            $asli = $lembaga->getOriginal('kode_penomoran_jurnal');

            if (is_string($asli) && $asli !== '') {
                throw new JurnalKodePenomoranException(
                    'Kode penomoran jurnal tidak dapat diubah setelah assignment.'
                );
            }
        });
    }

    /**
     * Normalisasi dan validasi kode penomoran jurnal.
     *
     * Aturan: huruf besar, tanpa spasi tepi, tanpa karakter pemisah
     * (`/`), tanpa karakter kontrol, maksimal 12 karakter, dan tidak
     * diawali tanda hubung/garis bawah.
     */
    public static function normalisasiKodePenomoranJurnal(string $kode): string
    {
        $kode = strtoupper(trim($kode));

        if (! preg_match('/^[A-Z0-9][A-Z0-9_-]{0,11}$/', $kode)) {
            throw new JurnalKodePenomoranException(
                'Kode penomoran jurnal tidak valid. Gunakan 1-12 karakter huruf/angka, tanpa spasi atau tanda pemisah.'
            );
        }

        return $kode;
    }

    /**
     * Assign kode penomoran jurnal untuk tenant ini.
     *
     * Kode hanya boleh diisi satu kali. Pemanggilan kedua dengan kode
     * yang sama bersifat no-op; dengan kode berbeda ditolak.
     */
    public function assignKodePenomoranJurnal(string $kode): void
    {
        $kode = static::normalisasiKodePenomoranJurnal($kode);
        $saatIni = $this->kode_penomoran_jurnal;

        if (is_string($saatIni) && $saatIni !== '') {
            if ($saatIni !== $kode) {
                throw new JurnalKodePenomoranException(
                    "Kode penomoran jurnal tenant {$this->id} sudah assigned ({$saatIni}) dan tidak dapat diubah."
                );
            }

            return;
        }

        $dipakai = static::query()
            ->where('kode_penomoran_jurnal', $kode)
            ->where('id', '!=', $this->getKey())
            ->exists();

        if ($dipakai) {
            throw new JurnalKodePenomoranException(
                "Kode penomoran jurnal {$kode} sudah dipakai tenant lain."
            );
        }

        $this->forceFill(['kode_penomoran_jurnal' => $kode])->save();
    }

    /**
     * Usulkan kode penomoran jurnal dari identifier tenant.
     *
     * Sumbernya adalah UUID ( immutable ), bukan nama tenant — sehingga
     * perubahan nama tidak memengaruhi nomor jurnal. Usulan hanya dipakai
     * saat tenant baru dibuat; tenant lama harus memakai pemetaan yang
     * disetujui operator (lihat `php artisan jurnal:kode propose`).
     */
    public static function usulkanKodePenomoranJurnal(string $id): string
    {
        $dasar = strtoupper(str_replace('-', '', $id));

        foreach ([8, 11] as $panjang) {
            $kandidat = 'L'.substr($dasar, -$panjang);

            if (strlen($kandidat) > self::PANJANG_KODE_PENOMORAN) {
                continue;
            }

            if (! static::query()->where('kode_penomoran_jurnal', $kandidat)->exists()) {
                return $kandidat;
            }
        }

        throw new JurnalKodePenomoranException(
            'Tidak dapat membuat kode penomoran jurnal unik dari identifier lembaga. Tetapkan kode secara manual.'
        );
    }

    public function getLogoUrlAttribute(): ?string
    {
        if (! $this->logo_path) {
            return null;
        }

        // Relative path so the browser uses the same origin/proxy as the API calls.
        // Vite proxy forwards /api/* to the Laravel backend.
        return "/api/master/lembaga/{$this->id}/logo";
    }

    public function siklusAkreditasi(): HasMany
    {
        return $this->hasMany(SiklusAkreditasi::class, 'lembaga_id');
    }

    public function jenisFaskes(): HasMany
    {
        return $this->hasMany(JenisFaskes::class, 'lembaga_id');
    }

    public function tenagaAhli(): HasMany
    {
        return $this->hasMany(TenagaAhli::class, 'lembaga_id');
    }

    public function akunPengguna(): HasMany
    {
        return $this->hasMany(AkunPengguna::class, 'lembaga_id');
    }

    public function masterBiayaTenagaAhli(): HasMany
    {
        return $this->hasMany(MasterBiayaTenagaAhli::class, 'lembaga_id');
    }

    public function konfigurasiPajak(): HasMany
    {
        return $this->hasMany(KonfigurasiPajak::class, 'lembaga_id');
    }

    public function biayaPerJenisFaskes(): HasMany
    {
        return $this->hasMany(BiayaPerJenisFaskes::class, 'lembaga_id');
    }

    public function coa(): HasMany
    {
        return $this->hasMany(Coa::class, 'lembaga_id');
    }

    public function kategoriJurnal(): HasMany
    {
        return $this->hasMany(KategoriJurnal::class, 'lembaga_id');
    }

    public function jurnalUmum(): HasMany
    {
        return $this->hasMany(JurnalUmum::class, 'lembaga_id');
    }

    public function jurnalNomorUrut(): HasMany
    {
        return $this->hasMany(JurnalNomorUrut::class, 'lembaga_id');
    }
}
