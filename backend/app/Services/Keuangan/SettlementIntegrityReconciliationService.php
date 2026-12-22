<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditCoaMappingException;
use App\Models\AuditTrail;
use App\Models\BuktiPembayaran;
use App\Models\Coa;
use App\Models\CustomerCreditMutation;
use App\Models\Invoice;
use App\Models\JurnalUmum;
use App\Services\Refund\RefundOperationLedger;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rekonsiliasi integritas settlement, refund, dan kelebihan bayar (C2B-09).
 *
 * Rekonsiliasi customer credit murni (rantai mutasi, saldo header, GL
 * kewajiban) sudah ditangani `CustomerCreditReconciliationService` (Batch
 * C.2A). Service ini menutup sisi yang belum disentuh: **kas, piutang, dan
 * pendapatan**.
 *
 * Yang diperiksa:
 *
 *   - **Efek bank tepat sekali per transaksi terverifikasi.** Satu bukti
 *     pembayaran terverifikasi boleh punya paling banyak satu jurnal
 *     settlement, dan nominal sisi banknya harus sama dengan nominal
 *     bukti. Jurnal settlement untuk bukti yang belum diverifikasi adalah
 *     temuan.
 *   - **Tidak ada pendapatan baru dari kelebihan bayar maupun dari
 *     alokasi.** Kelebihan bayar direklasifikasi menjadi kewajiban kredit
 *     pelanggan — itu perpindahan piutang, bukan pendapatan. Alokasi
 *     kredit pelanggan juga bukan pendapatan. Jurnal customer credit yang
 *     menyentuh akun pendapatan adalah temuan.
 *   - **Tidak ada refund sebelum arus kas keluar terkonfirmasi.** Setiap
 *     mutasi refund harus punya jejak konfirmasi penyedia
 *     (`refund.dispatch_confirmed`); jejak terakhir yang `gagal` atau
 *     `tidak_pasti` berarti uang keluar belum pasti.
 *   - **Kewajiban pelanggan di jurnal cocok dengan mutasinya.** Sisi
 *     kewajiban harus nominal dan berarah sesuai mutasi.
 *   - **Piutang per invoice bisa dijelaskan.** Jurnal yang menyentuh akun
 *     piutang tetapi tidak dimiliki invoice mana pun adalah jurnal yatim;
 *     dan jumlah piutang invoice harus sama dengan piutang di akun
 *     kendali.
 *
 * ## Konvensi tanda
 *
 * Saldo piutang positif berarti piutang **masih terutang**. Dengan konvensi
 * ini:
 *
 *   - `akrual`   = debit piutang dari jurnal akrual pendapatan (piutang naik)
 *   - `pembalik` = kredit piutang dari jurnal pembalikan (piutang turun)
 *   - `kas`      = kredit piutang dari jurnal settlement (piutang turun, **kas masuk**)
 *   - `nonkas`   = (kredit − debit) piutang dari jurnal customer credit
 *                  non-kas (alokasi, reklasifikasi kelebihan, koreksi)
 *
 * Identitasnya: `saldo_piutang = akrual − pembalik − kas − nonkas`.
 *
 * Semua perhitungan memakai BCMath; tidak ada `float`. Nilai sisi buku
 * besar memakai `DesimalBukuBesar` (`decimal(20,2)`) karena total GL bisa
 * melampaui batas domain `decimal(15,2)` — dan penerjemahannya jadi
 * temuan, bukan exception.
 *
 * Cut-off memakai **tanggal akuntansi jurnal** (`jurnal_umum.tanggal`),
 * bukan `created_at`: perbandingan historis harus memakai tanggal yang sama
 * dengan yang dipakai pembukuan.
 *
 * Rekonsiliasi ini **hanya membaca**. Tidak ada saldo yang ditulis ulang,
 * tidak ada riwayat yang ditambal.
 */
class SettlementIntegrityReconciliationService
{
    /** Akun yang diperlakukan sebagai pendapatan. */
    private const JENIS_PENDAPATAN = ['pendapatan', 'pendapatan_lain'];

    public function __construct(
        private InvoiceArService $invoiceAr,
        private CustomerCreditCoaResolver $coaResolver,
    ) {}

    /**
     * Rekonsiliasi satu tenant.
     *
     * @param  Carbon|null  $cutoff  batas tanggal akuntansi; `null` = seluruh riwayat
     * @return array<string, mixed>
     */
    public function tenant(string $lembagaId, ?Carbon $cutoff = null): array
    {
        $temuan = [];
        $menunggu = [];

        $bukti = $this->rekonsiliasiBukti($lembagaId, $cutoff, $temuan, $menunggu);
        $mutasi = $this->rekonsiliasiMutasi($lembagaId, $cutoff, $temuan);
        $invoice = $this->rekonsiliasiInvoice($lembagaId, $cutoff, $temuan);

        return [
            'lembaga_id' => $lembagaId,
            'cutoff' => $cutoff?->toDateString(),
            'bukti' => $bukti,
            'mutasi' => $mutasi,
            'invoice' => $invoice,
            'temuan' => $temuan,
            'menunggu_operasional' => $menunggu,
            'ringkasan' => [
                'jumlah_bukti' => count($bukti),
                'jumlah_mutasi' => count($mutasi),
                'jumlah_invoice' => count($invoice),
                'jumlah_temuan' => count($temuan),
                'jumlah_menunggu' => count($menunggu),
                'total_piutang' => $this->jumlahBaris($invoice, 'saldo_piutang'),
                'total_kas' => $this->jumlahBaris($invoice, 'kas'),
                'total_nonkas' => $this->jumlahBaris($invoice, 'nonkas'),
            ],
        ];
    }

    // ═══════════════════════════════════════════════════════════════════
    // Bukti pembayaran → efek bank
    // ═══════════════════════════════════════════════════════════════════

    /**
     * @param  array<int, array<string, mixed>>  $temuan
     * @param  array<int, array<string, mixed>>  $menunggu
     * @return array<int, array<string, mixed>>
     */
    private function rekonsiliasiBukti(
        string $lembagaId,
        ?Carbon $cutoff,
        array &$temuan,
        array &$menunggu,
    ): array {
        $invoiceIds = $this->invoiceIdsTenant($lembagaId);

        if ($invoiceIds === []) {
            return [];
        }

        $baris = [];

        $buktiList = BuktiPembayaran::withoutGlobalScope('lembaga')
            ->whereIn('invoice_id', $invoiceIds)
            ->orderBy('id')
            ->get();

        foreach ($buktiList as $bukti) {
            $terverifikasi = (string) $bukti->status_verifikasi === BuktiPembayaran::STATUS_DITERIMA;

            $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', SettlementJournalService::REF_PIUTANG_SETTLEMENT)
                ->where('ref_id', $bukti->id)
                ->orderBy('id')
                ->get();

            if ($jurnal->count() > 1) {
                $temuan[] = [
                    'kode' => 'BANK_EFFECT_GANDA',
                    'kategori' => 'efek_bank_ganda',
                    'bukti_id' => (string) $bukti->id,
                    'detail' => sprintf(
                        'Bukti pembayaran ini punya %d jurnal settlement; efek bank harus tercatat tepat sekali.',
                        $jurnal->count(),
                    ),
                ];
            }

            $j = $jurnal->first();

            $barisBaru = [
                'bukti_id' => (string) $bukti->id,
                'invoice_id' => (string) $bukti->invoice_id,
                'nominal' => Desimal::dari((string) $bukti->nominal, 'nominal bukti'),
                'terverifikasi' => $terverifikasi,
                'jurnal_id' => null,
                'tanggal_jurnal' => null,
                'efek_bank' => DesimalBukuBesar::nol(),
                'cocok' => true,
            ];

            if (! $j) {
                if ($terverifikasi) {
                    // Bukti sudah terverifikasi tapi jurnal Bank Masuk belum
                    // dibuat. Ini **tindakan operasional yang belum
                    // dijalankan**, bukan cacat pembukuan — jurnal Bank Masuk
                    // memang dibuat lewat tombol eksplisit.
                    $menunggu[] = [
                        'kode' => 'BANK_EFFECT_BELUM_DICATAT',
                        'kategori' => 'menunggu_operasional',
                        'bukti_id' => (string) $bukti->id,
                        'detail' => 'Bukti terverifikasi belum punya jurnal settlement.',
                    ];
                    $barisBaru['cocok'] = false;
                }

                $baris[] = $barisBaru;

                continue;
            }

            $barisBaru['jurnal_id'] = (string) $j->id;
            $barisBaru['tanggal_jurnal'] = Carbon::parse((string) $j->tanggal)->toDateString();

            if ((string) $j->lembaga_id !== $lembagaId) {
                $temuan[] = [
                    'kode' => 'SETTLEMENT_LINTAS_TENANT',
                    'kategori' => 'jurnal_lintas_tenant',
                    'bukti_id' => (string) $bukti->id,
                    'jurnal_id' => (string) $j->id,
                    'detail' => 'Jurnal settlement untuk bukti ini tercatat pada tenant berbeda.',
                ];
                $barisBaru['cocok'] = false;
            }

            if (! $terverifikasi) {
                $temuan[] = [
                    'kode' => 'SETTLEMENT_BUKTI_BELUM_TERVERIFIKASI',
                    'kategori' => 'efek_bank_tanpa_verifikasi',
                    'bukti_id' => (string) $bukti->id,
                    'jurnal_id' => (string) $j->id,
                    'detail' => sprintf(
                        'Bukti dengan status "%s" sudah punya jurnal settlement.',
                        (string) $bukti->status_verifikasi,
                    ),
                ];
                $barisBaru['cocok'] = false;
            }

            $diDalamCutoff = ! $cutoff || ! Carbon::parse((string) $j->tanggal)->greaterThan($cutoff);

            if ($diDalamCutoff) {
                $detail = $j->details()->get();
                $debit = DesimalBukuBesar::nol();
                $kredit = DesimalBukuBesar::nol();

                foreach ($detail as $barisDetail) {
                    $debit = DesimalBukuBesar::tambah(
                        $debit,
                        DesimalBukuBesar::dari((string) $barisDetail->debit, 'debit settlement'),
                    );
                    $kredit = DesimalBukuBesar::tambah(
                        $kredit,
                        DesimalBukuBesar::dari((string) $barisDetail->kredit, 'kredit settlement'),
                    );
                }

                // Efek bank = sisi yang bertambah (debit pada akun bank).
                $barisBaru['efek_bank'] = $debit;

                $nominalBukti = Desimal::dari((string) $bukti->nominal, 'nominal bukti');

                if (! DesimalBukuBesar::samaDengan($debit, $nominalBukti)) {
                    $temuan[] = [
                        'kode' => 'BANK_EFFECT_NOMINAL_TIDAK_SAMA',
                        'kategori' => 'efek_bank_nominal_tidak_sama',
                        'bukti_id' => (string) $bukti->id,
                        'jurnal_id' => (string) $j->id,
                        'detail' => sprintf(
                            'Efek bank pada jurnal %s, nominal bukti %s.',
                            $debit,
                            $nominalBukti,
                        ),
                    ];
                    $barisBaru['cocok'] = false;
                }

                if (! DesimalBukuBesar::samaDengan($debit, $kredit)) {
                    $temuan[] = [
                        'kode' => 'JURNAL_SETTLEMENT_TIDAK_SEIMBANG',
                        'kategori' => 'jurnal_tidak_seimbang',
                        'bukti_id' => (string) $bukti->id,
                        'jurnal_id' => (string) $j->id,
                        'detail' => sprintf('Debit %s, kredit %s.', $debit, $kredit),
                    ];
                    $barisBaru['cocok'] = false;
                }
            }

            $baris[] = $barisBaru;
        }

        return $baris;
    }

    // ═══════════════════════════════════════════════════════════════════
    // Mutasi customer credit → jurnal
    // ═══════════════════════════════════════════════════════════════════

    /**
     * @param  array<int, array<string, mixed>>  $temuan
     * @return array<int, array<string, mixed>>
     */
    private function rekonsiliasiMutasi(string $lembagaId, ?Carbon $cutoff, array &$temuan): array
    {
        $coaKewajibanId = null;

        try {
            $coaKewajibanId = (string) $this->coaResolver->resolve($lembagaId)->id;
        } catch (CustomerCreditCoaMappingException) {
            $coaKewajibanId = null;
        }

        $mutasiList = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->orderBy('id')
            ->get();

        $baris = [];

        foreach ($mutasiList as $mutasi) {
            $nominal = Desimal::dari((string) $mutasi->nominal, 'nominal mutasi');

            $barisBaru = [
                'mutasi_id' => (string) $mutasi->id,
                'tipe' => (string) $mutasi->tipe,
                'arah' => (string) $mutasi->arah,
                'source_type' => (string) $mutasi->source_type,
                'source_id' => (string) $mutasi->source_id,
                'invoice_id' => $mutasi->invoice_id ? (string) $mutasi->invoice_id : null,
                'nominal' => $nominal,
                'jurnal_id' => (string) $mutasi->jurnal_umum_id,
                'kategori_efek' => $this->kategoriEfek((string) $mutasi->source_type),
                'cocok' => true,
            ];

            $jurnal = JurnalUmum::withoutGlobalScope('lembaga')
                ->where('id', $mutasi->jurnal_umum_id)
                ->first();

            if (! $jurnal) {
                $temuan[] = [
                    'kode' => 'MUTASI_TANPA_JURNAL',
                    'kategori' => 'riwayat_ditopang',
                    'mutasi_id' => (string) $mutasi->id,
                    'detail' => 'Mutasi customer credit menunjuk jurnal yang tidak ditemukan.',
                ];
                $barisBaru['cocok'] = false;
                $baris[] = $barisBaru;

                continue;
            }

            if ((string) $jurnal->lembaga_id !== $lembagaId) {
                $temuan[] = [
                    'kode' => 'JURNAL_MUTASI_LINTAS_TENANT',
                    'kategori' => 'jurnal_lintas_tenant',
                    'mutasi_id' => (string) $mutasi->id,
                    'jurnal_id' => (string) $jurnal->id,
                    'detail' => 'Jurnal mutasi tercatat pada tenant berbeda.',
                ];
                $barisBaru['cocok'] = false;
            }

            if ($cutoff && Carbon::parse((string) $jurnal->tanggal)->greaterThan($cutoff)) {
                $baris[] = $barisBaru;

                continue;
            }

            $detail = $jurnal->details()->get();

            // Akun pendapatan yang tersentuh jurnal mutasi.
            $coaIds = $detail->pluck('coa_id')->unique()->values();
            $pendapatan = Coa::withoutGlobalScope('lembaga')
                ->whereIn('id', $coaIds)
                ->whereIn('jenis', self::JENIS_PENDAPATAN)
                ->get();

            if ($pendapatan->isNotEmpty()) {
                $temuan[] = [
                    'kode' => 'PENDAPATAN_BARU_DARI_KEWAJIBAN',
                    'kategori' => 'pendapatan_tidak_diizinkan',
                    'mutasi_id' => (string) $mutasi->id,
                    'jurnal_id' => (string) $jurnal->id,
                    'source_type' => (string) $mutasi->source_type,
                    'detail' => sprintf(
                        'Jurnal mutasi customer credit menyentuh akun pendapatan (%s). '
                        .'Kelebihan bayar dan alokasi kredit pelanggan bukan pendapatan.',
                        $pendapatan->pluck('kode')->implode(', '),
                    ),
                ];
                $barisBaru['cocok'] = false;
            }

            // Sisi kewajiban harus cocok dengan mutasi.
            if ($coaKewajibanId !== null) {
                $barisKewajiban = $detail->filter(fn ($d) => (string) $d->coa_id === $coaKewajibanId);

                $nilaiKewajiban = (string) $mutasi->arah === CustomerCreditMutation::ARAH_TAMBAH
                    ? DesimalBukuBesar::jumlah($barisKewajiban->pluck('kredit')->all())
                    : DesimalBukuBesar::jumlah($barisKewajiban->pluck('debit')->all());

                if (! DesimalBukuBesar::samaDengan($nilaiKewajiban, $nominal)) {
                    $temuan[] = [
                        'kode' => 'KEWAJIBAN_TIDAK_COCOK',
                        'kategori' => 'selisih_gl_subledger',
                        'mutasi_id' => (string) $mutasi->id,
                        'jurnal_id' => (string) $jurnal->id,
                        'detail' => sprintf(
                            'Sisi kewajiban pada jurnal %s, nominal mutasi %s.',
                            $nilaiKewajiban,
                            $nominal,
                        ),
                    ];
                    $barisBaru['cocok'] = false;
                }
            }

            // Refund harus punya konfirmasi arus kas keluar.
            if ((string) $mutasi->source_type === CustomerCreditMutation::SOURCE_RESERVASI_REFUND) {
                $status = $this->statusRefundTerakhir($lembagaId, (string) $mutasi->source_id);

                $barisBaru['status_refund'] = $status;

                if ($status === null) {
                    $temuan[] = [
                        'kode' => 'REFUND_BELUM_TERKONFIRMASI',
                        'kategori' => 'refund_tanpa_konfirmasi',
                        'mutasi_id' => (string) $mutasi->id,
                        'detail' => 'Mutasi refund tercatat tanpa jejak konfirmasi penyedia.',
                    ];
                    $barisBaru['cocok'] = false;
                } elseif ($status !== RefundOperationLedger::STATUS_SELESAI) {
                    $temuan[] = [
                        'kode' => 'REFUND_ARUS_KAS_TIDAK_PASTI',
                        'kategori' => 'refund_tanpa_konfirmasi',
                        'mutasi_id' => (string) $mutasi->id,
                        'detail' => sprintf(
                            'Status terakhir percobaan pengembalian dana "%s" — arus kas keluar belum terkonfirmasi.',
                            $status,
                        ),
                    ];
                    $barisBaru['cocok'] = false;
                }
            }

            // Kelebihan bayar tidak boleh melebihi nominal bukti.
            if ((string) $mutasi->source_type === CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN) {
                $bukti = BuktiPembayaran::withoutGlobalScope('lembaga')->find($mutasi->source_id);

                if (! $bukti) {
                    $temuan[] = [
                        'kode' => 'MUTASI_BUKTI_TIDAK_DITEMUKAN',
                        'kategori' => 'referensi_hilang',
                        'mutasi_id' => (string) $mutasi->id,
                        'detail' => 'Mutasi kelebihan bayar menunjuk bukti pembayaran yang tidak ditemukan.',
                    ];
                    $barisBaru['cocok'] = false;
                } elseif (Desimal::lebihBesar($nominal, Desimal::dari((string) $bukti->nominal, 'nominal bukti'))) {
                    $temuan[] = [
                        'kode' => 'KELAPIHAN_MELAMPAUI_BUKTI',
                        'kategori' => 'nilai_tidak_logis',
                        'mutasi_id' => (string) $mutasi->id,
                        'detail' => sprintf(
                            'Kelebihan bayar %s melebihi nominal bukti %s.',
                            $nominal,
                            Desimal::dari((string) $bukti->nominal),
                        ),
                    ];
                    $barisBaru['cocok'] = false;
                }
            }

            $baris[] = $barisBaru;
        }

        return $baris;
    }

    // ═══════════════════════════════════════════════════════════════════
    // Piutang per invoice
    // ═══════════════════════════════════════════════════════════════════

    /**
     * @param  array<int, array<string, mixed>>  $temuan
     * @return array<int, array<string, mixed>>
     */
    private function rekonsiliasiInvoice(string $lembagaId, ?Carbon $cutoff, array &$temuan): array
    {
        $invoiceIds = $this->invoiceIdsTenant($lembagaId);

        if ($invoiceIds === []) {
            return [];
        }

        $baris = [];
        $totalPiutang = DesimalBukuBesar::nol();
        $coaIds = [];

        foreach ($invoiceIds as $invoiceId) {
            $invoice = Invoice::withoutGlobalScope('lembaga')->find($invoiceId);

            if (! $invoice) {
                continue;
            }

            $coaPiutangId = $this->invoiceAr->coaPiutangId($lembagaId, $invoice);

            if ($coaPiutangId === null) {
                // Akun piutang tidak dapat dipastikan tanpa jurnal yang
                // menunjuknya. Invoice tanpa jurnal apa pun bukan temuan —
                // invoice yang belum dibukuan memang belum punya akun.
                if ($this->invoicePunyaJurnal($lembagaId, $invoice)) {
                    $temuan[] = [
                        'kode' => 'PIUTANG_AKUN_TIDAK_TENTU',
                        'kategori' => 'pemetaan_coa_tidak_valid',
                        'invoice_id' => (string) $invoiceId,
                        'detail' => 'Akun piutang invoice ini tidak dapat dipastikan dari jurnal yang tercatat.',
                    ];
                }

                continue;
            }

            $coaIds[] = $coaPiutangId;

            $pembagian = $this->pembagianPiutang($lembagaId, $invoice, $coaPiutangId, $cutoff);

            $saldo = $this->saldoPiutangInvoice($lembagaId, $invoice, $coaPiutangId, $cutoff);

            // Identitas: saldo piutang = akrual − pembalik − kas − nonkas.
            // Selisihnya berarti ada jurnal yang menyentuh piutang invoice
            // ini tanpa kategori yang dikenal.
            $terjelaskan = DesimalBukuBesar::kurang(
                DesimalBukuBesar::kurang(
                    DesimalBukuBesar::kurang($pembagian['akrual'], $pembagian['pembalik']),
                    $pembagian['kas'],
                ),
                $pembagian['nonkas'],
            );

            $selisih = DesimalBukuBesar::kurang($saldo, $terjelaskan);

            if (! DesimalBukuBesar::samaDengan($selisih, DesimalBukuBesar::nol())) {
                $temuan[] = [
                    'kode' => 'PIUTANG_TIDAK_TERJELASKAN',
                    'kategori' => 'selisih_gl_subledger',
                    'invoice_id' => (string) $invoiceId,
                    'detail' => sprintf(
                        'Saldo piutang %s, piutang terjelaskan %s, selisih %s.',
                        $saldo,
                        $terjelaskan,
                        $selisih,
                    ),
                ];
            }

            if (DesimalBukuBesar::lebihKecil($saldo, DesimalBukuBesar::nol())) {
                $temuan[] = [
                    'kode' => 'PIUTANG_NEGATIF',
                    'kategori' => 'nilai_tidak_logis',
                    'invoice_id' => (string) $invoiceId,
                    'detail' => sprintf('Saldo piutang invoice %s.', $saldo),
                ];
            }

            $totalPiutang = DesimalBukuBesar::tambah($totalPiutang, $saldo);

            $baris[] = [
                'invoice_id' => (string) $invoiceId,
                'coa_piutang_id' => $coaPiutangId,
                'saldo_piutang' => $saldo,
                'kas' => $pembagian['kas'],
                'nonkas' => $pembagian['nonkas'],
                'akrual' => $pembagian['akrual'],
                'pembalik' => $pembagian['pembalik'],
                'selisih' => $selisih,
                'cocok' => DesimalBukuBesar::samaDengan($selisih, DesimalBukuBesar::nol()),
            ];
        }

        // Piutang di akun kendali harus sama dengan jumlah piutang invoice.
        // Selisihnya menunjuk jurnal piutang yang tidak dimiliki invoice
        // mana pun — jurnal yatim.
        $coaIdsUnik = array_values(array_unique($coaIds));
        $gl = $this->saldoPiutangGl($lembagaId, $cutoff, $coaIdsUnik);
        $piutangGl = $gl['nilai'];

        if ($piutangGl === null) {
            // Total GL di luar rentang `decimal(20,2)`. Nilainya dilaporkan
            // apa adanya — dipotong atau dibulatkan berarti mengubah
            // angka pembukuan supaya terlihat rapi.
            $temuan[] = [
                'kode' => 'NILAI_GL_DI_LUAR_RENTANG',
                'kategori' => 'nilai_tidak_logis',
                'detail' => sprintf(
                    'Total piutang di akun kendali %s berada di luar rentang decimal(20,2).',
                    $gl['mentah'],
                ),
            ];
        } else {
            $selisihGl = DesimalBukuBesar::kurang($totalPiutang, $piutangGl);

            if (! DesimalBukuBesar::samaDengan($selisihGl, DesimalBukuBesar::nol())) {
                $temuan[] = [
                    'kode' => 'PIUTANG_GL_TIDAK_SAMA_DENGAN_INVOICE',
                    'kategori' => 'selisih_gl_subledger',
                    'detail' => sprintf(
                        'Jumlah piutang invoice %s, piutang di akun kendali %s, selisih %s.',
                        $totalPiutang,
                        $piutangGl,
                        $selisihGl,
                    ),
                ];
            }
        }

        $this->periksaJurnalPiutangYatim($lembagaId, $cutoff, $coaIdsUnik, $temuan);

        return $baris;
    }

    /**
     * Jurnal yang menyentuh akun piutang tetapi tidak dimiliki invoice
     * mana pun pada tenant ini.
     *
     * @param  array<int, string>  $coaIds
     * @param  array<int, array<string, mixed>>  $temuan
     */
    private function periksaJurnalPiutangYatim(string $lembagaId, ?Carbon $cutoff, array $coaIds, array &$temuan): void
    {
        if ($coaIds === []) {
            return;
        }

        $invoiceIds = $this->invoiceIdsTenant($lembagaId);
        $buktiIds = [];

        foreach ($invoiceIds as $invoiceId) {
            foreach ($this->buktiIdsInvoice($invoiceId) as $buktiId) {
                $buktiIds[] = $buktiId;
            }
        }

        $mutasiIds = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $query = DB::table('jurnal_umum')
            ->join('jurnal_umum_detail', 'jurnal_umum_detail.jurnal_umum_id', '=', 'jurnal_umum.id')
            ->where('jurnal_umum.lembaga_id', $lembagaId)
            ->whereIn('jurnal_umum_detail.coa_id', $coaIds)
            ->distinct()
            ->select('jurnal_umum.id', 'jurnal_umum.ref_type', 'jurnal_umum.ref_id', 'jurnal_umum.tanggal');

        if ($cutoff) {
            $query->whereDate('jurnal_umum.tanggal', '<=', $cutoff->toDateString());
        }

        foreach ($query->get() as $jurnal) {
            $refType = (string) ($jurnal->ref_type ?? '');
            $refId = (string) ($jurnal->ref_id ?? '');

            $terjelaskan = match ($refType) {
                AccrualJournalService::REF_PENDAPATAN_INVOICE,
                AccrualJournalService::REF_PENDAPATAN_REVERSAL => in_array($refId, $invoiceIds, true),
                SettlementJournalService::REF_PIUTANG_SETTLEMENT => in_array($refId, $buktiIds, true),
                CustomerCreditPostingService::REF_TYPE_JURNAL => in_array($refId, $mutasiIds, true),
                default => false,
            };

            if (! $terjelaskan) {
                $temuan[] = [
                    'kode' => 'JURNAL_PIUTANG_TANPA_INVOICE',
                    'kategori' => 'jurnal_yatim',
                    'jurnal_id' => (string) $jurnal->id,
                    'ref_type' => $refType,
                    'detail' => sprintf(
                        'Jurnal %s menyentuh akun piutang tanpa invoice yang memegangnya.',
                        (string) $jurnal->id,
                    ),
                ];
            }
        }
    }

    /**
     * Bagi piutang invoice ke dalam kas, non-kas, dan komponen lain.
     *
     * @return array{akrual: string, pembalik: string, kas: string, nonkas: string, lainnya: string}
     */
    private function pembagianPiutang(
        string $lembagaId,
        Invoice $invoice,
        string $coaPiutangId,
        ?Carbon $cutoff,
    ): array {
        $akrual = DesimalBukuBesar::nol();
        $pembalik = DesimalBukuBesar::nol();
        $kas = DesimalBukuBesar::nol();
        $nonkas = DesimalBukuBesar::nol();
        $lainnya = DesimalBukuBesar::nol();

        foreach ($this->jurnalInvoiceTerjelaskan($lembagaId, $invoice, $cutoff) as $baris) {
            $debit = DesimalBukuBesar::nol();
            $kredit = DesimalBukuBesar::nol();

            foreach ($baris['jurnal']->details()->where('coa_id', $coaPiutangId)->get() as $detail) {
                $debit = DesimalBukuBesar::tambah($debit, DesimalBukuBesar::dari((string) $detail->debit, 'debit piutang'));
                $kredit = DesimalBukuBesar::tambah($kredit, DesimalBukuBesar::dari((string) $detail->kredit, 'kredit piutang'));
            }

            match ($baris['kategori']) {
                'akrual' => $akrual = DesimalBukuBesar::tambah($akrual, $debit),
                'pembalik' => $pembalik = DesimalBukuBesar::tambah($pembalik, $kredit),
                'kas' => $kas = DesimalBukuBesar::tambah($kas, $kredit),
                'nonkas' => $nonkas = DesimalBukuBesar::tambah(
                    $nonkas,
                    DesimalBukuBesar::kurang($kredit, $debit),
                ),
                default => $lainnya = DesimalBukuBesar::tambah(
                    $lainnya,
                    DesimalBukuBesar::kurang($kredit, $debit),
                ),
            };
        }

        return [
            'akrual' => $akrual,
            'pembalik' => $pembalik,
            'kas' => $kas,
            'nonkas' => $nonkas,
            'lainnya' => $lainnya,
        ];
    }

    /**
     * Jurnal invoice yang bisa dijelaskan, dikelompokkan menurut sumbernya.
     *
     * @return array<int, array{jurnal: JurnalUmum, kategori: string}>
     */
    private function jurnalInvoiceTerjelaskan(string $lembagaId, Invoice $invoice, ?Carbon $cutoff): array
    {
        $hasil = [];

        $akrual = $this->jurnalRef($lembagaId, AccrualJournalService::REF_PENDAPATAN_INVOICE, (string) $invoice->id);

        if ($akrual) {
            $hasil[] = ['jurnal' => $akrual, 'kategori' => 'akrual'];
        }

        $pembalik = $this->jurnalRef($lembagaId, AccrualJournalService::REF_PENDAPATAN_REVERSAL, (string) $invoice->id);

        if ($pembalik) {
            $hasil[] = ['jurnal' => $pembalik, 'kategori' => 'pembalik'];
        }

        foreach ($this->buktiIdsInvoice((string) $invoice->id) as $buktiId) {
            $j = $this->jurnalRef($lembagaId, SettlementJournalService::REF_PIUTANG_SETTLEMENT, $buktiId);

            if ($j) {
                $hasil[] = ['jurnal' => $j, 'kategori' => 'kas'];
            }
        }

        foreach ($this->mutasiInvoice((string) $invoice->id) as $mutasi) {
            $j = JurnalUmum::withoutGlobalScope('lembaga')->where('id', $mutasi->jurnal_umum_id)->first();

            if (! $j) {
                continue;
            }

            // Refund tidak menyentuh piutang: ia mengubah kewajiban
            // kredit pelanggan menjadi kas keluar.
            $kategori = (string) $mutasi->source_type === CustomerCreditMutation::SOURCE_RESERVASI_REFUND
                ? 'lainnya'
                : 'nonkas';

            $hasil[] = ['jurnal' => $j, 'kategori' => $kategori];
        }

        if ($cutoff) {
            $hasil = array_values(array_filter(
                $hasil,
                fn ($b) => ! Carbon::parse((string) $b['jurnal']->tanggal)->greaterThan($cutoff),
            ));
        }

        return $hasil;
    }

    /**
     * Saldo piutang invoice: debit dikurangi kredit pada akun piutang,
     * dihitung di luar kelas `InvoiceArService` supaya skala buku besar
     * (`decimal(20,2)`) dipakai tanpa melewati batas domain.
     */
    private function saldoPiutangInvoice(string $lembagaId, Invoice $invoice, string $coaPiutangId, ?Carbon $cutoff = null): string
    {
        $saldo = DesimalBukuBesar::nol();

        foreach ($this->jurnalInvoiceTerjelaskan($lembagaId, $invoice, $cutoff) as $baris) {
            foreach ($baris['jurnal']->details()->where('coa_id', $coaPiutangId)->get() as $detail) {
                $saldo = DesimalBukuBesar::tambah($saldo, DesimalBukuBesar::dari((string) $detail->debit, 'debit piutang'));
                $saldo = DesimalBukuBesar::kurang($saldo, DesimalBukuBesar::dari((string) $detail->kredit, 'kredit piutang'));
            }
        }

        return $saldo;
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * @return array<int, string>
     */
    private function invoiceIdsTenant(string $lembagaId): array
    {
        return DB::table('invoice')
            ->join('siklus_akreditasi', 'siklus_akreditasi.id', '=', 'invoice.siklus_id')
            ->where('siklus_akreditasi.lembaga_id', $lembagaId)
            ->pluck('invoice.id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function buktiIdsInvoice(string $invoiceId): array
    {
        return BuktiPembayaran::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoiceId)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * @return Collection<int, CustomerCreditMutation>
     */
    private function mutasiInvoice(string $invoiceId): Collection
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoiceId)
            ->orderBy('id')
            ->get();
    }

    private function jurnalRef(string $lembagaId, string $refType, string $refId): ?JurnalUmum
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('ref_type', $refType)
            ->where('ref_id', $refId)
            ->orderBy('id')
            ->first();
    }

    private function invoicePunyaJurnal(string $lembagaId, string $invoiceId): bool
    {
        $invoice = Invoice::withoutGlobalScope('lembaga')->find($invoiceId);

        if (! $invoice) {
            return false;
        }

        foreach ($this->jurnalInvoiceTerjelaskan($lembagaId, $invoice, null) as $baris) {
            if ($baris['jurnal']->details()->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Status terakhir percobaan pengembalian dana untuk sebuah reservasi.
     */
    private function statusRefundTerakhir(string $lembagaId, string $reservasiId): ?string
    {
        $catatan = AuditTrail::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('target_type', 'CustomerCreditReservation')
            ->where('target_id', $reservasiId)
            ->whereIn('aksi', [
                RefundOperationLedger::AKSI_DIMULAI,
                RefundOperationLedger::AKSI_TERKONFIRMASI,
                RefundOperationLedger::AKSI_GAGAL,
                RefundOperationLedger::AKSI_TIDAK_PASTI,
            ])
            ->get();

        $percobaan = [];

        foreach ($catatan as $baris) {
            $nomor = (int) (data_get($baris->data_sesudah, 'percobaan') ?? 0);

            if ($nomor < 1) {
                continue;
            }

            $percobaan[$nomor] ??= ['terminal' => null];

            if ($baris->aksi !== RefundOperationLedger::AKSI_DIMULAI) {
                $percobaan[$nomor]['terminal'] = (string) $baris->aksi;
            }
        }

        if ($percobaan === []) {
            return null;
        }

        $terakhir = max(array_keys($percobaan));

        return match ($percobaan[$terakhir]['terminal']) {
            RefundOperationLedger::AKSI_TERKONFIRMASI => RefundOperationLedger::STATUS_SELESAI,
            RefundOperationLedger::AKSI_GAGAL => RefundOperationLedger::STATUS_GAGAL,
            RefundOperationLedger::AKSI_TIDAK_PASTI => RefundOperationLedger::STATUS_TIDAK_PASTI,
            default => RefundOperationLedger::STATUS_TERBUKA,
        };
    }

    /**
     * Saldo piutang di akun kendali — debit dikurangi kredit, dibatasi
     * pada tanggal akuntansi jurnal.
     *
     * Nilai yang melebihi rentang `decimal(20,2)` dikembalikan sebagai
     * `null` bersama nilai mentahnya — bukan dipotong dan bukan
     * dibulatkan.
     *
     * @param  array<int, string>  $coaIds
     * @return array{nilai: string|null, mentah: string}
     */
    private function saldoPiutangGl(string $lembagaId, ?Carbon $cutoff, array $coaIds): array
    {
        if ($coaIds === []) {
            return ['nilai' => DesimalBukuBesar::nol(), 'mentah' => '0.00'];
        }

        $query = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.lembaga_id', $lembagaId)
            ->whereIn('jurnal_umum_detail.coa_id', $coaIds);

        if ($cutoff) {
            $query->whereDate('jurnal_umum.tanggal', '<=', $cutoff->toDateString());
        }

        $row = $query->selectRaw(
            'COALESCE(SUM(jurnal_umum_detail.debit), 0) as d, COALESCE(SUM(jurnal_umum_detail.kredit), 0) as k'
        )->first();

        $mentah = $this->teksAngka($row->d);
        $mentahKredit = $this->teksAngka($row->k);

        try {
            $saldo = DesimalBukuBesar::kurang(
                DesimalBukuBesar::dari($mentah, 'debit piutang'),
                DesimalBukuBesar::dari($mentahKredit, 'kredit piutang'),
            );
        } catch (\InvalidArgumentException) {
            return ['nilai' => null, 'mentah' => $mentah];
        }

        return ['nilai' => $saldo, 'mentah' => $mentah];
    }

    /**
     * Nilai agregat dari database ditulis sebagai string desimal.
     *
     * Driver mengembalikan `DECIMAL`/`NUMERIC` sebagai string, tapi kalau
     * suatu saat nilainya sampai ke driver sebagai float, nilainya tidak
     * boleh dibulatkan diam-diam: bentuk desimalnya dipakai apa adanya
     * supaya rentangnya bisa diperiksa, bukan disembunyikan.
     */
    private function teksAngka(mixed $nilai): string
    {
        if (is_float($nilai)) {
            return number_format($nilai, 2, '.', '');
        }

        return trim((string) $nilai);
    }

    /**
     * Kategori efek arus kas dari sumber mutasi.
     */
    private function kategoriEfek(string $sourceType): string
    {
        return match ($sourceType) {
            CustomerCreditMutation::SOURCE_RESERVASI_REFUND => 'kas_keluar',
            CustomerCreditMutation::SOURCE_BUKTI_PEMBAYARAN => 'nonkas',
            CustomerCreditMutation::SOURCE_RESERVASI => 'nonkas',
            default => 'lainnya',
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $baris
     */
    private function jumlahBaris(array $baris, string $kunci): string
    {
        $total = DesimalBukuBesar::nol();

        foreach ($baris as $b) {
            if (! array_key_exists($kunci, $b)) {
                continue;
            }

            $total = DesimalBukuBesar::tambah($total, DesimalBukuBesar::dari((string) $b[$kunci], $kunci));
        }

        return $total;
    }
}
