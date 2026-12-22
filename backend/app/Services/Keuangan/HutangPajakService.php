<?php

namespace App\Services\Keuangan;

use App\Exceptions\TaxProvenanceException;
use App\Models\AuditTrail;
use App\Models\Coa;
use App\Models\HutangPajak;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Services\AttachmentService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * HutangPajakService — melacak hutang PPh 21 yang dipotong dari honor
 * Surveior/Verifikator/Rekomendator.
 *
 * Alur:
 *   1. Pengakuan beban honor (jurnal akrual) → kewajiban PPh 21 dicatat
 *      di subledger pada event yang sama (lihat `sinkronkanDariAkrual`).
 *   2. Pembayaran honor disetujui (approvePayment)
 *      → kewajiban yang lahir saat akrual disambungkan ke siklus pembayaran
 *      (bukan dibuat ulang).
 *   3. Keuangan melihat daftar hutang di menu Hutang Pajak
 *   4. Keuangan bayar/setor PPh ke Ditjen Pajak → upload bukti setor
 *   5. Pajak lunas
 */
class HutangPajakService
{
    /**
     * Penanda provenance untuk kewajiban yang lahir saat akrual.
     *
     * `hutang_pajak` belum punya kolom sumber (lihat proposal migrasi
     * QA/ACCOUNTING_MIGRATION_PROPOSALS.md), jadi sumber event disimpan
     * di kolom `catatan` dengan format yang bisa dibaca mesin. Tanpa ini,
     * kewajiban akrual tidak punya jalur yang sah untuk membuktikan
     * kepemilikan tenant-nya.
     */
    public const CATATAN_AKRUAL_AWAL = HutangPajak::CATATAN_PROVENANCE_AKRUAL;

    /**
     * Identitas deterministik kewajiban pajak untuk satu event honor.
     *
     * Satu event honor (satu `ledger_entries`) = satu kewajiban PPh 21.
     * Id kewajiban diturunkan dari id entry sehingga:
     *   - pencatatan ulang event yang sama tidak menghasilkan baris kedua
     *     (idempoten tanpa kolom tambahan), dan
     *   - jalur pembayaran bisa menemukan kembali kewajiban yang lahir
     *     saat akrual lewat id yang sama.
     *
     * Skema `hutang_pajak` belum punya kolom sumber (lihat proposal
     * migrasi QA/ACCOUNTING_MIGRATION_PROPOSALS.md); sampai ada kolom
     * sumber, id turunan ini adalah penanda event yang tunggal.
     */
    public static function idObyekPajak(string $ledgerEntryId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'urn:erp-akreditasi:hutang-pajak:'.$ledgerEntryId)->toString();
    }

    /**
     * Trigger saat approvePayment: sambungkan (atau buat, untuk entry lama)
     * HutangPajak untuk setiap line item honor yang dipotong PPh.
     *
     * @param  string  $userId  user yang approve
     * @return Collection<HutangPajak>
     */
    public function createFromPembayaran(PembayaranHonor $pembayaran, string $userId): Collection
    {
        $entries = LedgerEntry::with('penerima')
            ->whereIn('tipe', [
                LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
                LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR,
                LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR,
            ])
            ->whereIn('status_pembayaran', [
                LedgerEntry::STATUS_LUNAS,
                LedgerEntry::STATUS_BELUM_DIBAYAR,
            ])
            ->whereHas('pembayaranDetail', fn ($d) => $d
                ->where('pembayaran_honor_id', $pembayaran->id))
            ->get();

        $hutangList = collect();

        foreach ($entries as $e) {
            $pph = Desimal::dari((string) ($e->potongan_pph ?? 0), 'potongan PPh 21 honor');
            if (Desimal::bandingkan($pph, Desimal::nol()) <= 0) {
                continue;
            }

            $dpp = self::dppDariBruto((string) $e->nominal_bruto);
            $penerima = $e->penerima;

            // Tenant pemilik kewajiban: diturunkan dari event sumbernya
            // (ledger entry → siklus → lembaga). Akun pembuat pembayaran
            // tidak dipakai sebagai bukti kepemilikan tenant.
            $tenant = app(TaxProvenanceResolver::class)->tenantDariLedgerEntry($e->id);

            // Jatuh tempo = akhir bulan berikutnya
            $tanggalHonor = Carbon::parse($e->tanggal_dibayar ?? $e->created_at);
            $jatuhTempo = $tanggalHonor->copy()->addMonthNoOverflow(1)->endOfMonth()->toDateString();

            // Kewajiban yang lahir saat pengakuan beban honor (akrual) —
            // sambungkan ke siklus pembayaran, jangan buat baris kedua.
            // Kalau baris akrual ada, GL dan subledger sudah mencatat
            // event yang sama; membuat baris baru di sini justru membuat
            // liabilities terhitung dua kali (ACC-07).
            $obyek = HutangPajak::withoutGlobalScope('lembaga')
                ->find(self::idObyekPajak($e->id));

            if ($obyek) {
                // Baris akrual sudah membawa tenant eksplisit. Bila baris
                // itu masih legacy (provenance kosong), provenance diisi
                // dari event pembayarannya — keempat kolomnya harus
                // terisi bersama karena CHECK all-or-none di database.
                $tenantObyek = $obyek->lembaga_id ?? $tenant;

                if ($obyek->lembaga_id !== null && $tenant !== null && $obyek->lembaga_id !== $tenant) {
                    throw new TaxProvenanceException(sprintf(
                        'Tenant kewajiban (%s) tidak sama dengan tenant event honor (%s); sambungan ke pembayaran ditolak.',
                        (string) $obyek->lembaga_id,
                        $tenant,
                    ));
                }

                $obyek->update([
                    'pembayaran_honor_id' => $pembayaran->id,
                    'nomor_pembayaran' => $pembayaran->nomor_pembayaran,
                    'tanggal_pembayaran_honor' => $tanggalHonor->toDateString(),
                    'nomor_pokok_wajib_pajak' => $penerima?->npwp ?? $obyek->nomor_pokok_wajib_pajak,
                    'nama_wajib_pajak' => $penerima?->nama ?? $obyek->nama_wajib_pajak,
                    'dpp' => $dpp,
                    'tarif_persen' => self::tarifEfektif($dpp),
                    'ledger_entry_id' => $obyek->ledger_entry_id ?? $e->id,
                    'source_type' => $obyek->source_type ?? HutangPajak::SUMBER_AKRUAL,
                    'source_id' => $obyek->source_id ?? $e->id,
                    'lembaga_id' => $tenantObyek,
                ]);

                $hutangList->push($obyek);

                $this->audit('hutang_pajak.linked_to_payment', $obyek, $userId, [
                    'pembayaran_honor_id' => $pembayaran->id,
                    'ledger_entry_id' => $e->id,
                    'jumlah_pajak' => $obyek->jumlah_pajak,
                ], $tenantObyek);

                continue;
            }

            // Entry honor tanpa jurnal akrual PPh 21 (mis. data lama yang
            // dibuat sebelum jalur akrual ada, atau akrual yang gagal).
            // Kewajiban tetap dicatat supaya pajak tidak hilang, tetapi
            // baris seperti ini tidak punya pengakuan GL — laporan
            // rekonsiliasi menandainya sebagai selisih, bukan sebagai
            // pasangan yang cocok.
            $hutang = HutangPajak::create([
                'id' => (string) Str::uuid(),
                'jenis_pajak' => HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI,
                'nomor_pokok_wajib_pajak' => $penerima?->npwp ?? null,
                'nama_wajib_pajak' => $penerima?->nama ?? ($e->detail['penerima_nama'] ?? null),
                'pembayaran_honor_id' => $pembayaran->id,
                'nomor_pembayaran' => $pembayaran->nomor_pembayaran,
                'tanggal_pembayaran_honor' => $tanggalHonor->toDateString(),
                'dpp' => $dpp,
                'tarif_persen' => self::tarifEfektif($dpp),
                'jumlah_pajak' => $pph,
                'status' => HutangPajak::STATUS_BELUM_DIBAYAR,
                'tanggal_jatuh_tempo' => $jatuhTempo,
                'dibuat_oleh' => $userId,
                // Provenance eksplisit: sumber event dan tenant pemilik.
                // `catatan` tidak dipakai lagi — ia milik pengguna.
                'ledger_entry_id' => $e->id,
                'source_type' => HutangPajak::SUMBER_PEMBAYARAN,
                'source_id' => $pembayaran->id,
                'lembaga_id' => $tenant,
            ]);

            $hutangList->push($hutang);

            $this->audit('hutang_pajak.created', $hutang, $userId, [
                'pembayaran_honor_id' => $pembayaran->id,
                'jumlah_pajak' => $hutang->jumlah_pajak,
            ], $tenant);
        }

        Log::info('hutang_pajak.bulk_created', [
            'pembayaran_id' => $pembayaran->id,
            'jumlah' => $hutangList->count(),
            'total_pajak' => $hutangList->sum('jumlah_pajak'),
        ]);

        return $hutangList;
    }

    /**
     * DPP PPh 21 bukan pegawai = 50% × bruto honor.
     *
     * Rumus yang sama dengan yang dipakai jalur pembayaran honor;
     * dihitung dengan BCMath supaya tidak ada pembulatan biner (float)
     * pada nilai yang nanti jadi dasar pengenaan.
     */
    public static function dppDariBruto(string $nominalBruto): string
    {
        $separuh = bcdiv(Desimal::dari($nominalBruto, 'nominal bruto honor'), '2', 3);

        // Bulatkan setengah ke atas ke 2 desimal — sama dengan
        // round(bruto * 0.5, 2) yang dipakai sebelumnya.
        return bcadd($separuh, '0.005', 2);
    }

    /**
     * Hitung tarif efektif PPh dari DPP (bracket).
     *
     * Kurva yang dipakai di sini masih kurva lama dan BELUM disahkan
     * akuntan (lihat ADR-16) — fungsinya hanya mengisi kolom tampilan
     * `tarif_persen`. Nilai `jumlah_pajak` tidak diturunkan dari fungsi
     * ini, sehingga kurva tidak boleh diperbaiki diam-diam di C.3A.
     */
    public static function tarifEfektif(string $dpp): float
    {
        if (Desimal::bandingkan($dpp, '60000000.00') <= 0) {
            return 5.0;
        }
        if (Desimal::bandingkan($dpp, '250000000.00') <= 0) {
            return 10.0;
        }
        if (Desimal::bandingkan($dpp, '500000000.00') <= 0) {
            return 15.0;
        }

        return 25.0;
    }

    /**
     * Catat kewajiban PPh 21 di subledger untuk event pengakuan GL yang
     * sama dengan jurnal akrual beban honor.
     *
     * Dipanggil dari `AccrualJournalService::recordBebanHonor()` di dalam
     * transaksi yang sama dengan pembuatan jurnal: kalau baris subledger
     * gagal, jurnal pun digulung — tidak boleh ada kewajiban di GL tanpa
     * rincian di subledger (ACC-07).
     *
     * Idempoten: event yang sama menghasilkan baris yang sama (id
     * deterministik dari id ledger entry).
     */
    public function sinkronkanDariAkrual(LedgerEntry $entry, JurnalUmum $jurnal, ?string $userId = null): ?HutangPajak
    {
        $id = self::idObyekPajak($entry->id);

        $ada = HutangPajak::withoutGlobalScope('lembaga')->find($id);
        if ($ada) {
            return $ada;
        }

        // Kewajiban yang lebih dulu dibuat lewat jalur pembayaran honor
        // (data lama, atau rebuild jurnal di tengah jalan). Baris itu
        // sudah mewakili event yang sama — pakai yang ada, jangan buat
        // baris kedua untuk satu event.
        $lewatPembayaran = $this->cariLewatPembayaran($entry->id);
        if ($lewatPembayaran) {
            return $lewatPembayaran;
        }

        $jumlah = $this->kreditPPh21DariJurnal($jurnal);
        if ($jumlah === null || Desimal::bandingkan($jumlah, Desimal::nol()) <= 0) {
            return null;
        }

        $dpp = self::dppDariBruto((string) $entry->nominal_bruto);
        $tanggal = $entry->created_at ? Carbon::parse($entry->created_at) : Carbon::now();
        $penerima = $entry->penerima;

        // Tenant pemilik kewajiban diturunkan dari event sumbernya (ledger
        // entry → siklus → lembaga). Jurnal akrual membawa tenant yang
        // sama; bila keduanya berbeda, kewajiban tidak boleh dicatat
        // karena kepemilikannya tidak dapat dibuktikan.
        $tenantEntry = app(TaxProvenanceResolver::class)->tenantDariLedgerEntry($entry->id);
        $tenantJurnal = $jurnal->lembaga_id !== null ? (string) $jurnal->lembaga_id : null;

        if ($tenantJurnal !== null && $tenantEntry !== null && $tenantJurnal !== $tenantEntry) {
            Log::warning('hutang_pajak.konflik_tenant', [
                'ledger_entry_id' => $entry->id,
                'tenant_event' => $tenantEntry,
                'tenant_jurnal' => $tenantJurnal,
            ]);

            throw new TaxProvenanceException(sprintf(
                'Tenant jurnal akrual (%s) tidak sama dengan tenant event honor (%s); kewajiban pajak tidak dapat dicatat.',
                $tenantJurnal,
                $tenantEntry,
            ));
        }

        $tenant = $tenantJurnal ?? $tenantEntry;

        if ($tenant === null) {
            throw new TaxProvenanceException(
                'Tenant pemilik kewajiban tidak dapat dibuktikan dari event honor maupun jurnal akrual; kewajiban pajak tidak dapat dicatat.'
            );
        }

        try {
            // Savepoint: kalau proses lain membuat baris yang sama pada
            // waktu yang bertumpuk, pelanggaran unique key hanya
            // membatalkan savepoint — bukan seluruh transaksi.
            $hutang = DB::transaction(fn (): HutangPajak => HutangPajak::create([
                'id' => $id,
                'jenis_pajak' => HutangPajak::JENIS_PPH21_BUKAN_PEGAWAI,
                'nomor_pokok_wajib_pajak' => $penerima?->npwp ?? null,
                'nama_wajib_pajak' => $penerima?->nama ?? ($entry->detail['penerima_nama'] ?? null),
                'pembayaran_honor_id' => null,
                // Nomor dokumen sumber pengakuan. Kewajiban belum masuk
                // siklus pembayaran honor, jadi kolom `nomor_pembayaran`
                // diisi nomor jurnal akrual; nomor pembayaran sebenarnya
                // menimpa nilainya saat pembayaran disetujui.
                'nomor_pembayaran' => $jurnal->nomor,
                'tanggal_pembayaran_honor' => $tanggal->toDateString(),
                'dpp' => $dpp,
                'tarif_persen' => self::tarifEfektif($dpp),
                'jumlah_pajak' => $jumlah,
                'status' => HutangPajak::STATUS_BELUM_DIBAYAR,
                'tanggal_jatuh_tempo' => $tanggal->copy()->addMonthNoOverflow(1)->endOfMonth()->toDateString(),
                // `catatan` milik pengguna — provenance memakai kolom eksplisit.
                'catatan' => null,
                'dibuat_oleh' => $userId,
                'ledger_entry_id' => $entry->id,
                'source_type' => HutangPajak::SUMBER_AKRUAL,
                'source_id' => $entry->id,
                'lembaga_id' => $tenant,
            ]));
        } catch (QueryException $e) {
            // Event yang sama sudah dicatat proses lain — hasil yang
            // konsisten untuk pemanggilan ulang event yang sama.
            //
            // Pembacaan ulang dikunci: pada MySQL repeatable-read,
            // pembacaan biasa di dalam transaksi masih melihat snapshot
            // lama, sehingga baris yang baru saja di-commit proses lain
            // tidak terlihat dan galat unique key tetap bocor ke pengguna.
            $ada = HutangPajak::withoutGlobalScope('lembaga')
                ->lockForUpdate()
                ->find($id);

            if (! $ada) {
                throw $e;
            }

            return $ada;
        }

        $this->audit('hutang_pajak.recognized_with_accrual', $hutang, $userId, [
            'ledger_entry_id' => $entry->id,
            'jurnal_id' => $jurnal->id,
            'jurnal_nomor' => $jurnal->nomor,
            'jumlah_pajak' => (string) $hutang->jumlah_pajak,
        ], $jurnal->lembaga_id);

        Log::info('hutang_pajak.recognized_with_accrual', [
            'hutang_id' => $hutang->id,
            'ledger_entry_id' => $entry->id,
            'jumlah' => (string) $hutang->jumlah_pajak,
        ]);

        return $hutang;
    }

    /**
     * Kewajiban PPh 21 yang sudah tercatat untuk satu ledger entry lewat
     * jalur pembayaran honor.
     *
     * `hutang_pajak` belum punya kolom sumber, jadi keterkaitannya dicari
     * lewat rantai pembayaran honor → detail → ledger entry.
     */
    private function cariLewatPembayaran(string $ledgerEntryId): ?HutangPajak
    {
        return HutangPajak::withoutGlobalScope('lembaga')
            ->whereHas('pembayaranHonor.details', fn ($q) => $q
                ->where('ledger_entry_id', $ledgerEntryId))
            ->first();
    }

    /**
     * Nominal PPh 21 yang dikreditkan ke akun 2102 pada sebuah jurnal.
     *
     * Sumbernya journal detail, bukan `ledger_entries.potongan_pph`,
     * supaya nilai subledger dijamin sama dengan nilai yang diakui GL.
     */
    private function kreditPPh21DariJurnal(JurnalUmum $jurnal): ?string
    {
        $coa = Coa::withoutGlobalScope('lembaga')
            ->where('kode', SettlementJournalService::COA_UTANG_PPH21)
            ->where('lembaga_id', $jurnal->lembaga_id)
            ->first();

        if (! $coa) {
            return null;
        }

        $details = $jurnal->details()->where('coa_id', $coa->id)->get(['kredit', 'debit']);

        if ($details->isEmpty()) {
            return null;
        }

        $kredit = Desimal::nol();
        $debit = Desimal::nol();

        foreach ($details as $d) {
            $kredit = Desimal::tambah($kredit, Desimal::dari((string) $d->kredit, 'kredit Utang PPh 21'));
            $debit = Desimal::tambah($debit, Desimal::dari((string) $d->debit, 'debit Utang PPh 21'));
        }

        return Desimal::kurang($kredit, $debit);
    }

    /**
     * List semua hutang pajak dengan filter.
     */
    public function list(array $filters = []): Collection
    {
        $query = HutangPajak::with(['pembayaranHonor', 'pembuat', 'pembayar']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['jenis_pajak'])) {
            $query->where('jenis_pajak', $filters['jenis_pajak']);
        }
        if (! empty($filters['tahun']) && ! empty($filters['bulan'])) {
            $start = Carbon::create($filters['tahun'], $filters['bulan'], 1)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $query->whereBetween('tanggal_pembayaran_honor', [$start->toDateString(), $end->toDateString()]);
        }
        if (! empty($filters['q'])) {
            $q = $filters['q'];
            $query->where(function ($w) use ($q) {
                $w->where('nama_wajib_pajak', 'like', "%{$q}%")
                    ->orWhere('nomor_pokok_wajib_pajak', 'like', "%{$q}%")
                    ->orWhere('nomor_pembayaran', 'like', "%{$q}%");
            });
        }

        $payments = $query
            ->orderByDesc('tanggal_pembayaran_honor')
            ->orderByDesc('created_at')
            ->get();

        // Nomor jurnal settlement per hutang — supaya UI bisa membedakan
        // hutang yang sudah diposting ke buku besar dari yang belum.
        $jurnalByHutang = JurnalUmum::where('ref_type', SettlementJournalService::REF_AP_PAJAK_SETTLEMENT)
            ->whereIn('ref_id', $payments->pluck('id'))
            ->pluck('nomor', 'ref_id')
            ->all();

        // Bukti setor terverifikasi — diambil sekali untuk seluruh baris
        // supaya tidak ada satu query per baris.
        $buktiByHutang = $this->layananBukti()->cariBanyak($payments->pluck('id')->all());

        return $payments
            ->map(fn (HutangPajak $h) => $this->present(
                $h,
                jurnalNomor: $jurnalByHutang[$h->id] ?? null,
                bukti: $buktiByHutang[$h->id] ?? null,
            ))
            ->values();
    }

    /**
     * Ambil satu hutang pajak dengan relasi lengkap.
     */
    public function get(string $id): ?array
    {
        $h = HutangPajak::with([
            'pembayaranHonor.details.ledgerEntry.penerima',
            'pembuat',
            'penyetuju',
            'pembayar',
        ])->find($id);

        if (! $h) {
            return null;
        }

        $jurnal = JurnalUmum::where('ref_type', SettlementJournalService::REF_AP_PAJAK_SETTLEMENT)
            ->where('ref_id', $h->id)
            ->first();

        return $this->present(
            $h,
            withDetails: true,
            jurnalNomor: $jurnal?->nomor,
            bukti: $this->layananBukti()->cari($h),
        );
    }

    /**
     * Klasifikasi bukti setor untuk satu kewajiban.
     *
     * - `terverifikasi` — bukti sudah diperiksa dan tercatat.
     * - `legacy_tanpa_bukti` — kewajiban sudah `dibayar` (sebelum aturan
     *   bukti wajib berlaku) tapi tidak punya bukti terverifikasi.
     *   Baris seperti ini dibaca apa adanya; statusnya tidak ditulis
     *   ulang.
     * - `belum_ada` — kewajiban belum lunas dan belum ada bukti.
     */
    public function statusBukti(HutangPajak $h, ?TaxRemittanceProof $bukti = null): string
    {
        $bukti ??= $this->layananBukti()->cari($h);

        if ($bukti !== null) {
            return 'terverifikasi';
        }

        if ($h->status === HutangPajak::STATUS_DIBAYAR) {
            return 'legacy_tanpa_bukti';
        }

        return 'belum_ada';
    }

    /**
     * Lembaga pemilik sebuah kewajiban pajak.
     *
     * Kepemilikan dibuktikan dari sumber kewajiban itu sendiri. Bila tidak
     * bisa dibuktikan — atau dua sumber menunjuk tenant berbeda — hasilnya
     * `null` dan pemanggil wajib fail-closed, bukan menebak.
     */
    private function tenantKewajiban(HutangPajak $hutang): ?string
    {
        return app(TaxProvenanceResolver::class)->resolve($hutang->id)['tenant_id'];
    }

    /**
     * Ledger entry sumber dari kolom eksplisit atau penanda legacy.
     */
    private function ledgerEntryIdDariCatatan(?string $catatan): ?string
    {
        return HutangPajak::ledgerEntryIdDariCatatan($catatan);
    }

    /**
     * Gabungkan catatan pengguna dengan catatan yang sudah ada.
     *
     * `catatan` sepenuhnya milik pengguna. Baris legacy yang masih
     * memuat penanda provenance di depan tidak boleh kehilangan penanda
     * itu, jadi catatan baru menempel setelahnya.
     */
    private function gabungCatatan(?string $catatan, ?string $tambahan): ?string
    {
        $catatan = $catatan !== null && $catatan !== '' ? $catatan : null;
        $tambahan = $tambahan !== null && $tambahan !== '' ? $tambahan : null;

        if ($catatan === null) {
            return $tambahan;
        }

        if ($tambahan === null) {
            return $catatan;
        }

        return $catatan.' | '.$tambahan;
    }

    /**
     * Tandai hutang pajak sebagai lunas (dibayar ke Ditjen Pajak).
     *
     * @return array{success: bool, hutang?: HutangPajak, error?: string}
     */
    public function markAsPaid(
        string $hutangId,
        string $userId,
        ?Carbon $tanggalDibayar = null,
        $buktiSetorFile = null,
        ?string $catatan = null,
    ): array {
        // Global scope 'lembaga' dilewati: kewajiban yang lahir saat akrual
        // belum punya siklus pembayaran, jadi tidak terlihat lewat relasi
        // pembayaran. Kepemilikan tenant diperiksa eksplisit di bawah —
        // kalau tidak bisa dibuktikan, penandaan lunas ditolak.
        $hutang = HutangPajak::withoutGlobalScope('lembaga')->find($hutangId);
        if (! $hutang) {
            return ['success' => false, 'error' => 'Hutang pajak tidak ditemukan.'];
        }

        $lembagaAktif = session('lembaga_id');
        $tenant = $this->tenantKewajiban($hutang);

        if ($tenant === null) {
            // Fail-closed: kepemilikan tenant tidak bisa dibuktikan, jadi
            // baris tidak boleh disentuh.
            return ['success' => false, 'error' => 'Hutang pajak tidak ditemukan.'];
        }

        if ($lembagaAktif !== null && $tenant !== $lembagaAktif) {
            return ['success' => false, 'error' => 'Hutang pajak tidak ditemukan.'];
        }

        if ($hutang->status === HutangPajak::STATUS_DIBAYAR) {
            return ['success' => true, 'hutang' => $hutang, 'info' => 'Sudah lunas.'];
        }

        // PPh 21 hanya bisa disetor setelah honor dibayar dan pajaknya
        // dipotong. Kewajiban yang baru diakui saat akrual belum punya
        // siklus pembayaran.
        if (! $hutang->pembayaran_honor_id) {
            return [
                'success' => false,
                'error' => 'PPh 21 belum dipotong (honor belum masuk siklus pembayaran) sehingga belum bisa ditandai lunas.',
            ];
        }

        // Bukti setor yang sudah diverifikasi WAJIB ada. Unggah berkas
        // saja tidak cukup: berkas tanpa nomor referensi, tanggal setor
        // aktual, nominal, dan identitas verifikator bukan bukti.
        $bukti = $this->layananBukti()->cari($hutang);

        if ($bukti === null) {
            return [
                'success' => false,
                'error' => 'Setor pajak belum bisa dinyatakan lunas: bukti setor yang sudah diverifikasi belum tersedia.',
            ];
        }

        // Tanggal pembayaran adalah tanggal setor yang terverifikasi.
        // Tanggal dari klien tidak boleh dipakai sendiri, dan tanggal
        // yang diminta harus sama dengan bukti.
        if ($tanggalDibayar !== null && $tanggalDibayar->toDateString() !== $bukti->tanggalSetor) {
            return [
                'success' => false,
                'error' => sprintf(
                    'Tanggal setor yang diminta (%s) tidak sama dengan tanggal setor yang sudah diverifikasi (%s).',
                    $tanggalDibayar->toDateString(),
                    $bukti->tanggalSetor,
                ),
            ];
        }

        // Periode tertutup: setor di bulan yang sudah ditutup tidak
        // boleh diposting. Bukti tetap tersimpan supaya tidak hilang,
        // dan tanggalnya tidak digeser ke periode terbuka.
        try {
            $this->layananPeriode()->assertTerbuka(Carbon::parse($bukti->tanggalSetor), $tenant);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error' => 'Setor pajak ditolak: '.$e->getMessage(),
            ];
        }

        return DB::transaction(function () use ($hutang, $userId, $buktiSetorFile, $catatan, $bukti) {
            $pathBukti = $hutang->path_bukti_setor;
            if ($buktiSetorFile) {
                $attachment = new AttachmentService;
                $pathBukti = $attachment->store($buktiSetorFile, 'bukti_potong');
            }

            $hutang->update([
                'status' => HutangPajak::STATUS_DIBAYAR,
                // Tanggal setor aktual yang terverifikasi — bukan waktu
                // sistem, bukan tanggal yang diminta klien.
                'tanggal_dibayar' => $bukti->tanggalSetor,
                'dibayar_oleh' => $userId,
                'path_bukti_setor' => $bukti->pathBukti ?? $pathBukti,
                'catatan' => $this->gabungCatatan($hutang->catatan, $catatan),
            ]);

            // Catat status dibayar. Jurnal settlement (Dr Utang PPh 21 /
            // Cr Bank) TIDAK dibuat di sini — dibuat EKSPLISIT oleh tim
            // Keuangan lewat tombol "Buat Bank Keluar", sama seperti Kas
            // Masuk (AR) dan Kas Keluar honor. Alasan akuntansi: kredit
            // bank hanya sah setelah setor PPh benar-benar keluar dari
            // rekening. Jurnal yang hilang bisa di-backfill lewat
            // `php artisan settlement:rebuild --scope=ap_pajak`.
            $this->audit('hutang_pajak.paid', $hutang, $userId, [
                'jumlah_pajak' => (float) $hutang->jumlah_pajak,
                'tanggal_dibayar' => $hutang->tanggal_dibayar,
                'bukti_setor' => [
                    'nominal_setor' => $bukti->nominalSetor,
                    'nomor_referensi' => $bukti->nomorReferensi,
                    'tanggal_setor' => $bukti->tanggalSetor,
                    'jenis_bukti' => $bukti->jenisBukti,
                    'verifier_id' => $bukti->verifierId,
                ],
            ]);

            Log::info('hutang_pajak.paid', [
                'hutang_id' => $hutang->id,
                'jumlah' => (float) $hutang->jumlah_pajak,
                'tanggal_setor' => $bukti->tanggalSetor,
            ]);

            return ['success' => true, 'hutang' => $hutang->fresh()];
        });
    }

    /**
     * Layanan bukti setor pajak terverifikasi.
     */
    private function layananBukti(): TaxRemittanceEvidenceService
    {
        return app(TaxRemittanceEvidenceService::class);
    }

    /**
     * Layanan tutup periode — dipakai untuk menolak setor di periode
     * yang sudah ditutup.
     */
    private function layananPeriode(): PeriodeTutupService
    {
        return app(PeriodeTutupService::class);
    }

    /**
     * Cari satu kewajiban pajak yang kepemilikan tenant-nya bisa
     * dibuktikan dan cocok dengan tenant aktif.
     *
     * Global scope dilewati karena kewajiban yang lahir saat akrual
     * belum punya siklus pembayaran; kepemilikan diperiksa eksplisit.
     */
    public function findForTenant(string $id): ?HutangPajak
    {
        $hutang = HutangPajak::withoutGlobalScope('lembaga')->find($id);

        if (! $hutang) {
            return null;
        }

        $tenant = $this->tenantKewajiban($hutang);

        if ($tenant === null) {
            return null;
        }

        $lembagaAktif = session('lembaga_id');

        if ($lembagaAktif !== null && $tenant !== $lembagaAktif) {
            return null;
        }

        return $hutang;
    }

    /**
     * KPI ringkasan hutang pajak.
     */
    public function dashboard(): array
    {
        $belum = HutangPajak::where('status', HutangPajak::STATUS_BELUM_DIBAYAR);
        $sudah = HutangPajak::where('status', HutangPajak::STATUS_DIBAYAR);

        return [
            'total_belum_dibayar' => (float) $belum->sum('jumlah_pajak'),
            'jumlah_belum_dibayar' => $belum->count(),
            'total_dibayar_bulan_ini' => (float) HutangPajak::where('status', HutangPajak::STATUS_DIBAYAR)
                ->whereMonth('tanggal_dibayar', now()->month)
                ->whereYear('tanggal_dibayar', now()->year)
                ->sum('jumlah_pajak'),
            'jumlah_dibayar_bulan_ini' => HutangPajak::where('status', HutangPajak::STATUS_DIBAYAR)
                ->whereMonth('tanggal_dibayar', now()->month)
                ->whereYear('tanggal_dibayar', now()->year)
                ->count(),
            'total_seluruh' => (float) HutangPajak::sum('jumlah_pajak'),
            'tanggal_snapshot' => now()->toDateString(),
        ];
    }

    // ─── Presenters ─────────────────────────────────────────────────────────

    private function present(HutangPajak $h, bool $withDetails = false, ?string $jurnalNomor = null, ?TaxRemittanceProof $bukti = null): array
    {
        $base = [
            'id' => $h->id,
            'jenis_pajak' => $h->jenis_pajak,
            'jenis_pajak_label' => 'PPh Pasal 21 Bukan Pegawai',
            'nomor_pokok_wajib_pajak' => $h->nomor_pokok_wajib_pajak,
            'nama_wajib_pajak' => $h->nama_wajib_pajak,
            'pembayaran_honor_id' => $h->pembayaran_honor_id,
            'nomor_pembayaran' => $h->nomor_pembayaran,
            'tanggal_pembayaran_honor' => $h->tanggal_pembayaran_honor?->toDateString(),
            'dpp' => (float) $h->dpp,
            'tarif_persen' => (float) $h->tarif_persen,
            'jumlah_pajak' => (float) $h->jumlah_pajak,
            'status' => $h->status,
            'tanggal_jatuh_tempo' => $h->tanggal_jatuh_tempo?->toDateString(),
            'tanggal_dibayar' => $h->tanggal_dibayar?->toDateString(),
            'path_bukti_setor' => $h->path_bukti_setor,
            'url_bukti_setor' => $h->path_bukti_setor
                ? (new AttachmentService)->signedUrl($h->path_bukti_setor, 1440)
                : null,
            'catatan' => $this->catatanTampil($h->catatan),
            // Klasifikasi provenance kewajiban: eksplisit (kolom sumber),
            // akrual legacy, pembayaran, atau tanpa provenance. Dipakai
            // untuk membaca laporan, bukan untuk menuliskan provenance.
            'sumber_provenance' => $h->sumberProvenance(),
            'dibuat_oleh' => $h->pembuat?->nama ?? $h->dibuat_oleh,
            'dibayar_oleh' => $h->pembayar?->nama ?? $h->dibayar_oleh,
            'tanggal_dibuat' => $h->created_at?->toIso8601String(),

            // Status jurnal Bank Keluar (settment) — dipakai UI untuk
            // menampilkan tombol "Buat Bank Keluar" hanya untuk hutang
            // yang belum diposting ke buku besar.
            'sudah_dijurnal' => $jurnalNomor !== null,
            'jurnal_nomor' => $jurnalNomor,

            // Status bukti setor. Baris lama yang sudah `dibayar` tanpa
            // bukti terverifikasi diklasifikasi eksplisit sebagai
            // `legacy_tanpa_bukti` — dibaca saja, tidak ditulis ulang.
            'status_bukti' => $this->statusBukti($h, $bukti),
            'bukti_setor' => $bukti?->toArray(),
        ];

        if ($withDetails) {
            $base['pembayaran_honor'] = $h->pembayaranHonor ? [
                'id' => $h->pembayaranHonor->id,
                'nomor_pembayaran' => $h->pembayaranHonor->nomor_pembayaran,
                'tanggal_pembayaran' => $h->pembayaranHonor->tanggal_pembayaran?->toDateString(),
                'total_nominal' => (float) $h->pembayaranHonor->total_nominal,
                'status' => $h->pembayaranHonor->status,
                'details' => $h->pembayaranHonor->details->map(fn ($d) => [
                    'id' => $d->id,
                    'ledger_entry_id' => $d->ledger_entry_id,
                    'nominal_dibayar' => (float) $d->nominal_dibayar,
                    'penerima' => $d->ledgerEntry?->penerima ? [
                        'nama' => $d->ledgerEntry->penerima->nama,
                        'nomor_induk_surveior' => $d->ledgerEntry->penerima->nomor_induk_surveior,
                    ] : (($d->ledgerEntry?->detail['penerima_nama'] ?? null) ? [
                        'nama' => $d->ledgerEntry->detail['penerima_nama'],
                        'nomor_induk_surveior' => null,
                    ] : null),
                ])->values(),
            ] : null;
        }

        return $base;
    }

    /**
     * Catatan yang ditampilkan ke pengguna.
     *
     * Penanda provenance adalah data internal — ia tidak boleh bocor ke
     * antarmuka, tapi juga tidak boleh dibuang begitu saja karena catatan
     * pengguna bisa menempel setelah penanda itu.
     *
     * Penanda hanya dilepas bila `catatan` memang penanda legacy yang
     * sah — UUID sumber yang terbaca. Catatan pengguna biasa tetap
     * ditampilkan utuh.
     */
    private function catatanTampil(?string $catatan): ?string
    {
        if (! $catatan) {
            return null;
        }

        if (! str_starts_with($catatan, self::CATATAN_AKRUAL_AWAL)) {
            return $catatan;
        }

        if (self::ledgerEntryIdDariCatatan($catatan) === null) {
            return $catatan;
        }

        $sisa = substr($catatan, strlen(self::CATATAN_AKRUAL_AWAL));
        $bagian = explode(' | ', $sisa, 2);

        return isset($bagian[1]) && trim($bagian[1]) !== '' ? trim($bagian[1]) : null;
    }

    private function audit(string $aksi, HutangPajak $h, ?string $userId, array $extra, ?string $lembagaId = null): void
    {
        $resolver = app(TaxProvenanceResolver::class);

        // Tenant untuk audit diambil dari provenance kewajiban itu sendiri.
        // Kalau tidak bisa dibuktikan, tenant session dipakai sebagai
        // gantinya — bukan lemma default sistem, yang bisa keliru.
        $tenant = $lembagaId
            ?? $resolver->resolve($h->id)['tenant_id']
            ?? session('lembaga_id');

        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $userId,
            'aksi' => $aksi,
            'target_type' => 'HutangPajak',
            'target_id' => $h->id,
            'lembaga_id' => $tenant,
            'data_sebelum' => null,
            'data_sesudah' => array_merge([
                'jumlah_pajak' => (string) $h->jumlah_pajak,
                'status' => $h->status,
            ], $extra),
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }
}
