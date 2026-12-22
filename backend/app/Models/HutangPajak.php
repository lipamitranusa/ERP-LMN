<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * Kewajiban PPh 21 non-pegawai.
 *
 * Provenance
 * ----------
 * Kolom sumber (`ledger_entry_id`, `source_type`, `source_id`) dan kolom
 * tenant (`lembaga_id`) diisi oleh kode, bukan oleh pengguna. `catatan`
 * adalah catatan bebas milik pengguna — ia tidak pernah menjadi sumber
 * kebenaran ownership. Baris yang belum punya kolom eksplisit (legacy)
 * hanya dibaca lewat relasi yang sudah terbukti, dan konflik antara
 * sumber eksplisit dan sumber turunan diperlakukan fail-closed.
 */
class HutangPajak extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'hutang_pajak';

    public const STATUS_BELUM_DIBAYAR = 'belum_dibayar';

    public const STATUS_DIBAYAR = 'dibayar';

    public const JENIS_PPH21_BUKAN_PEGAWAI = 'pph21_bukan_pegawai';

    /**
     * Nilai `source_type` untuk kewajiban yang lahir saat pengakuan akrual.
     */
    public const SUMBER_AKRUAL = 'akrual_beban_honor';

    /**
     * Nilai `source_type` untuk kewajiban yang lahir dari siklus pembayaran
     * honor tanpa pengakuan akrual.
     */
    public const SUMBER_PEMBAYARAN = 'pembayaran_honor';

    /**
     * Klasifikasi untuk baris legacy yang tidak punya provenance eksplisit
     * maupun sumber yang bisa ditelusuri.
     */
    public const SUMBER_TANPA_PROVENANCE = 'legacy_tanpa_provenance';

    /**
     * Penanda provenance untuk kewajiban yang lahir saat akrual.
     *
     * Ini adalah **format legacy**: sebelum kolom sumber ada, sumber event
     * disimpan di kolom `catatan` dengan format yang bisa dibaca mesin.
     * Format ini hanya dipakai untuk membaca baris lama — penulisan baru
     * memakai kolom `ledger_entry_id`/`source_type`/`source_id`, dan
     * `catatan` kembali jadi catatan pengguna.
     */
    public const CATATAN_PROVENANCE_AKRUAL = 'provenance=akrual_beban_honor;ledger_entry_id=';

    /**
     * Offset (1-based) letak UUID pada `catatan` legacy.
     */
    public const OFFSET_UUID_LEGACY = 47;

    protected $fillable = [
        'id',
        'jenis_pajak',
        'nomor_pokok_wajib_pajak',
        'nama_wajib_pajak',
        'pembayaran_honor_id',
        'nomor_pembayaran',
        'tanggal_pembayaran_honor',
        'dpp',
        'tarif_persen',
        'jumlah_pajak',
        'status',
        'tanggal_jatuh_tempo',
        'tanggal_dibayar',
        'path_bukti_setor',
        'catatan',
        'dibuat_oleh',
        'disetujui_oleh',
        'disetujui_pada',
        'dibayar_oleh',
        'ledger_entry_id',
        'source_type',
        'source_id',
        'lembaga_id',
    ];

    protected $casts = [
        'tanggal_pembayaran_honor' => 'date',
        'tanggal_jatuh_tempo' => 'date',
        'tanggal_dibayar' => 'date',
        'disetujui_pada' => 'date',
        'dpp' => 'decimal:2',
        'tarif_persen' => 'decimal:2',
        'jumlah_pajak' => 'decimal:2',
    ];

    /**
     * Global scope per-lembaga.
     *
     * Baris baru disaring lewat kolom `lembaga_id` eksplisit. Baris legacy
     * (kolom tenant kosong) hanya boleh terlihat bila kepemilikannya bisa
     * dibuktikan lewat relasi yang sudah ada — pembayaran honor atau
     * penanda akrual pada `catatan` — dan tidak ada sumber yang menunjuk
     * lembaga lain. Konflik ownership berarti baris tersebut tidak
     * diatribusikan ke siapa pun, jadi tidak terlihat oleh siapa pun.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('lembaga', function (Builder $q) {
            $lembagaId = session('lembaga_id');
            if ($lembagaId === null) {
                return;
            }

            $q->where(function (Builder $luar) use ($lembagaId) {
                $luar->where(function (Builder $dalam) use ($lembagaId) {
                    $dalam->where('hutang_pajak.lembaga_id', $lembagaId)
                        ->orWhere(function (Builder $legacy) use ($lembagaId) {
                            $legacy->whereNull('hutang_pajak.lembaga_id')
                                ->whereNull('hutang_pajak.source_type')
                                ->where(function (Builder $bukti) use ($lembagaId) {
                                    $bukti->whereExists(self::subqueryTenantAkrual($lembagaId))
                                        ->orWhereExists(self::subqueryTenantPembayaran($lembagaId));
                                });
                        });
                })
                    // Konflik: begitu ada satu sumber yang menunjuk lembaga
                    // lain, baris ini tidak boleh diatribusikan ke lembaga manapun.
                    ->whereNotExists(self::subqueryTenantAkrualLain($lembagaId))
                    ->whereNotExists(self::subqueryTenantPembayaranLain($lembagaId));
            });
        });
    }

    /**
     * Tenant dari sumber akrual: `ledger_entries` → `siklus_akreditasi`.
     *
     * UUID sumber diambil dari kolom `ledger_entry_id`; untuk baris legacy
     * diambil dari penanda pada `catatan`.
     */
    private static function subqueryTenantAkrual(string $lembagaId): \Closure
    {
        return function (QueryBuilder $q) use ($lembagaId) {
            $q->select(DB::raw(1))
                ->from('ledger_entries')
                ->join('siklus_akreditasi', 'siklus_akreditasi.id', '=', 'ledger_entries.siklus_id')
                ->where('ledger_entries.id', '=', self::ekspresiEntryId())
                ->where('siklus_akreditasi.lembaga_id', '=', $lembagaId);
        };
    }

    private static function subqueryTenantPembayaran(string $lembagaId): \Closure
    {
        return function (QueryBuilder $q) use ($lembagaId) {
            $q->select(DB::raw(1))
                ->from('pembayaran_honor_detail')
                ->join('ledger_entries', 'ledger_entries.id', '=', 'pembayaran_honor_detail.ledger_entry_id')
                ->join('siklus_akreditasi', 'siklus_akreditasi.id', '=', 'ledger_entries.siklus_id')
                ->whereColumn('pembayaran_honor_detail.pembayaran_honor_id', 'hutang_pajak.pembayaran_honor_id')
                ->where('siklus_akreditasi.lembaga_id', '=', $lembagaId);
        };
    }

    private static function subqueryTenantAkrualLain(string $lembagaId): \Closure
    {
        return function (QueryBuilder $q) use ($lembagaId) {
            $q->select(DB::raw(1))
                ->from('ledger_entries')
                ->join('siklus_akreditasi', 'siklus_akreditasi.id', '=', 'ledger_entries.siklus_id')
                ->where('ledger_entries.id', '=', self::ekspresiEntryId())
                ->where('siklus_akreditasi.lembaga_id', '<>', $lembagaId);
        };
    }

    private static function subqueryTenantPembayaranLain(string $lembagaId): \Closure
    {
        return function (QueryBuilder $q) use ($lembagaId) {
            $q->select(DB::raw(1))
                ->from('pembayaran_honor_detail')
                ->join('ledger_entries', 'ledger_entries.id', '=', 'pembayaran_honor_detail.ledger_entry_id')
                ->join('siklus_akreditasi', 'siklus_akreditasi.id', '=', 'ledger_entries.siklus_id')
                ->whereColumn('pembayaran_honor_detail.pembayaran_honor_id', 'hutang_pajak.pembayaran_honor_id')
                ->where('siklus_akreditasi.lembaga_id', '<>', $lembagaId);
        };
    }

    /**
     * Ekspresi SQL untuk UUID sumber akrual.
     *
     * Kolom eksplisit selalu menang. Baris legacy memakai penanda pada
     * `catatan` — hanya bila `catatan` benar-benar diawali penanda itu,
     * sehingga catatan pengguna tidak pernah ditafsirkan sebagai provenance.
     *
     * Penanda disisipkan langsung ke SQL, bukan lewat binding: penandanya
     * konstanta program, dan binding di dalam subquery bisa membuat urutan
     * parameter tidak cocok dengan urutan tanda tanya di SQL.
     */
    private static function ekspresiEntryId(): Expression
    {
        $warisan = "CASE WHEN hutang_pajak.catatan LIKE '"
            .self::CATATAN_PROVENANCE_AKRUAL
            ."%' THEN SUBSTRING(hutang_pajak.catatan FROM "
            .self::OFFSET_UUID_LEGACY
            .' FOR 36) END';

        // PostgreSQL menyimpan `ledger_entry_id` sebagai uuid, sedangkan
        // warisan dari `catatan` bertipe text. `COALESCE` menuntut kedua
        // sisi bertipe sama, jadi ekspresi dikunci ke uuid. Baris yang
        // penandanya bukan uuid (mis. catatan rusak) tidak menghasilkan
        // nilai — bukan error.
        if (DB::connection()->getDriverName() === 'pgsql') {
            return DB::raw(
                'COALESCE(hutang_pajak.ledger_entry_id::text, '
                ."CASE WHEN hutang_pajak.catatan LIKE '"
                .self::CATATAN_PROVENANCE_AKRUAL
                ."%' AND SUBSTRING(hutang_pajak.catatan FROM "
                .self::OFFSET_UUID_LEGACY
                ." FOR 36) ~ '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$' "
                .'THEN SUBSTRING(hutang_pajak.catatan FROM '
                .self::OFFSET_UUID_LEGACY
                .' FOR 36) END)::uuid'
            );
        }

        return DB::raw('COALESCE(hutang_pajak.ledger_entry_id, '.$warisan.')');
    }

    /**
     * Ledger entry sumber kewajiban ini.
     *
     * Baris baru: kolom `ledger_entry_id`. Baris legacy: penanda pada
     * `catatan`, diambil 36 karakter pertama supaya catatan pengguna yang
     * menempel setelah penanda tidak ikut terbaca.
     */
    public function ledgerEntryIdSumber(): ?string
    {
        if (! empty($this->ledger_entry_id)) {
            return (string) $this->ledger_entry_id;
        }

        return self::ledgerEntryIdDariCatatan($this->catatan);
    }

    /**
     * UUID ledger entry dari penanda legacy pada `catatan`.
     */
    public static function ledgerEntryIdDariCatatan(?string $catatan): ?string
    {
        if (! $catatan || ! str_starts_with($catatan, self::CATATAN_PROVENANCE_AKRUAL)) {
            return null;
        }

        $sisa = substr($catatan, strlen(self::CATATAN_PROVENANCE_AKRUAL));
        $id = substr(trim($sisa), 0, 36);

        return preg_match(
            '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/',
            $id
        ) === 1 ? $id : null;
    }

    /**
     * Klasifikasi sumber kewajiban.
     *
     * `source_type` untuk baris baru; baris legacy diklasifikasi dari
     * bukti yang tersedia, tanpa pernah menebak.
     */
    public function sumberProvenance(): string
    {
        if (! empty($this->source_type)) {
            return (string) $this->source_type;
        }

        if ($this->ledgerEntryIdSumber() !== null) {
            return self::SUMBER_AKRUAL;
        }

        if (! empty($this->pembayaran_honor_id)) {
            return self::SUMBER_PEMBAYARAN;
        }

        return self::SUMBER_TANPA_PROVENANCE;
    }

    public function pembayaranHonor(): BelongsTo
    {
        return $this->belongsTo(PembayaranHonor::class, 'pembayaran_honor_id');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(AkunPengguna::class, 'dibuat_oleh');
    }

    public function penyetuju(): BelongsTo
    {
        return $this->belongsTo(AkunPengguna::class, 'disetujui_oleh');
    }

    public function pembayar(): BelongsTo
    {
        return $this->belongsTo(AkunPengguna::class, 'dibayar_oleh');
    }

    public function isBelumDibayar(): bool
    {
        return $this->status === self::STATUS_BELUM_DIBAYAR;
    }

    public function isDibayar(): bool
    {
        return $this->status === self::STATUS_DIBAYAR;
    }
}
