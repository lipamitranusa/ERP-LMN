<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditAuthorizationException;
use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditException;
use App\Models\AkunPengguna;
use App\Models\AuditTrail;
use App\Models\CustomerCreditMutation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Models\KategoriJurnal;
use App\Models\LedgerEntry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Koreksi moneter invoice (ADR-19).
 *
 * ## Arah yang disetujui
 *
 * Koreksi moneter membukukan **selisih ekonomi yang sah**, bukan pembalikan
 * penuh tanpa syarat. Untuk invoice non-pajak yang belum dibayar:
 *
 *   - nominal naik   →  Dr Piutang Usaha / Cr Pendapatan
 *   - nominal turun  →  Dr Pendapatan / Cr Piutang Usaha
 *
 * ## Apa yang dihitung
 *
 * Selisih dihitung dari **pendapatan yang benar-benar sudah diakui** di
 * buku besar, dikurangi dari nominal ekonomi yang disetujui. Jadi selisihnya
 * adalah perbedaan antara apa yang sudah dibukukan dan apa yang seharusnya
 * dibukukan — bukan pembalikan buta atas seluruh pengakuan.
 *
 * ## Yang diblokir
 *
 *   - Invoice yang bearu/belum ada pengakuan pendapatan di buku besar —
 *     tidak ada bukti akuntansi asal.
 *   - Invoice yang sudah dibatalkan atau direklasifikasi ke kewajiban kredit
 *     pelanggan — pengakuannya sudah dibalik, mengoreksinya lagi berarti
 *     pengakuan ganda.
 *   - Invoice yang memuat komponen pajak — kebijakan pajak ditunda ke
 *     Batch C.3.
 *   - Penurunan yang melebihi sisa piutang — kelebihan itu menuntut
 *     kewajiban kredit pelanggan baru, dan jalur overpayment belum diputuskan.
 *   - Periode asal yang sudah tertutup — periode tidak pernah dibuka kembali
 *     otomatis (ADR-02/ADR-20).
 *
 * ## Provenance persetujuan
 *
 * Keputusan ini adalah **keputusan Product Owner** pada Batch C.2A
 * (arah ADR-19). Akuntan **belum** mengonfirmasi rinciannya secara tertulis.
 * Karena itu pemanggil wajib menyertakan bukti persetujuan Adjustment
 * ekonomi per peristiwa; layanan ini tidak pernah mengarang nominal koreksi.
 */
class CustomerCreditMonetaryCorrectionService
{
    /** `ref_type` jurnal koreksi moneter. */
    public const REF_TYPE_JURNAL = 'koreksi_moneter';

    /** Prefix kunci idempotensi koreksi. */
    public const PREFIX_KUNCI = 'cc:koreksi:';

    public function __construct(
        private CustomerCreditOtorisasi $otorisasi,
        private InvoiceArService $invoiceAr,
        private JurnalTepatService $jurnalTepat,
        private PeriodeTutupService $periodeTutup,
    ) {}

    /**
     * Koreksi nominal invoice.
     *
     * @param  string  $nominalBaru  nominal ekonomi yang disetujui (string desimal)
     * @param  string  $idempotencyKey  identitas peristiwa yang stabil
     * @return array{jurnal: JurnalUmum|null, delta: string, dibuat: bool, alasan: string}
     *
     * @throws CustomerCreditAuthorizationException
     * @throws CustomerCreditBlockedException
     * @throws CustomerCreditException
     */
    public function koreksi(
        AkunPengguna $aktor,
        string $lembagaId,
        Invoice $invoice,
        string $nominalBaru,
        string $idempotencyKey,
        ?string $buktiPersetujuan = null,
        ?string $catatan = null,
    ): array {
        $this->otorisasi->assertIzin($aktor, CustomerCreditHakAkses::AKSI_EKSEKUSI, $lembagaId);

        if (trim($idempotencyKey) === '') {
            throw new CustomerCreditException('Kunci idempotensi koreksi moneter tidak boleh kosong.');
        }

        $nominalBaru = Desimal::dari($nominalBaru, 'nominal ekonomi yang disetujui');

        if (! Desimal::lebihBesar($nominalBaru, Desimal::nol())) {
            throw new CustomerCreditException(
                'Nominal ekonomi yang disetujui harus lebih besar dari nol.'
            );
        }

        $refId = $this->refId($lembagaId, $idempotencyKey);

        return DB::transaction(function () use (
            $aktor, $lembagaId, $invoice, $nominalBaru, $idempotencyKey,
            $buktiPersetujuan, $catatan, $refId,
        ) {
            // Kunci baris invoice sebagai statement pertama.
            //
            // Pada MySQL (REPEATABLE READ) read view transaksi terbentuk pada
            // statement consistent-read pertama. Kalau statement pertama
            // adalah baca jurnal, read view terbentuk sebelum invoice
            // dikunci — sehingga sisa piutang dan pendapatan yang terbaca
            // bisa berasal dari snapshot lama. Dengan kunci invoice lebih
            // dulu, read view baru terbentuk setelah kunci diambil, dan
            // koreksi yang berjalan bersamaan untuk invoice yang sama
            // menjadi ter seri.
            Invoice::withoutGlobalScope('lembaga')
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->first();

            $akrual = $this->jurnalAkrual($lembagaId, $invoice);

            if (! $akrual) {
                throw new CustomerCreditBlockedException(
                    'Invoice ini belum punya jurnal pengakuan pendapatan di buku besar. '
                    .'Tidak ada bukti akuntansi asal, koreksi moneter diblokir.'
                );
            }

            $this->assertInvoiceBolehDikoreksi($lembagaId, $invoice, $akrual);

            $coaPiutangId = $this->invoiceAr->coaPiutangId($lembagaId, $invoice);
            $coaPendapatanId = $this->invoiceAr->coaPendapatanId($lembagaId, $invoice);

            if (! $coaPiutangId || ! $coaPendapatanId) {
                throw new CustomerCreditBlockedException(
                    'Akun piutang atau akun pendapatan invoice tidak dapat ditentukan dari jurnal '
                    .'yang tercatat. Koreksi moneter diblokir sampai akun dapat dipastikan.'
                );
            }

            $terakru = $this->invoiceAr->saldoPendapatan($lembagaId, $invoice);

            if (! Desimal::lebihBesar($terakru, Desimal::nol())) {
                throw new CustomerCreditBlockedException(
                    'Pendapatan invoice yang sudah diakui di buku besar bernilai nol. '
                    .'Selisih koreksi tidak dapat dihitung, koreksi diblokir.'
                );
            }

            $delta = Desimal::kurang($nominalBaru, $terakru);

            // Peristiwa yang sama dengan payload berbeda → tolak.
            $sudahAda = $this->jurnalKoreksi($lembagaId, $refId);

            if ($sudahAda) {
                $this->assertDeltaSama($sudahAda, $terakru, $nominalBaru);

                return [
                    'jurnal' => $sudahAda,
                    'delta' => $delta,
                    'dibuat' => false,
                    'alasan' => 'Koreksi dengan identitas peristiwa ini sudah pernah dibukukan.',
                ];
            }

            if (Desimal::samaDengan($delta, Desimal::nol())) {
                $this->audit(
                    $aktor, $lembagaId, 'invoice.koreksi_moneter_tidak_berubah',
                    $invoice->id, null, [
                        'nominal_baru' => $nominalBaru,
                        'pendapatan_terakru' => $terakru,
                        'alasan' => 'Tidak ada selisih ekonomi, tidak ada jurnal yang dibuat.',
                    ],
                );

                return [
                    'jurnal' => null,
                    'delta' => $delta,
                    'dibuat' => false,
                    'alasan' => 'Tidak ada selisih ekonomi antara nominal yang disetujui dan pendapatan '
                        .'yang sudah diakui, tidak ada jurnal yang dibuat.',
                ];
            }

            $tanggal = Carbon::parse($akrual->tanggal);

            // Periode asal dipakai bila masih terbuka. Periode tertutup tidak
            // pernah dibuka kembali otomatis (ADR-02/ADR-20).
            if ($this->periodeTutup->isTutup($tanggal, $lembagaId)) {
                throw new CustomerCreditBlockedException(sprintf(
                    'Periode asal invoice (%s) sudah tertutup. Koreksi pada periode tertutup '
                    .'memerlukan prosedur koreksi periode tertutup yang disetujui akuntan dan belum '
                    .'tersedia, sehingga koreksi diblokir.',
                    $tanggal->format('Y-m'),
                ));
            }

            $baris = $this->barisKoreksi($delta, $coaPiutangId, $coaPendapatanId, $lembagaId, $invoice);

            $jurnal = $this->jurnalTepat->buat(
                lembagaId: $lembagaId,
                tanggal: $tanggal,
                kategoriJenis: KategoriJurnal::JENIS_ADJUSTMENT,
                keterangan: sprintf(
                    'Koreksi moneter invoice %s — selisih ekonomi %s',
                    (string) ($invoice->nomor_invoice ?? $invoice->id),
                    $delta,
                ),
                refType: self::REF_TYPE_JURNAL,
                refId: $refId,
                userId: $aktor->id,
                details: $baris,
                aksiAudit: 'invoice.koreksi_moneter',
                dataAudit: [
                    'invoice_id' => (string) $invoice->id,
                    'delta' => $delta,
                    'nominal_baru' => $nominalBaru,
                    'pendapatan_terakru' => $terakru,
                    'idempotency_key' => self::PREFIX_KUNCI.$idempotencyKey,
                ],
                label: 'koreksi moneter',
            );

            $this->catatSubledger($invoice, $delta, $jurnal->id, $idempotencyKey);

            $this->audit(
                $aktor, $lembagaId, 'invoice.koreksi_moneter',
                $invoice->id, [
                    'pendapatan_terakru' => $terakru,
                ], [
                    'pendapatan_terakru' => $terakru,
                    'nominal_baru' => $nominalBaru,
                    'delta' => $delta,
                    'jurnal_id' => (string) $jurnal->id,
                    'bukti_persetujuan' => $buktiPersetujuan,
                    'catatan' => $catatan,
                ],
            );

            return [
                'jurnal' => $jurnal,
                'delta' => $delta,
                'dibuat' => true,
                'alasan' => 'Koreksi moneter dibukukan sebagai selisih ekonomi.',
            ];
        }, 3);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Baris jurnal koreksi.
     *
     * @return array<int, array{coa_id: string, debit: string, kredit: string, keterangan: string}>
     */
    private function barisKoreksi(
        string $delta,
        string $coaPiutangId,
        string $coaPendapatanId,
        string $lembagaId,
        Invoice $invoice,
    ): array {
        $nama = (string) ($invoice->nomor_invoice ?? $invoice->id);

        if (Desimal::lebihBesar($delta, Desimal::nol())) {
            // Nominal naik: Dr Piutang Usaha / Cr Pendapatan.
            return [
                [
                    'coa_id' => $coaPiutangId,
                    'debit' => $delta,
                    'kredit' => Desimal::nol(),
                    'keterangan' => 'Piutang usaha — koreksi moneter invoice '.$nama,
                ],
                [
                    'coa_id' => $coaPendapatanId,
                    'debit' => Desimal::nol(),
                    'kredit' => $delta,
                    'keterangan' => 'Pendapatan — koreksi moneter invoice '.$nama,
                ],
            ];
        }

        // Nominal turun: Dr Pendapatan / Cr Piutang Usaha.
        $besar = Desimal::kurang(Desimal::nol(), $delta);

        $sisaPiutang = $this->invoiceAr->saldoPiutang($lembagaId, $invoice, $coaPiutangId);

        if (Desimal::lebihBesar($besar, $sisaPiutang)) {
            throw new CustomerCreditBlockedException(sprintf(
                'Penurunan nominal (%s) melebihi sisa piutang invoice (%s). Kelebihan itu menuntut '
                .'kewajiban kredit pelanggan baru, dan jalur overpayment belum diputuskan akuntan, '
                .'sehingga koreksi diblokir.',
                $besar,
                $sisaPiutang,
            ));
        }

        return [
            [
                'coa_id' => $coaPendapatanId,
                'debit' => $besar,
                'kredit' => Desimal::nol(),
                'keterangan' => 'Pendapatan — koreksi moneter invoice '.$nama,
            ],
            [
                'coa_id' => $coaPiutangId,
                'debit' => Desimal::nol(),
                'kredit' => $besar,
                'keterangan' => 'Piutang usaha — koreksi moneter invoice '.$nama,
            ],
        ];
    }

    /**
     * Invoice hanya boleh dikoreksi kalau belum dibatalkan dan belum
     * pernah direklasifikasi menjadi kewajiban kredit pelanggan.
     */
    private function assertInvoiceBolehDikoreksi(string $lembagaId, Invoice $invoice, JurnalUmum $akrual): void
    {
        $terlarang = [
            Invoice::STATUS_SUPERSEDED,
            Invoice::STATUS_REFUNDED,
            Invoice::STATUS_EXPIRED,
        ];

        if (in_array($invoice->status, $terlarang, true)) {
            throw new CustomerCreditBlockedException(sprintf(
                'Invoice berstatus "%s" tidak dapat dikoreksi moneter. Kewajiban ekonominya sudah '
                .'berakhir atau sudah dibatalkan.',
                (string) $invoice->status,
            ));
        }

        $sudahReklasifikasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('invoice_id', $invoice->id)
            ->whereIn('tipe', [
                CustomerCreditMutation::TIPE_TERIMA,
                CustomerCreditMutation::TIPE_PEMBATALAN,
            ])
            ->exists();

        if ($sudahReklasifikasi) {
            throw new CustomerCreditBlockedException(
                'Dana invoice ini sudah pernah direklasifikasi menjadi kewajiban kredit pelanggan. '
                .'Mengoreksinya lagi berisiko pengakuan ganda, koreksi diblokir sampai '
                .'rekonsiliasi dilakukan.'
            );
        }

        $this->assertTanpaPajak($akrual, $invoice);
    }

    /**
     * Invoice yang memuat komponen pajak atau komponen yang belum
     * diputuskan tidak boleh dikoreksi pada batch ini.
     */
    private function assertTanpaPajak(JurnalUmum $akrual, Invoice $invoice): void
    {
        $coaIds = $akrual->details()->get()->pluck('coa_id')->unique()->values();

        if ($coaIds->count() > 2) {
            throw new CustomerCreditBlockedException(
                'Invoice memuat lebih dari dua akun pada jurnal pengakuan (piutang dan pendapatan), '
                .'artinya ada komponen pajak atau komponen lain yang belum diputuskan. '
                .'Kebijakan pajak ditunda ke Batch C.3, koreksi moneter diblokir.'
            );
        }
    }

    /**
     * Entri subledger untuk koreksi — supaya koreksi bisa dibandingkan
     * dengan jurnal di buku besar. Status pembayaran invoice **tidak**
     * disentuh: koreksi nominal bukan penerimaan kas.
     */
    private function catatSubledger(Invoice $invoice, string $delta, string $jurnalId, string $idempotencyKey): void
    {
        LedgerEntry::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $invoice->siklus_id,
            'invoice_id' => $invoice->id,
            'konfigurasi_pajak_id' => null,
            'tipe' => LedgerEntry::TIPE_KOREKSI_MONETER,
            'nominal_bruto' => Desimal::kurang(Desimal::nol(), $delta),
            'potongan_ppn' => 0,
            'potongan_pph' => 0,
            'nominal_neto' => $delta,
            'detail' => [
                'tipe' => LedgerEntry::TIPE_KOREKSI_MONETER,
                'jurnal_id' => $jurnalId,
                'idempotency_key' => self::PREFIX_KUNCI.$idempotencyKey,
                'keterangan' => 'Koreksi moneter — selisih ekonomi, bukan penerimaan kas',
            ],
            'created_at' => now(),
        ]);
    }

    private function jurnalAkrual(string $lembagaId, Invoice $invoice): ?JurnalUmum
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('ref_type', AccrualJournalService::REF_PENDAPATAN_INVOICE)
            ->where('ref_id', $invoice->id)
            ->first();
    }

    private function jurnalKoreksi(string $lembagaId, string $refId): ?JurnalUmum
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('ref_type', self::REF_TYPE_JURNAL)
            ->where('ref_id', $refId)
            ->first();
    }

    /**
     * `ref_id` harus UUID. Idempotensi butuh UUID yang **deterministik**
     * dari kunci peristiwa, supaya pengulangan permintaan menghasilkan
     * jurnal yang sama.
     */
    private function refId(string $lembagaId, string $idempotencyKey): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'erp-akreditasi|'.$lembagaId.'|'.self::PREFIX_KUNCI.$idempotencyKey)
            ->toString();
    }

    /**
     * Peristiwa yang sama dengan selisih berbeda ditolak.
     */
    private function assertDeltaSama(JurnalUmum $jurnal, string $terakru, string $nominalBaru): void
    {
        $delta = Desimal::kurang($nominalBaru, $terakru);
        $tersimpan = Desimal::kurang((string) $jurnal->total_debit, Desimal::nol());

        if (! Desimal::samaDengan($delta, $tersimpan)) {
            throw new CustomerCreditException(sprintf(
                'Koreksi dengan identitas peristiwa ini sudah pernah dibukukan dengan selisih %s, '
                .'permintaan sekarang bernilai %s. Koreksi kedua ditolak.',
                $tersimpan,
                $delta,
            ));
        }
    }

    /**
     * @param  array<string, mixed>|null  $sebelum
     * @param  array<string, mixed>|null  $sesudah
     */
    private function audit(
        AkunPengguna $aktor,
        string $lembagaId,
        string $aksi,
        string $targetId,
        ?array $sebelum,
        ?array $sesudah,
    ): void {
        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $aktor->id,
            'aksi' => $aksi,
            'target_type' => 'Invoice',
            'target_id' => $targetId,
            'data_sebelum' => $sebelum,
            'data_sesudah' => $sesudah,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ?? 'system:CustomerCreditMonetaryCorrectionService',
            'lembaga_id' => $lembagaId,
            'created_at' => now(),
        ]);
    }
}
