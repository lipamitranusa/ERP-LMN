<?php

namespace App\Services\Keuangan;

use App\Models\Coa;
use App\Models\HutangPajak;
use App\Models\LedgerEntry;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * TaxReconciliationService — rekonsiliasi read-only antara akun
 * kewajiban pajak di buku besar (GL) dan subledger `hutang_pajak`.
 *
 * Prinsip yang dipegang (ADR-12, `PO_APPROVED`):
 *
 *   - **Dua sisi dihitung dari sumber yang berbeda.** Sisi GL dibaca dari
 *     `jurnal_umum_detail` (kredit dikurangi debit). Sisi subledger dibaca
 *     dari `hutang_pajak` (kewajiban yang diakui dikurangi yang benar-benar
 *     disetor). Tidak ada sisi yang disalin dari sisi lain dan tidak ada
 *     total yang diturunkan dari query yang sama.
 *   - **Selisih diklasifikasi, tidak pernah dipaksa jadi nol.** Tidak ada
 *     penulisan ke saldo mana pun: layanan ini read-only.
 *   - **Tenant-aware.** Seluruh data dibatasi satu lembaga; referensi
 *     lintas tenant dilaporkan sebagai temuan, bukan ikut dijumlahkan.
 *   - **Provenance-less bukan "cocok".** Kewajiban tanpa sumber yang bisa
 *     ditelusuri dilaporkan sebagai indeterminate, bukan sebagai pasangan
 *     yang seimbang.
 *
 * Pemetaan jenis pajak → akun kontrol yang dipakai layanan ini hanya
 * PPh 21 Bukan Pegawai → 2102 (Utang PPh 21). Jenis pajak lain (PPN dkk.)
 * belum punya pemetaan yang disahkan, jadi tidak dicampur.
 */
class TaxReconciliationService
{
    /**
     * Pemetaan jenis pajak → kode akun kontrol GL yang didukung.
     *
     * @var array<string, string>
     */
    public const PEMETAAN_DIDUKUNG = [
        HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI => SettlementJournalService::COA_UTANG_PPH21,
    ];

    // ─── Kategori temuan ───────────────────────────────────────────────────

    public const KATEGORI_COCOK = 'cocok';

    public const KATEGORI_GL_TANPA_SUBLEDGER = 'gl_tanpa_subledger';

    public const KATEGORI_SUBLEDGER_TANPA_GL = 'subledger_tanpa_gl';

    public const KATEGORI_SELISIH_NOMINAL = 'selisih_nominal';

    public const KATEGORI_DUPLIKAT = 'duplikat';

    public const KATEGORI_TANPA_PROVENANCE = 'tanpa_provenance';

    public const KATEGORI_TANPA_LEGITIMASI_TENANT = 'referensi_lintas_tenant';

    public const KATEGORI_PELUNASAN_TANPA_JURNAL = 'pelunasan_tanpa_jurnal';

    public const KATEGORI_JURNAL_TANPA_KEWAJIBAN = 'jurnal_tanpa_kewajiban';

    /**
     * Setor yang tercatat di GL tanpa bukti setor yang sudah
     * diverifikasi. Bukti wajib ada sebelum setor dianggap sah —
     * tanpa bukti, kredit bank hanya pengakuan kas yang tak
     * terverifikasi.
     */
    public const KATEGORI_PELUNASAN_TANPA_BUKTI = 'pelunasan_tanpa_bukti';

    public const KATEGORI_TIDAK_DAPAT_DILAKUKAN = 'tidak_dapat_dilakukan';

    /**
     * Rekonsiliasi satu jenis pajak untuk satu lembaga sampai satu tanggal.
     *
     * @return array{
     *     lemma_id: string,
     *     jenis_pajak: string,
     *     coa: array{id: string|null, kode: string, nama: string|null, is_aktif: bool},
     *     sampai_tanggal: string,
     *     gl: array{kredit: string, debit: string, saldo: string, jumlah_jurnal: int},
     *     subledger: array{kewajiban_diakui: string, disetor_sampai_batas: string, sisa: string, jumlah_kewajiban: int},
     *     selisih: string,
     *     status: string,
     *     ringkasan: array{cocok: int, selisih: int, tidak_dapat_dilakukan: int},
     *     item: array<int, array<string, mixed>>,
     *     keterbatasan: array<int, string>
     * }
     */
    public function rekonsiliasi(
        string $lembagaId,
        ?Carbon $sampai = null,
        string $jenisPajak = HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI,
    ): array {
        if (! isset(self::PEMETAAN_DIDUKUNG[$jenisPajak])) {
            throw new \InvalidArgumentException(sprintf(
                'Jenis pajak "%s" belum punya pemetaan akun kontrol yang disahkan.',
                $jenisPajak,
            ));
        }

        $kodeCoa = self::PEMETAAN_DIDUKUNG[$jenisPajak];
        $batas = ($sampai ? Carbon::parse($sampai) : Carbon::now())->toDateString();

        $coa = $this->cariCoaKontrol($kodeCoa, $lembagaId);

        $item = [];
        $jurnalGL = $this->jurnalGL($coa?->id, $lembagaId, $batas);
        $subledger = $this->kewajibanSubledger($lembagaId, $batas, $jenisPajak);
        $kewajiban = $subledger['milik'];

        $terpakai = [];

        // ── Sisi GL: setiap jurnal yang menyentuh akun kewajiban pajak ──
        foreach ($jurnalGL as $j) {
            $kategori = self::KATEGORI_COCOK;
            $hutangId = null;
            $nominalSub = null;
            $keterangan = null;
            $redaksiLintasTenant = false;

            if ($j['ref_type'] === AccrualJournalService::REF_BEBAN_HONOR) {
                // Pengakuan beban honor: sumber event = ledger entry.
                $hutangId = HutangPajakService::idObyekPajak($j['ref_id']);
                $row = $kewajiban[$hutangId] ?? null;
                if (! $row) {
                    $kategori = self::KATEGORI_GL_TANPA_SUBLEDGER;
                    $keterangan = 'Pengakuan PPh 21 di GL tidak punya baris hutang_pajak untuk event yang sama.';
                } else {
                    $terpakai[$hutangId] = true;
                    $nominalSub = $row['jumlah_pajak'];
                    if (! Desimal::samaDengan($nominalSub, $j['nominal'])) {
                        $kategori = self::KATEGORI_SELISIH_NOMINAL;
                        $keterangan = 'Nominal PPh 21 di GL dan di subledger tidak sama.';
                    }
                }
            } elseif ($j['ref_type'] === SettlementJournalService::REF_AP_PAJAK_SETTLEMENT) {
                $hutangId = $j['ref_id'];
                $row = $kewajiban[$hutangId] ?? null;
                if (! $row) {
                    // Kewajiban yang dirujuk mungkin milik lemma lain.
                    // Yang dilaporkan hanya fakta crossing-nya, bukan
                    // data keuangan lemma lain.
                    if ($this->tenantKewajiban((string) $hutangId) !== null) {
                        $kategori = self::KATEGORI_TANPA_LEGITIMASI_TENANT;
                        $keterangan = 'Jurnal setor PPh 21 merujuk kewajiban milik lemma lain.';

                        // Identitas kewajiban milik tenant lain tidak
                        // boleh ikut ke laporan tenant ini. Yang
                        // ditampilkan cukup jurnal milik tenant ini.
                        $redaksiLintasTenant = true;
                    } else {
                        $kategori = self::KATEGORI_JURNAL_TANPA_KEWAJIBAN;
                        $keterangan = 'Jurnal setor PPh 21 tidak punya kewajiban pajak yang sesuai.';
                    }
                } else {
                    $terpakai[$hutangId] = true;

                    if (! $row['bukti_verifikasi']) {
                        $kategori = self::KATEGORI_PELUNASAN_TANPA_BUKTI;
                        $keterangan = 'Jurnal setor PPh 21 dibuat tanpa bukti setor yang sudah diverifikasi.';
                    }
                }
            } else {
                $kategori = self::KATEGORI_JURNAL_TANPA_KEWAJIBAN;
                $keterangan = 'Jurnal pada akun kewajiban pajak tanpa sumber pajak yang dikenali (mis. jurnal manual).';
            }

            $item[] = $this->barisItem($kategori, [
                'sisi' => 'gl',
                'jurnal_id' => $j['id'],
                'jurnal_nomor' => $j['nomor'],
                'tanggal' => $j['tanggal'],
                'ref_type' => $j['ref_type'],
                'ref_id' => ($redaksiLintasTenant ?? false) ? null : $j['ref_id'],
                'hutang_id' => ($redaksiLintasTenant ?? false) ? null : $hutangId,
                'nominal_gl' => $j['nominal'],
                'nominal_subledger' => $nominalSub,
                'keterangan' => $keterangan,
            ]);
        }

        // ── Sisi subledger: kewajiban yang belum tertangani ────────────────
        //
        // Baris yang tidak bisa diatribusikan ke lemma ini sudah disaring
        // di `kewajibanSubledger()` — jadi yang tersisa di sini pasti
        // milik lemma aktif.
        foreach ($kewajiban as $hutangId => $row) {
            if (isset($terpakai[$hutangId])) {
                continue;
            }

            $kategori = self::KATEGORI_SUBLEDGER_TANPA_GL;
            $keterangan = 'Kewajiban pajak di subledger tidak punya pengakuan PPh 21 di GL.';

            if ($row['sumber'] === 'tanpa_sumber') {
                $kategori = self::KATEGORI_TANPA_PROVENANCE;
                $keterangan = 'Kewajiban pajak tanpa sumber event yang bisa ditelusuri — tidak boleh dianggap cocok.';
            }

            if ($row['sudah_dipotong'] && ! $row['ada_jurnal_pelunasan']) {
                $kategori = self::KATEGORI_PELUNASAN_TANPA_JURNAL;
                $keterangan = 'Kewajiban ditandai lunas tetapi jurnal setor PPh 21 belum dibuat.';

                if (! $row['bukti_verifikasi']) {
                    $keterangan .= ' Bukti setor yang sudah diverifikasi juga belum tersedia.';
                }
            } elseif ($row['duplikat']) {
                $kategori = self::KATEGORI_DUPLIKAT;
                $keterangan = 'Lebih dari satu kewajiban pajak berasal dari event sumber yang sama.';
            }

            $item[] = $this->barisItem($kategori, [
                'sisi' => 'subledger',
                'hutang_id' => $hutangId,
                'tanggal_pengakuan' => $row['tanggal_pengakuan'],
                'tanggal_pemotongan' => $row['tanggal_pemotongan'],
                'nominal_subledger' => $row['jumlah_pajak'],
                'keterangan' => $keterangan,
            ]);
        }

        // ── Total kedua sisi, dihitung terpisah ───────────────────────────
        $glSaldo = $this->saldoGL($coa?->id, $lembagaId, $batas);
        $subSisa = $this->sisaSubledger($kewajiban, $batas);

        $selisih = Desimal::kurang($glSaldo, $subSisa);

        $ringkasan = [
            'cocok' => 0,
            'selisih' => 0,
            'tidak_dapat_dilakukan' => 0,
        ];

        foreach ($item as $baris) {
            if ($baris['kategori'] === self::KATEGORI_COCOK) {
                $ringkasan['cocok']++;
            } elseif (in_array($baris['kategori'], [
                self::KATEGORI_TANPA_PROVENANCE,
                self::KATEGORI_TIDAK_DAPAT_DILAKUKAN,
            ], true)) {
                $ringkasan['tidak_dapat_dilakukan']++;
            } else {
                $ringkasan['selisih']++;
            }
        }

        return [
            'lembaga_id' => $lembagaId,
            'jenis_pajak' => $jenisPajak,
            'coa' => [
                'id' => $coa?->id,
                'kode' => $kodeCoa,
                'nama' => $coa?->nama,
                'is_aktif' => (bool) ($coa?->is_aktif ?? false),
            ],
            'sampai_tanggal' => $batas,
            'gl' => [
                'kredit' => $this->totalGL($coa?->id, $lembagaId, $batas, 'kredit'),
                'debit' => $this->totalGL($coa?->id, $lembagaId, $batas, 'debit'),
                'saldo' => $glSaldo,
                'jumlah_jurnal' => count($jurnalGL),
            ],
            'subledger' => [
                'kewajiban_diakui' => $this->jumlahKewajiban($kewajiban, $batas),
                'disetor_sampai_batas' => $this->jumlahDisetor($kewajiban, $batas),
                'sisa' => $subSisa,
                'jumlah_kewajiban' => count($kewajiban),
            ],
            'selisih' => $selisih,
            'status' => $this->statusRekonsiliasi($selisih, $subledger, $ringkasan),
            'ringkasan' => $ringkasan,
            'item' => $item,
            'keterbatasan' => $this->keterbatasan($coa, $subledger),
        ];
    }

    // ─── Sisi GL ────────────────────────────────────────────────────────────

    /**
     * Jurnal-jurnal yang menyentuh akun kewajiban pajak (dengan nominal
     * per jurnal pada akun tersebut).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function jurnalGL(?string $coaId, string $lembagaId, string $batas): Collection
    {
        if (! $coaId) {
            return collect();
        }

        $jurnals = DB::table('jurnal_umum')
            ->where('lembaga_id', $lembagaId)
            ->where('tanggal', '<=', $batas)
            ->whereExists(function ($q) use ($coaId) {
                $q->select(DB::raw(1))
                    ->from('jurnal_umum_detail')
                    ->whereColumn('jurnal_umum_detail.jurnal_umum_id', 'jurnal_umum.id')
                    ->where('jurnal_umum_detail.coa_id', $coaId);
            })
            ->orderBy('tanggal')
            ->orderBy('id')
            ->get(['id', 'nomor', 'tanggal', 'ref_type', 'ref_id']);

        $hasil = collect();

        if ($jurnals->isEmpty()) {
            return $hasil;
        }

        $detail = DB::table('jurnal_umum_detail')
            ->whereIn('jurnal_umum_id', $jurnals->pluck('id')->all())
            ->where('coa_id', $coaId)
            ->get(['jurnal_umum_id', 'kredit', 'debit']);

        $perJurnal = [];

        foreach ($detail as $d) {
            $id = $d->jurnal_umum_id;
            $perJurnal[$id] ??= ['kredit' => Desimal::nol(), 'debit' => Desimal::nol()];
            $perJurnal[$id]['kredit'] = Desimal::tambah($perJurnal[$id]['kredit'], Desimal::dari((string) $d->kredit, 'kredit jurnal'));
            $perJurnal[$id]['debit'] = Desimal::tambah($perJurnal[$id]['debit'], Desimal::dari((string) $d->debit, 'debit jurnal'));
        }

        foreach ($jurnals as $j) {
            $kredit = $perJurnal[$j->id]['kredit'] ?? Desimal::nol();
            $debit = $perJurnal[$j->id]['debit'] ?? Desimal::nol();

            $hasil->push([
                'id' => $j->id,
                'nomor' => $j->nomor,
                'tanggal' => $j->tanggal,
                'ref_type' => $j->ref_type,
                'ref_id' => $j->ref_id,
                'nominal' => Desimal::kurang($kredit, $debit),
                'kredit' => $kredit,
                'debit' => $debit,
            ]);
        }

        return $hasil;
    }

    private function saldoGL(?string $coaId, string $lembagaId, string $batas): string
    {
        if (! $coaId) {
            return Desimal::nol();
        }

        $jumlah = DesimalSql::jumlah($this->queryGL($coaId, $lembagaId, $batas), 'kredit', 'debit');

        return Desimal::kurang($jumlah['kredit'], $jumlah['debit']);
    }

    private function totalGL(?string $coaId, string $lembagaId, string $batas, string $kolom): string
    {
        if (! $coaId) {
            return Desimal::nol();
        }

        return DesimalSql::jumlah($this->queryGL($coaId, $lembagaId, $batas), $kolom)[$kolom];
    }

    /**
     * Query dasar sisi GL: detail jurnal pada akun tertentu, terbatas pada
     * satu lembaga dan satu batas tanggal akuntansi.
     */
    private function queryGL(string $coaId, string $lembagaId, string $batas): Builder
    {
        return DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.lembaga_id', $lembagaId)
            ->where('jurnal_umum.tanggal', '<=', $batas)
            ->where('jurnal_umum_detail.coa_id', $coaId);
    }

    // ─── Sisi subledger ────────────────────────────────────────────────────

    /**
     * Kewajiban pajak beserta provenance dan kepemilikan tenant-nya.
     *
     * Kepemilikan tenant dibuktikan lewat `TaxProvenanceResolver`: kolom
     * `lembaga_id` eksplisit untuk baris baru, atau relasi yang sudah
     * terbukti (ledger entry → siklus, pembayaran honor → detail → siklus)
     * untuk baris legacy. Akun pembuat tidak dipakai sebagai bukti
     * kepemilikan.
     *
     * Kewajiban yang tidak bisa diatribusikan ke lemma ini **tidak**
     * dihitung ke laporan ini: nilainya bisa milik tenant lain, dan
     * menyertakannya bisa membocorkan data tenant lain atau merusak
     * saldo. Jumlahnya tidak dirinci di keluaran tenant.
     *
     * @return array{milik: array<string, array<string, mixed>>, milikLembagaLain: int, tanpaProvenance: int}
     */
    private function kewajibanSubledger(string $lembagaId, string $batas, string $jenisPajak): array
    {
        $entryIds = LedgerEntry::withoutGlobalScope('lembaga')
            ->whereIn('tipe', [
                LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
                LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
                LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
            ])
            ->where('potongan_pph', '>', 0)
            ->whereExists(function ($q) use ($lembagaId) {
                $q->select(DB::raw(1))
                    ->from('siklus_akreditasi')
                    ->whereColumn('siklus_akreditasi.id', 'ledger_entries.siklus_id')
                    ->where('siklus_akreditasi.lembaga_id', $lembagaId);
            })
            ->pluck('id')
            ->all();

        $entryDariHutang = [];

        foreach ($entryIds as $id) {
            $entryDariHutang[HutangPajakService::idObyekPajak($id)] = $id;
        }

        $baris = HutangPajak::withoutGlobalScope('lembaga')
            ->where('jenis_pajak', $jenisPajak)
            ->get();

        $resolver = app(TaxProvenanceResolver::class);

        $milik = [];
        $milikLembagaLain = 0;
        $tanpaProvenance = 0;

        foreach ($baris as $h) {
            $entryId = $entryDariHutang[$h->id] ?? null;
            $tenant = $resolver->resolve($h->id)['tenant_id'];

            if ($tenant !== $lembagaId) {
                if ($tenant === null) {
                    $tanpaProvenance++;
                } else {
                    $milikLembagaLain++;
                }

                continue;
            }

            $jurnalAkrual = $entryId !== null ? $this->jurnalAkrualUntuk($entryId) : null;

            $tanggalPengakuan = $jurnalAkrual['tanggal'] ?? $h->tanggal_pembayaran_honor?->toDateString();

            $milik[$h->id] = [
                'jumlah_pajak' => Desimal::dari((string) $h->jumlah_pajak, 'jumlah pajak'),
                'sumber_event' => $h->ledgerEntryIdSumber(),
                'bukti_verifikasi' => false,
                'duplikat' => false,
                'tanggal_pengakuan' => $tanggalPengakuan,
                'tanggal_pemotongan' => $h->pembayaran_honor_id ? $h->tanggal_pembayaran_honor?->toDateString() : null,
                'sudah_dipotong' => $h->pembayaran_honor_id !== null,
                'sudah_dibayar' => $h->status === HutangPajak::STATUS_DIBAYAR,
                'tanggal_dibayar' => $h->tanggal_dibayar?->toDateString(),
                'ada_jurnal_pelunasan' => $this->adaJurnalPelunasan($h->id),
                'nama_wajib_pajak' => $h->nama_wajib_pajak,
                'sumber' => $jurnalAkrual ? 'akrual' : ($h->pembayaran_honor_id ? 'pembayaran' : 'tanpa_sumber'),
            ];
        }

        // Bukti setor terverifikasi — dibaca sekaligus supaya tidak
        // ada satu query per baris.
        $bukti = app(TaxRemittanceEvidenceService::class)->cariBanyak(array_keys($milik));

        foreach ($milik as $hutangId => $row) {
            $milik[$hutangId]['bukti_verifikasi'] = isset($bukti[$hutangId]);
        }

        // Duplikat: lebih dari satu kewajiban untuk event sumber yang
        // sama. Pengakuan ganda di subledger harus terlihat sebagai
        // selisih, bukan dianggap cocok.
        $perSumber = [];

        foreach ($milik as $hutangId => $row) {
            $sumber = $row['sumber_event'];

            if ($sumber === null) {
                continue;
            }

            $perSumber[$sumber][] = $hutangId;
        }

        foreach ($perSumber as $hutangIds) {
            if (count($hutangIds) < 2) {
                continue;
            }

            foreach ($hutangIds as $hutangId) {
                $milik[$hutangId]['duplikat'] = true;
            }
        }

        return [
            'milik' => $milik,
            'milikLembagaLain' => $milikLembagaLain,
            'tanpaProvenance' => $tanpaProvenance,
        ];
    }

    /**
     * Tenant pemilik sebuah kewajiban pajak.
     *
     * Dipakai untuk membedakan jurnal yang merujuk kewajiban milik
     * lemma lain dari jurnal yang merujuk kewajiban yang memang tidak
     * ada. Yang dikembalikan hanya identitas tenant-nya — nominal atau
     * data lain milik tenant lain tidak pernah ikut ke keluaran.
     */
    private function tenantKewajiban(string $hutangId): ?string
    {
        if ($hutangId === '') {
            return null;
        }

        return app(TaxProvenanceResolver::class)->resolve($hutangId)['tenant_id'];
    }

    /**
     * Jurnal akrual PPh 21 yang menjadi sumber pengakuan kewajiban ini.
     *
     * @return array{id: string, tanggal: string, nomor: string}|null
     */
    private function jurnalAkrualUntuk(string $entryId): ?array
    {
        $jurnal = DB::table('jurnal_umum')
            ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
            ->where('ref_id', $entryId)
            ->orderBy('tanggal')
            ->first(['id', 'nomor', 'tanggal']);

        if (! $jurnal) {
            return null;
        }

        return [
            'id' => $jurnal->id,
            'nomor' => $jurnal->nomor,
            'tanggal' => $jurnal->tanggal,
        ];
    }

    private function adaJurnalPelunasan(string $hutangId): bool
    {
        return DB::table('jurnal_umum')
            ->where('ref_type', SettlementJournalService::REF_AP_PAJAK_SETTLEMENT)
            ->where('ref_id', $hutangId)
            ->exists();
    }

    private function jumlahKewajiban(array $kewajiban, string $batas): string
    {
        $nilai = [];

        foreach ($kewajiban as $row) {
            if (($row['tanggal_pengakuan'] ?? null) !== null && $row['tanggal_pengakuan'] <= $batas) {
                $nilai[] = $row['jumlah_pajak'];
            }
        }

        return Desimal::jumlah($nilai);
    }

    private function jumlahDisetor(array $kewajiban, string $batas): string
    {
        $nilai = [];

        foreach ($kewajiban as $row) {
            if ($row['sudah_dibayar'] && ($row['tanggal_dibayar'] ?? null) !== null && $row['tanggal_dibayar'] <= $batas) {
                $nilai[] = $row['jumlah_pajak'];
            }
        }

        return Desimal::jumlah($nilai);
    }

    private function sisaSubledger(array $kewajiban, string $batas): string
    {
        $nilai = [];

        foreach ($kewajiban as $row) {
            $dikenal = ($row['tanggal_pengakuan'] ?? null) !== null && $row['tanggal_pengakuan'] <= $batas;
            $sudahDisetor = $row['sudah_dibayar']
                && ($row['tanggal_dibayar'] ?? null) !== null
                && $row['tanggal_dibayar'] <= $batas;

            if ($dikenal && ! $sudahDisetor) {
                $nilai[] = $row['jumlah_pajak'];
            }
        }

        return Desimal::jumlah($nilai);
    }

    /**
     * Akun kontrol untuk lemma ini. Akun tidak aktif tetap dipakai untuk
     * laporan historis (identitas akun tidak boleh hilang), akun milik
     * lembaga lain tidak boleh dipakai.
     */
    private function cariCoaKontrol(string $kode, string $lembagaId): ?Coa
    {
        $milik = Coa::withoutGlobalScope('lembaga')
            ->where('kode', $kode)
            ->where('lembaga_id', $lembagaId)
            ->first();

        if ($milik) {
            return $milik;
        }

        return Coa::withoutGlobalScope('lembaga')
            ->where('kode', $kode)
            ->whereNull('lembaga_id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $isi
     * @return array<string, mixed>
     */
    private function barisItem(string $kategori, array $isi): array
    {
        $nominalGl = $isi['nominal_gl'] ?? null;
        $nominalSub = $isi['nominal_subledger'] ?? null;

        $selisih = null;
        if ($nominalGl !== null && $nominalSub !== null) {
            $selisih = Desimal::kurang($nominalGl, $nominalSub);
        }

        return array_merge([
            'kategori' => $kategori,
            'selisih' => $selisih,
        ], $isi);
    }

    /**
     * Keterbatasan laporan.
     *
     * Catatan ini keluar ke pengguna tenant, jadi tidak boleh memuat
     * angka, identitas, maupun jumlah kewajiban milik tenant lain.
     * Baris yang tidak bisa diatribusikan ke tenant aktif disebut tanpa
     * jumlahnya.
     *
     * @return array<int, string>
     */
    /**
     * Status rekonsiliasi.
     *
     * Keseimbangan nominal saja belum tentu berarti rekonsiliasi selesai:
     * bila masih ada kewajiban tanpa provenance, ownership-nya belum
     * dapat dipastikan dan selisih nol tidak boleh dilaporkan sebagai
     * "seimbang" penuh.
     *
     * Kewajiban yang secara positif teratribusi ke lembaga lain bukan
     * masalah untuk laporan ini - keduanya bukan milik tenant aktif,
     * jadi tidak dihitung.
     *
     * @param  array<string, mixed>  $subledger
     */
    /**
     * Status laporan.
     *
     * Besaran selisih saja tidak cukup untuk menyatakan laporan
     * seimbang: item yang diklasifikasikan selisih (duplikat, setor
     * tanpa bukti, referensi lintas tenant) juga harus menurunkan
     * status. Kesetaraan nominal bukan berarti kelengkapan.
     */
    private function statusRekonsiliasi(string $selisih, array $subledger, array $ringkasan = []): string
    {
        if (! Desimal::samaDengan($selisih, Desimal::nol())) {
            return 'selisih';
        }

        if ((int) ($ringkasan['selisih'] ?? 0) > 0) {
            return 'selisih';
        }

        if ((int) ($subledger['tanpaProvenance'] ?? 0) > 0) {
            return 'seimbang_dengan_keterbatasan';
        }

        return 'seimbang';
    }

    private function keterbatasan(?Coa $coa, array $subledger = []): array
    {
        $keterbatasan = [];

        if (! $coa) {
            $keterbatasan[] = 'Akun kontrol pajak untuk lemma ini tidak ditemukan; sisi GL tidak dapat dihitung.';
        }

        $keterbatasan[] = 'Saldo opening periode sebelumnya tidak direkonstruksi — nilai yang dihitung adalah mutasi pada akun kewajiban pajak dalam rentang data yang tersedia.';
        $keterbatasan[] = 'Kewajiban yang dibuat lewat jalur lama (tanpa sumber akrual) tidak punya provenance GL; selisihnya dilaporkan, tidak diperbaiki.';

        $tanpaProvenance = (int) ($subledger['tanpaProvenance'] ?? 0);
        $milikLain = (int) ($subledger['milikLembagaLain'] ?? 0);

        if ($tanpaProvenance > 0) {
            $keterbatasan[] = 'Ada kewajiban pajak dengan provenance hilang yang tidak dapat diatribusikan ke lembaga ini, sehingga tidak dihitung pada laporan ini.';
        }

        if ($milikLain > 0) {
            $keterbatasan[] = 'Ada kewajiban pajak yang bukan milik lembaga ini; nilainya tidak dihitung dan tidak dirinci pada laporan ini.';
        }

        return $keterbatasan;
    }
}
