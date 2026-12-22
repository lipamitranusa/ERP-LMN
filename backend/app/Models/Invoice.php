<?php

namespace App\Models;

use App\Services\Keuangan\Desimal;
use App\Services\Keuangan\RefundInvoiceJournalService;
use App\Traits\ScopedToLembaga;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Invoice extends Model
{
    use HasUuids, ScopedToLembaga;

    protected static $lembagaScopeRelation = 'siklus';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'invoice';

    protected $fillable = [
        'id',
        'pks_id',
        'siklus_id',
        'nomor_invoice',
        'total_tagihan',
        'status',
        'due_date',
        'diterbitkan_pada',
        'dibuat_oleh',
        'keterangan',
        'metode_pembayaran',
        'payment_reference',
        'payment_order_id',
        'payment_qr_url',
        'payment_expired_at',
        'tanggal_lunas',
        'va_bank',
    ];

    protected $casts = [
        'total_tagihan' => 'decimal:2',
        'due_date' => 'date',
        'diterbitkan_pada' => 'datetime',
        'payment_expired_at' => 'datetime',
        'tanggal_lunas' => 'datetime',
    ];

    public const STATUS_BELUM_BAYAR = 'belum_bayar';

    public const STATUS_SEBAGIAN = 'sebagian';

    public const STATUS_LUNAS = 'lunas';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_SUPERSEDED = 'superseded';

    public function pks(): BelongsTo
    {
        return $this->belongsTo(Pks::class, 'pks_id');
    }

    public function siklus(): BelongsTo
    {
        return $this->belongsTo(SiklusAkreditasi::class, 'siklus_id');
    }

    public function dibuatOleh(): BelongsTo
    {
        return $this->belongsTo(AkunPengguna::class, 'dibuat_oleh');
    }

    public function buktiPembayaran(): HasMany
    {
        return $this->hasMany(BuktiPembayaran::class, 'invoice_id');
    }

    public function refundRequests(): HasMany
    {
        return $this->hasMany(RefundRequest::class, 'invoice_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class, 'invoice_id');
    }

    public function isLunas(): bool
    {
        return $this->status === self::STATUS_LUNAS;
    }

    public function isSebagian(): bool
    {
        return $this->status === self::STATUS_SEBAGIAN;
    }

    /**
     * Kas yang **benar-benar** diterima untuk invoice ini.
     *
     * Hanya bukti pembayaran berstatus "diterima" yang dihitung. Uang yang
     * masih diverifikasi atau ditolak bukan penerimaan. Pengembalian yang
     * sudah dibukukan dikurangi dari kas diterima karena uang itu kembali
     * ke faskes.
     */
    public function totalDiterima(): float
    {
        $kas = (float) $this->buktiPembayaran()
            ->where('status_verifikasi', BuktiPembayaran::STATUS_DITERIMA)
            ->sum('nominal');

        return $kas - (float) $this->totalRefundTerbukukan();
    }

    /**
     * Alokasi kredit pelanggan yang sudah diterapkan ke invoice ini.
     *
     * Hanya mutasi bertipe `alokasi` dengan arah `kurang` yang dihitung:
     * mutasi `terima` (reklasifikasi kelebihan bayar) dan mutasi
     * pengaman/reservasi **bukan** pelunasan piutang invoice.
     */
    public function totalKreditDialokasikan(): string
    {
        $total = DB::table('customer_credit_mutation')
            ->where('invoice_id', $this->id)
            ->where('tipe', CustomerCreditMutation::TIPE_ALOKASI)
            ->where('arah', CustomerCreditMutation::ARAH_KURANG)
            ->selectRaw('COALESCE(SUM(nominal), 0) AS total')
            ->first();

        return Desimal::dari((string) ($total->total ?? '0'), 'total kredit dialokasikan');
    }

    /**
     * Ringkasan penyelesaian invoice.
     *
     * Penyelesaian = kas yang diterima + alokasi kredit pelanggan yang sudah
     * diterapkan. Keduanya **tidak** dijumlahkan menjadi satu angka kas:
     * pemisahan kas vs kredit dipertahankan supaya tidak ada pengakuan kas
     * tambahan yang tidak terjadi.
     *
     * Semua perhitungan memakai BCMath lewat `Desimal` — tidak ada `float`,
     * supaya batas "sudah lunas" tidak bergeser karena pembulatan.
     *
     * @return array{kas: string, kredit: string, total: string, tagihan: string, sisa: string}
     */
    public function settlementRingkasan(): array
    {
        $kas = $this->totalKasDiterimaTepat();
        $kredit = $this->totalKreditDialokasikan();
        $tagihan = Desimal::dari((string) $this->total_tagihan, 'total tagihan');

        $total = Desimal::tambah($kas, $kredit);
        $sisa = Desimal::kurang($tagihan, $total);

        if (Desimal::lebihKecil($sisa, Desimal::nol())) {
            $sisa = Desimal::nol();
        }

        return [
            'kas' => $kas,
            'kredit' => $kredit,
            'total' => $total,
            'tagihan' => $tagihan,
            'sisa' => $sisa,
        ];
    }

    /**
     * Total yang benar-benar melunasi invoice: kas + kredit dialokasikan.
     */
    public function totalPenyelesaian(): string
    {
        return $this->settlementRingkasan()['total'];
    }

    /**
     * Sisa piutang invoice setelah memperhitungkan alokasi kredit pelanggan.
     *
     * Sisa yang dihitung di sini adalah sisa **piutang** — bukan sisa
     * kekurangan kas. Invoice yang dilunasi dengan kredit pelanggan punya
     * sisa piutang nol walau tidak ada kas baru yang masuk.
     */
    public function sisaTagihan(): float
    {
        return (float) $this->settlementRingkasan()['sisa'];
    }

    /**
     * Kas diterima, dijumlahkan tepat di database.
     *
     * `totalDiterima()` menjumlah lewat `float`, yang bisa kehilangan presisi
     * sen. Di sini nominal dibaca apa adanya sebagai desimal.
     *
     * Pengembalian yang **sudah dibukukan** mengurangi kas yang diterima:
     * uang yang kembali ke faskes berarti kas bersih yang diterima invoice
     * itu berkurang, dan piutangnya bisa ditagih lagi.
     */
    private function totalKasDiterimaTepat(): string
    {
        $total = DB::table('bukti_pembayaran')
            ->where('invoice_id', $this->id)
            ->where('status_verifikasi', BuktiPembayaran::STATUS_DITERIMA)
            ->selectRaw('COALESCE(SUM(nominal), 0) AS total')
            ->first();

        $kas = Desimal::dari((string) ($total->total ?? '0'), 'total kas diterima');

        return Desimal::kurang($kas, $this->totalRefundTerbukukan());
    }

    /**
     * Total pengembalian yang sudah dibukukan di buku besar.
     *
     * Hanya refund yang jurnalnya sudah posted yang dihitung. Refund yang
     * dieksekusi tanpa jurnal (jalur yang belum didukung policies
     * akuntansi) **tidak** boleh mengurangi kas diterima di subledger —
     * kalau tidak, subledger piutang akan menyimpang dari buku besar.
     */
    private function totalRefundTerbukukan(): string
    {
        $total = DB::table('refund_requests')
            ->where('invoice_id', $this->id)
            ->where('status', RefundRequest::STATUS_EXECUTED)
            ->whereIn('id', function ($query) {
                $query->select('ref_id')
                    ->from('jurnal_umum')
                    ->where('ref_type', RefundInvoiceJournalService::REF_REFUND_INVOICE);
            })
            ->selectRaw('COALESCE(SUM(nominal), 0) AS total')
            ->first();

        return Desimal::dari((string) ($total->total ?? '0'), 'total refund terbukukan');
    }
}
