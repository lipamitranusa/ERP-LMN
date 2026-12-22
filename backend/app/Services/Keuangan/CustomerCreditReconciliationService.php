<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditCoaMappingException;
use App\Models\Coa;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditMutation;
use App\Models\CustomerCreditReservation;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rekonsiliasi kewajiban kredit pelanggan — **hanya baca**.
 *
 * Tiga definisi yang tidak boleh dicampur (lihat
 * `QA/BATCH_C1B_FINAL_SPECIFICATION.md` §5):
 *
 *   - **R-1** Saldo pelanggan = jumlah bertanda dari seluruh mutasi yang
 *     sudah diposting untuk pelanggan itu.
 *   - **R-2** Saldo akun kendali tenant = jumlah seluruh saldo pelanggan
 *     pada tenant itu.
 *   - **R-3** Saldo GL = jumlah dari `jurnal_umum_detail` untuk COA kendali.
 *
 * Layanan ini **tidak pernah menulis**. Selisih dilaporkan, bukan diperbaiki:
 * `customer_credit.saldo` adalah cache yang dihitung dari mutasi, dan
 * menimpanya dari hasil rekonsiliasi akan menghapus bukti selisih itu
 * sendiri.
 *
 * ## Tanggal akuntansi
 *
 * Rekonsiliasi historis memakai **tanggal posting akuntansi**
 * (`jurnal_umum.tanggal`), bukan `created_at`. Jurnal dengan tanggal
 * akuntansi lebih lama bisa dibuat belakangan; memakai `created_at` akan
 * salah_place mutasi itu pada periode yang salah.
 *
 * ## Yang dilaporkan sebagai temuan
 *
 *   - Jurnal yang hilang atau tidak valid.
 *   - Jurnal milik tenant lain.
 *   - Peristiwa sumber yang muncul lebih dari sekali.
 *   - Snapshot saldo yang tidak konsisten dengan rantai mutasi.
 *   - Selisih GL terhadap subledger.
 *   - Pemetaan akun kendali yang tidak valid.
 *   - Riwayat yang tidak ditopang (mutasi tanpa header, mutasi yang
 *     jurnalnya tidak bisa ditelusuri).
 */
class CustomerCreditReconciliationService
{
    public function __construct(
        private CustomerCreditCoaResolver $coaResolver,
        private CustomerCreditSaldoService $saldo,
    ) {}

    /**
     * Rekonsiliasi satu tenant.
     *
     * @param  Carbon|null  $cutoff  batas tanggal akuntansi; `null` = seluruh riwayat
     * @return array{
     *     lembaga_id: string,
     *     cutoff: string|null,
     *     pemetaan_coa: array{coa_id: string|null, kode: string|null, valid: bool, alasan: string|null},
     *     pelanggan: array<int, array<string, mixed>>,
     *     tenant: array{sum_saldo_pelanggan: string, saldo_gl_kendali: string, selisih: string, cocok: bool},
     *     temuan: array<int, array<string, mixed>>,
     *     ringkasan: array<string, int|bool>
     * }
     */
    public function tenant(string $lembagaId, ?Carbon $cutoff = null): array
    {
        $temuan = [];

        $pemetaan = $this->periksaPemetaan($lembagaId, $temuan);

        $pelanggan = $this->rekonsiliasiPelanggan($lembagaId, $cutoff, $temuan);

        $reservasi = $this->rekonsiliasiReservasi($lembagaId, $cutoff, $temuan);

        $sumSaldoPelanggan = Desimal::nol();

        foreach ($pelanggan as $baris) {
            $sumSaldoPelanggan = Desimal::tambah($sumSaldoPelanggan, $baris['saldo_mutasi']);
        }

        $saldoGl = $pemetaan['coa_id']
            ? $this->saldoGlKontrol($pemetaan['coa_id'], $cutoff)
            : Desimal::nol();

        $selisih = Desimal::kurang($sumSaldoPelanggan, $saldoGl);

        return [
            'lembaga_id' => $lembagaId,
            'cutoff' => $cutoff?->toDateString(),
            'pemetaan_coa' => $pemetaan,
            'pelanggan' => $pelanggan,
            'reservasi' => $reservasi['baris'],
            'tenant' => [
                'sum_saldo_pelanggan' => $sumSaldoPelanggan,
                'saldo_gl_kendali' => $saldoGl,
                'selisih' => $selisih,
                'cocok' => Desimal::samaDengan($selisih, Desimal::nol()),
            ],
            'temuan' => $temuan,
            'ringkasan' => [
                'jumlah_pelanggan' => count($pelanggan),
                'jumlah_temuan' => count($temuan),
                'jumlah_reservasi' => $reservasi['ringkasan']['jumlah_reservasi'],
                'total_reserved' => $reservasi['ringkasan']['total_reserved'],
                'total_posted' => $reservasi['ringkasan']['total_posted'],
                'total_available' => $reservasi['ringkasan']['total_available'],
                'pelanggan_selisih' => count(array_filter(
                    $pelanggan,
                    fn (array $b) => ! Desimal::samaDengan($b['saldo_mutasi'], $b['saldo_tercatat']),
                )),
                'pemetaan_valid' => $pemetaan['valid'],
            ],
        ];
    }

    /**
     * Rekonsiliasi level pelanggan: jumlah mutasi bertanda harus sama
     * dengan saldo yang tercatat.
     *
     * @param  array<int, array<string, mixed>>  $temuan
     * @return array<int, array<string, mixed>>
     */
    private function rekonsiliasiPelanggan(string $lembagaId, ?Carbon $cutoff, array &$temuan): array
    {
        $headers = CustomerCredit::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->orderBy('id')
            ->get();

        $hasil = [];

        foreach ($headers as $header) {
            $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
                ->where('customer_credit_id', $header->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            if ($mutasi->isEmpty()) {
                $temuan[] = [
                    'kode' => 'MUTASI_KOSONG',
                    'kategori' => 'riwayat_ditopang',
                    'customer_credit_id' => $header->id,
                    'detail' => 'Header kewajiban kredit pelanggan tanpa mutasi apa pun.',
                ];

                continue;
            }

            $baris = $this->rekonsiliasiMutasi($header, $mutasi, $cutoff, $temuan);

            $saldoMutasi = $baris['saldo_mutasi'];
            $saldoTercatat = Desimal::dari((string) $header->saldo, 'saldo tercatat');

            // Tanpa cut-off, saldo tercatat adalah saldo berjalan saat ini
            // dan harus sama dengan jumlah mutasi.
            //
            // Dengan cut-off, `saldo` header adalah saldo **sekarang** —
            // membandingkannya dengan saldo per cut-off akan selalu
            // melaporkan selisih palsu. Yang dibandingkan adalah saldo
            // berjalan per cut-off dengan snapshot terakhir dalam rentang
            // itu.
            if ($cutoff === null) {
                if (! Desimal::samaDengan($saldoMutasi, $saldoTercatat)) {
                    $temuan[] = [
                        'kode' => 'SELISIH_SALDO_PELANGGAN',
                        'kategori' => 'selisih_gl_subledger',
                        'customer_credit_id' => $header->id,
                        'faskes_id' => $header->faskes_id,
                        'detail' => sprintf(
                            'Saldo tercatat %s, jumlah mutasi %s. Selisih %s.',
                            $saldoTercatat,
                            $saldoMutasi,
                            Desimal::kurang($saldoTercatat, $saldoMutasi),
                        ),
                    ];
                }
            } elseif ($baris['jumlah_mutasi'] > 0
                && ! Desimal::samaDengan($saldoMutasi, $baris['saldo_setelah_terakhir'])) {
                $temuan[] = [
                    'kode' => 'SELISIH_SALDO_CUTOFF',
                    'kategori' => 'selisih_gl_subledger',
                    'customer_credit_id' => $header->id,
                    'faskes_id' => $header->faskes_id,
                    'detail' => sprintf(
                        'Saldo berjalan per cut-off %s, snapshot terakhir dalam rentang cut-off %s.',
                        $saldoMutasi,
                        $baris['saldo_setelah_terakhir'],
                    ),
                ];
            }

            $hasil[] = [
                'customer_credit_id' => $header->id,
                'faskes_id' => $header->faskes_id,
                'nama_pelanggan' => $header->nama_pelanggan,
                'status' => $header->status,
                'jumlah_mutasi' => $baris['jumlah_mutasi'],
                'saldo_mutasi' => $saldoMutasi,
                'saldo_tercatat' => $saldoTercatat,
                'selisih' => Desimal::kurang($saldoTercatat, $saldoMutasi),
                'cocok' => $cutoff === null
                    ? Desimal::samaDengan($saldoMutasi, $saldoTercatat)
                    : Desimal::samaDengan($saldoMutasi, $baris['saldo_setelah_terakhir']),
            ];
        }

        return $hasil;
    }

    /**
     * Rantai mutasi satu pelanggan: snapshot saldo harus mengikuti
     * jumlah bertanda dari mutasi sebelumnya.
     *
     * @param  Collection<int, CustomerCreditMutation>  $mutasi
     * @param  array<int, array<string, mixed>>  $temuan
     * @return array{saldo_mutasi: string, jumlah_mutasi: int, saldo_setelah_terakhir: string}
     */
    private function rekonsiliasiMutasi(
        CustomerCredit $header,
        Collection $mutasi,
        ?Carbon $cutoff,
        array &$temuan,
    ): array {
        $running = Desimal::nol();
        $jumlah = 0;
        $saldoTerakhir = Desimal::nol();

        /** @var array<string, array{count: int, mutasi: CustomerCreditMutation}> $perSumber */
        $perSumber = [];

        foreach ($mutasi as $m) {
            $jurnal = $this->jurnalMutasi($m);

            if (! $jurnal) {
                $temuan[] = [
                    'kode' => 'JURNAL_TIDAK_VALID',
                    'kategori' => 'jurnal_tidak_valid',
                    'mutasi_id' => $m->id,
                    'customer_credit_id' => $header->id,
                    'detail' => 'Mutasi menunjuk jurnal yang tidak ditemukan atau bukan jurnal milik tenant ini.',
                ];

                continue;
            }

            if ((string) $jurnal->lembaga_id !== (string) $header->lembaga_id) {
                $temuan[] = [
                    'kode' => 'JURNAL_LINTAS_TENANT',
                    'kategori' => 'jurnal_lintas_tenant',
                    'mutasi_id' => $m->id,
                    'customer_credit_id' => $header->id,
                    'detail' => 'Jurnal mutasi tercatat pada tenant berbeda.',
                ];
            }

            // Tanggal akuntansi — bukan created_at.
            $tanggalAkuntansi = Carbon::parse((string) $jurnal->tanggal);

            if ($cutoff && $tanggalAkuntansi->greaterThan($cutoff)) {
                continue;
            }

            $kunciSumber = $m->source_type.'|'.$m->source_id;

            if (! isset($perSumber[$kunciSumber])) {
                $perSumber[$kunciSumber] = ['count' => 0, 'mutasi' => $m];
            }

            $perSumber[$kunciSumber]['count']++;

            $bertanda = $m->arah === CustomerCreditMutation::ARAH_KURANG
                ? Desimal::kurang(Desimal::nol(), Desimal::dari((string) $m->nominal))
                : Desimal::dari((string) $m->nominal);

            $sebelum = $running;
            $running = Desimal::tambah($running, $bertanda);
            $saldoTerakhir = $running;
            $jumlah++;

            if (! Desimal::samaDengan(Desimal::dari((string) $m->saldo_sebelum), $sebelum)) {
                $temuan[] = [
                    'kode' => 'SNAPSHOT_TIDAK_KONSISTEN',
                    'kategori' => 'snapshot_tidak_konsisten',
                    'mutasi_id' => $m->id,
                    'customer_credit_id' => $header->id,
                    'detail' => sprintf(
                        'Saldo sebelum pada mutasi %s, rantai mutasi menghasilkan %s.',
                        (string) $m->saldo_sebelum,
                        $sebelum,
                    ),
                ];
            }

            if (! Desimal::samaDengan(Desimal::dari((string) $m->saldo_setelah), $running)) {
                $temuan[] = [
                    'kode' => 'SNAPSHOT_TIDAK_KONSISTEN',
                    'kategori' => 'snapshot_tidak_konsisten',
                    'mutasi_id' => $m->id,
                    'customer_credit_id' => $header->id,
                    'detail' => sprintf(
                        'Saldo sesudah pada mutasi %s, rantai mutasi menghasilkan %s.',
                        (string) $m->saldo_setelah,
                        $running,
                    ),
                ];
            }
        }

        foreach ($perSumber as $per) {
            if ($per['count'] > 1) {
                $temuan[] = [
                    'kode' => 'PERISTIWA_SUMBER_GANDA',
                    'kategori' => 'peristiwa_sumber_ganda',
                    'mutasi_id' => $per['mutasi']->id,
                    'detail' => sprintf(
                        'Peristiwa sumber %s|%s muncul %d kali pada pelanggan ini.',
                        (string) $per['mutasi']->source_type,
                        (string) $per['mutasi']->source_id,
                        $per['count'],
                    ),
                ];
            }
        }

        return ['saldo_mutasi' => $running, 'jumlah_mutasi' => $jumlah, 'saldo_setelah_terakhir' => $saldoTerakhir];
    }

    /**
     * Rekonsiliasi reservasi (Batch C.2A).
     *
     * Yang diperiksa:
     *
     *   - Setiap reservasi `dieksekusi` punya **tepat satu** mutasi
     *     alokasi yang menunjuknya. Tanpa itu, saldo obligation dan saldo
     *     mutasi tidak bisa dicocokkan.
     *   - Setiap reservasi yang **belum** dieksekusi tidak boleh punya
     *     mutasi alokasi — kalau punya, berarti dana sudah terpakai
     *     padahal persetujuan belum mengubah statusnya.
     *   - Mutasi alokasi yang menunjuk reservasi yang tidak ada (atau
     *     milik tenant lain) adalah riwayat tanpa sumber.
     *   - Saldo tersedia negatif adalah **pelanggaran invarian**. Nilai
     *     dilaporkan apa adanya, tidak dijepitkan menjadi nol.
     *   - Reservasi yang disetujui melebihi saldo posted berarti penguncian
     *     dana lebih besar dari kewajiban yang ada.
     *
     * @param  array<int, array<string, mixed>>  $temuan
     * @return array{baris: array<int, array<string, mixed>>, ringkasan: array<string, mixed>}
     */
    private function rekonsiliasiReservasi(string $lembagaId, ?Carbon $cutoff, array &$temuan): array
    {
        $reservasi = CustomerCreditReservation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $baris = [];

        $totalReserved = Desimal::nol();
        $totalPosted = Desimal::nol();

        /** @var array<string, bool> $pelangganTerhitung */
        $pelangganTerhitung = [];

        foreach ($reservasi as $r) {
            $mutasi = $this->mutasiReservasi($lembagaId, (string) $r->id);

            $tanggalAkuntansi = $this->tanggalReservasi($r);

            if ($cutoff && $tanggalAkuntansi !== null && $tanggalAkuntansi->greaterThan($cutoff)) {
                continue;
            }

            $jumlahMutasi = $mutasi->count();

            if ($r->status === CustomerCreditReservation::STATUS_DIEXECUTE && $jumlahMutasi !== 1) {
                $temuan[] = [
                    'kode' => 'RESERVASI_EKSEKUSI_TANPA_MUTASI',
                    'kategori' => 'riwayat_ditopang',
                    'reservasi_id' => $r->id,
                    'customer_credit_id' => $r->customer_credit_id,
                    'detail' => sprintf(
                        'Reservasi berstatus "%s" harus punya tepat satu mutasi alokasi, ditemukan %d.',
                        CustomerCreditReservation::STATUS_DIEXECUTE,
                        $jumlahMutasi,
                    ),
                ];
            }

            if ($r->status !== CustomerCreditReservation::STATUS_DIEXECUTE && $jumlahMutasi > 0) {
                $temuan[] = [
                    'kode' => 'RESERVASI_BELUM_DIEKSEKUSI_PUNYA_MUTASI',
                    'kategori' => 'riwayat_ditopang',
                    'reservasi_id' => $r->id,
                    'customer_credit_id' => $r->customer_credit_id,
                    'detail' => sprintf(
                        'Reservasi berstatus "%s" tidak boleh punya mutasi alokasi, ditemukan %d.',
                        (string) $r->status,
                        $jumlahMutasi,
                    ),
                ];
            }

            if ($jumlahMutasi > 1) {
                $temuan[] = [
                    'kode' => 'MUTASI_RESERVASI_GANDA',
                    'kategori' => 'peristiwa_sumber_ganda',
                    'reservasi_id' => $r->id,
                    'customer_credit_id' => $r->customer_credit_id,
                    'detail' => sprintf('Reservasi ditunjuk %d mutasi alokasi, paling banyak satu.', $jumlahMutasi),
                ];
            }

            if ($r->tipe === CustomerCreditReservation::TIPE_ALOKASI
                && $r->status === CustomerCreditReservation::STATUS_DIEXECUTE
                && $r->invoice_id
                && ! $this->adaSubledgerAlokasi((string) $r->invoice_id)) {
                $temuan[] = [
                    'kode' => 'ALOKASI_TANPA_SUBLEDGER',
                    'kategori' => 'riwayat_ditopang',
                    'reservasi_id' => $r->id,
                    'customer_credit_id' => $r->customer_credit_id,
                    'detail' => 'Alokasi yang dieksekusi tidak punya entri subledger pada invoice tujuan.',
                ];
            }

            $saldo = $this->saldo->saldo($lembagaId, (string) $r->customer_credit_id);

            if (Desimal::lebihKecil($saldo['available'], Desimal::nol())) {
                $temuan[] = [
                    'kode' => 'SALDO_TERSEDIA_NEGATIF',
                    'kategori' => 'pelanggaran_invarian',
                    'reservasi_id' => $r->id,
                    'customer_credit_id' => $r->customer_credit_id,
                    'detail' => sprintf(
                        'Saldo tersedia %s (posted %s, reserved %s). Saldo tersedia negatif adalah '
                        .'pelanggaran invarian dan tidak dijepitkan menjadi nol.',
                        $saldo['available'],
                        $saldo['posted'],
                        $saldo['reserved'],
                    ),
                ];
            }

            if ($r->status === CustomerCreditReservation::STATUS_DISETUJUI
                && Desimal::lebihBesar((string) $r->nominal, $saldo['posted'])) {
                $temuan[] = [
                    'kode' => 'RESERVASI_MELAMPAUI_POSTED',
                    'kategori' => 'pelanggaran_invarian',
                    'reservasi_id' => $r->id,
                    'customer_credit_id' => $r->customer_credit_id,
                    'detail' => sprintf(
                        'Reservasi disetujui %s, sedangkan saldo posted hanya %s.',
                        (string) $r->nominal,
                        $saldo['posted'],
                    ),
                ];
            }

            if ($r->status === CustomerCreditReservation::STATUS_DISETUJUI) {
                $totalReserved = Desimal::tambah($totalReserved, (string) $r->nominal);
            }

            // Saldo posted dihitung sekali per pelanggan, bukan sekali per
            // reservasi — kalau tidak, pelanggan dengan beberapa reservasi
            // akan dihitung berkali-kali.
            if (! isset($pelangganTerhitung[(string) $r->customer_credit_id])) {
                $pelangganTerhitung[(string) $r->customer_credit_id] = true;
                $totalPosted = Desimal::tambah($totalPosted, $saldo['posted']);
            }

            $baris[] = [
                'reservasi_id' => (string) $r->id,
                'customer_credit_id' => (string) $r->customer_credit_id,
                'invoice_id' => $r->invoice_id ? (string) $r->invoice_id : null,
                'tipe' => (string) $r->tipe,
                'nominal' => (string) $r->nominal,
                'status' => (string) $r->status,
                'jumlah_mutasi_alokasi' => $jumlahMutasi,
                'posted' => $saldo['posted'],
                'reserved' => $saldo['reserved'],
                'available' => $saldo['available'],
            ];
        }

        $this->periksaMutasiReservasiYatim($lembagaId, $temuan);

        return [
            'baris' => $baris,
            'ringkasan' => [
                'jumlah_reservasi' => count($baris),
                'total_reserved' => $totalReserved,
                'total_posted' => $totalPosted,
                'total_available' => Desimal::kurang($totalPosted, $totalReserved),
            ],
        ];
    }

    /**
     * Mutasi reservasi yang menunjuk reservasi yang tidak ada pada tenant ini.
     */
    private function periksaMutasiReservasiYatim(string $lembagaId, array &$temuan): void
    {
        $mutasi = CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereIn('source_type', [
                CustomerCreditMutation::SOURCE_RESERVASI,
                CustomerCreditMutation::SOURCE_RESERVASI_REFUND,
            ])
            ->get();

        foreach ($mutasi as $m) {
            $ada = CustomerCreditReservation::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->whereKey((string) $m->source_id)
                ->exists();

            if (! $ada) {
                $temuan[] = [
                    'kode' => 'MUTASI_RESERVASI_YATIM',
                    'kategori' => 'riwayat_ditopang',
                    'mutasi_id' => $m->id,
                    'customer_credit_id' => $m->customer_credit_id,
                    'detail' => sprintf(
                        'Mutasi reservasi menunjuk reservasi %s yang tidak ada pada tenant ini.',
                        (string) $m->source_id,
                    ),
                ];
            }
        }
    }

    /**
     * Mutasi reservasi yang menunjuk satu reservasi.
     *
     * @return Collection<int, CustomerCreditMutation>
     */
    private function mutasiReservasi(string $lembagaId, string $reservasiId): Collection
    {
        return CustomerCreditMutation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereIn('source_type', [
                CustomerCreditMutation::SOURCE_RESERVASI,
                CustomerCreditMutation::SOURCE_RESERVASI_REFUND,
            ])
            ->where('source_id', $reservasiId)
            ->get();
    }

    /**
     * Tanggal akuntansi reservasi — tanggal mutasi alokasinya kalau ada,
     * kalau tidak, tanggal decisinya, kalau tidak, tanggal dibuatnya.
     */
    private function tanggalReservasi(CustomerCreditReservation $r): ?Carbon
    {
        $mutasi = $this->mutasiReservasi((string) $r->lembaga_id, (string) $r->id)->first();

        if ($mutasi && ! empty($mutasi->jurnal_umum_id)) {
            $jurnal = JurnalUmum::withoutGlobalScope('lembaga')->find($mutasi->jurnal_umum_id);

            if ($jurnal) {
                return Carbon::parse((string) $jurnal->tanggal);
            }
        }

        if ($r->decided_at) {
            return Carbon::parse($r->decided_at);
        }

        return $r->created_at ? Carbon::parse($r->created_at) : null;
    }

    /**
     * Apakah invoice punya entri subledger alokasi kredit.
     */
    private function adaSubledgerAlokasi(string $invoiceId): bool
    {
        return LedgerEntry::withoutGlobalScope('lembaga')
            ->where('invoice_id', $invoiceId)
            ->where('tipe', LedgerEntry::TIPE_ALOKASI_KREDIT)
            ->exists();
    }

    /**
     * Jurnal milik mutasi — tanpa global scope tenant, karena yang dicari
     * justru jurnal yang salah tenant.
     */
    private function jurnalMutasi(CustomerCreditMutation $mutasi): ?JurnalUmum
    {
        if (empty($mutasi->jurnal_umum_id)) {
            return null;
        }

        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('id', $mutasi->jurnal_umum_id)
            ->first();
    }

    /**
     * Saldo akun kendali di buku besar.
     *
     * Akun kendali ber saldo normal kredit, jadi saldo = kredit − debit.
     */
    private function saldoGlKontrol(string $coaId, ?Carbon $cutoff): string
    {
        $query = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum_detail.coa_id', $coaId);

        if ($cutoff) {
            $query->whereDate('jurnal_umum.tanggal', '<=', $cutoff->toDateString());
        }

        $row = $query->selectRaw(
            'COALESCE(SUM(jurnal_umum_detail.debit), 0) as d, COALESCE(SUM(jurnal_umum_detail.kredit), 0) as k'
        )->first();

        $debit = Desimal::dari((string) $row->d, 'debit akun kendali');
        $kredit = Desimal::dari((string) $row->k, 'kredit akun kendali');

        return Desimal::kurang($kredit, $debit);
    }

    /**
     * Pemetaan akun kendali tenant — termasuk apakah ia bisa dipakai.
     *
     * @param  array<int, array<string, mixed>>  $temuan
     * @return array{coa_id: string|null, kode: string|null, valid: bool, alasan: string|null}
     */
    private function periksaPemetaan(string $lembagaId, array &$temuan): array
    {
        try {
            $coa = $this->coaResolver->resolve($lembagaId);

            return [
                'coa_id' => (string) $coa->id,
                'kode' => (string) $coa->kode,
                'valid' => true,
                'alasan' => null,
            ];
        } catch (CustomerCreditCoaMappingException $e) {
            $temuan[] = [
                'kode' => 'PEMETAAN_COA_TIDAK_VALID',
                'kategori' => 'pemetaan_coa_tidak_valid',
                'detail' => $e->getMessage(),
            ];

            $coaId = null;
            $kode = null;

            $lembaga = Lembaga::find($lembagaId);

            if ($lembaga && ! empty($lembaga->customer_credit_liability_coa_id)) {
                $coaId = (string) $lembaga->customer_credit_liability_coa_id;
                $coa = Coa::withoutGlobalScope('lembaga')->find($coaId);
                $kode = $coa ? (string) $coa->kode : null;
            }

            return [
                'coa_id' => $coaId,
                'kode' => $kode,
                'valid' => false,
                'alasan' => $e->getMessage(),
            ];
        }
    }
}
