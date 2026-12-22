<?php

namespace App\Services\Keuangan;

use App\Exceptions\JurnalKonteksLembagaException;
use App\Exceptions\JurnalNomorException;
use App\Exceptions\PeriodeTutupException;
use App\Models\AuditTrail;
use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\KategoriJurnal;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Services\LembagaResolver;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * AccountingService — single source of truth untuk accounting module.
 *
 * Managing:
 *   - Chart of Accounts (COA)
 *   - Kategori Jurnal
 *   - Jurnal Umum (general journal entries)
 *   - General Ledger (book of accounts)
 */
class AccountingService
{
    /**
     * Kode akun kas & bank warisan (1101 Kas, 1102-1104 Bank).
     *
     * @deprecated Gunakan {@see AkunKasService::KODE_KAS_BANK_WARISAN}. Konvensi
     *             ini bukan pemetaan eksplisit per lembaga dan hanya boleh
     *             dipakai lewat resolver.
     */
    public const KODE_KAS_BANK = ['1101', '1102', '1103', '1104'];

    public function __construct(
        private PeriodeTutupService $periodeTutup,
        private JurnalNomorService $jurnalNomor,
        private AkunKasService $akunKas,
    ) {}

    // ═══════════════════════════════════════════════════════════════════════
    // COA
    // ═══════════════════════════════════════════════════════════════════════

    public function listCoa(array $filters = []): Collection
    {
        $q = Coa::query()->aktif();

        if (! empty($filters['jenis'])) {
            $q->where('jenis', $filters['jenis']);
        }
        if (! empty($filters['q'])) {
            $q->where(fn ($w) => $w
                ->where('kode', 'like', "%{$filters['q']}%")
                ->orWhere('nama', 'like', "%{$filters['q']}%")
            );
        }

        return $q->orderBy('kode')->get();
    }

    public function createCoa(array $data): Coa
    {
        $coa = Coa::create([
            'id' => (string) Str::uuid(),
            'kode' => $data['kode'],
            'nama' => $data['nama'],
            'jenis' => $data['jenis'],
            'kelompok' => $data['kelompok'] ?? Coa::KELOMPOK_DEBIT_KREDIT,
            'kategori_id' => $data['kategori_id'] ?? null,
            'is_aktif' => $data['is_aktif'] ?? true,
            'urutan' => $data['urutan'] ?? 0,
            'deskripsi' => $data['deskripsi'] ?? null,
        ]);

        return $coa;
    }

    /**
     * Ubah akun COA.
     *
     * Akun yang **sudah dipakai di jurnal umum** tidak boleh diubah
     * klasifikasinya: `jenis` (kelompok laporan), `kelompok` (sisi normal)
     * dan `kode` (identitas yang dirujuk lookup berbasis kode) mengikat
     * sejarah pembukuan yang sudah terjadi. Mengubahnya menulis ulang
     * laporan keuangan historis secara diam-diam. Aturan ini searah dengan
     * {@see self::deleteCoa()}, yang juga menolak penghapusan akun yang
     * sudah dipakai.
     *
     * Suntingan yang tidak mengubah klasifikasi (nama, deskripsi, urutan,
     * kategori, status aktif) tetap boleh.
     *
     * @throws \RuntimeException bila klasifikasi akun berhistori diubah.
     */
    public function updateCoa(string $id, array $data): ?Coa
    {
        $coa = Coa::find($id);
        if (! $coa) {
            return null;
        }

        $klasifikasi = array_intersect_key($data, array_flip(['jenis', 'kelompok', 'kode']));

        if ($klasifikasi !== [] && $coa->jurnalDetails()->exists()) {
            throw new \RuntimeException(
                'Akun ini sudah dipakai di jurnal umum sehingga jenis, kelompok, dan kodenya '
                .'tidak bisa diubah. Nonaktifkan saja.'
            );
        }

        $coa->update($data);

        return $coa->fresh();
    }

    public function deleteCoa(string $id): bool
    {
        $coa = Coa::find($id);
        if (! $coa) {
            return false;
        }
        // Check if used in journal
        if ($coa->jurnalDetails()->exists()) {
            throw new \RuntimeException('Akun sudah digunakan di jurnal umum. Nonaktifkan saja.');
        }
        $coa->delete();

        return true;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Kategori Jurnal
    // ═══════════════════════════════════════════════════════════════════════

    public function listKategori(): Collection
    {
        return KategoriJurnal::orderBy('urutan')->get();
    }

    public function createKategori(array $data): KategoriJurnal
    {
        return KategoriJurnal::create([
            'id' => (string) Str::uuid(),
            'nama' => $data['nama'],
            'jenis' => $data['jenis'],
            'urutan' => $data['urutan'] ?? 0,
            'is_aktif' => $data['is_aktif'] ?? true,
        ]);
    }

    public function updateKategori(string $id, array $data): ?KategoriJurnal
    {
        $k = KategoriJurnal::find($id);
        if (! $k) {
            return null;
        }
        $k->update($data);

        return $k->fresh();
    }

    public function deleteKategori(string $id): bool
    {
        $k = KategoriJurnal::find($id);
        if (! $k) {
            return false;
        }
        if ($k->jurnalUmum()->exists()) {
            throw new \RuntimeException('Kategori sudah digunakan di jurnal. Nonaktifkan saja.');
        }
        $k->delete();

        return true;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Jurnal Umum
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Buat jurnal umum. Array details harus berisi minimal 2 baris
     * dan total debit harus sama dengan total kredit.
     *
     * @param  array{  details: array[{coa_id, debit, kredit, keterangan}],  tanggal, kategori_id?, keterangan, ref_type?, ref_id?, userId }  $data
     * @return array{success, jurnal?, error?}
     */
    public function createJurnal(array $data): array
    {
        $details = $data['details'] ?? [];

        if (count($details) < 2) {
            return ['success' => false, 'error' => 'Minimal 2 baris jurnal.'];
        }

        $barisNominalBuruk = JurnalAmount::barisNominalTidakValid($details);
        if ($barisNominalBuruk !== null) {
            return ['success' => false, 'error' => 'Baris detail ke-'.$barisNominalBuruk.' memiliki nominal yang tidak valid (harus angka non-negatif).'];
        }

        $normalisasi = JurnalAmount::normalize($details);
        $baris = $normalisasi['baris'];
        $totalDebit = $normalisasi['total_debit'];
        $totalKredit = $normalisasi['total_kredit'];

        if (JurnalAmount::adaDriftPembulatan($details, $totalDebit, $totalKredit)) {
            return ['success' => false, 'error' => 'Nominal jurnal harus maksimal 2 desimal. Nilai yang tidak dapat dibulatkan tanpa mengubah total tidak dapat disimpan.'];
        }

        if (! JurnalAmount::seimbang($totalDebit, $totalKredit)) {
            return ['success' => false, 'error' => 'Total debit ('.number_format($totalDebit, 2, ',', '.').') harus sama dengan total kredit ('.number_format($totalKredit, 2, ',', '.').').'];
        }

        if ($totalDebit <= 0) {
            return ['success' => false, 'error' => 'Total transaksi tidak boleh nol.'];
        }

        $barisGanda = JurnalAmount::barisTidakValid($baris);
        if ($barisGanda !== null) {
            return ['success' => false, 'error' => 'Baris detail ke-'.$barisGanda.' harus berisi nilai debit atau kredit saja — tidak boleh keduanya, tidak boleh nol.'];
        }

        // Scope lembaga — fail-closed. Tanpa konteks lembaga yang jelas,
        // jurnal tidak boleh disimpan: global scope hanya aktif kalau
        // session punya lemma, sehingga session kosong membuka celah
        // jurnal lintas tenant.
        $lembagaId = $data['lembaga_id'] ?? session('lembaga_id');
        if ($lembagaId === null) {
            return ['success' => false, 'error' => 'Konteks lembaga tidak tersedia. Pilih lembaga sebelum membuat jurnal.'];
        }

        // Tenant yang diminta tidak boleh berbeda dari tenant aktif —
        // mencegah request memalsukan lemma_id milik tenant lain.
        $lembagaSession = session('lembaga_id');
        if ($lembagaSession !== null && (string) $lembagaSession !== (string) $lembagaId) {
            return ['success' => false, 'error' => 'Lembaga jurnal tidak sesuai dengan lembaga aktif.'];
        }

        // Idempotensi berbasis referensi bisnis. `jurnal_umum` memiliki
        // unique (ref_type, ref_id): percobaan kedua untuk referensi yang
        // sama pasti ditolak database. Permintaan yang identik seharusnya
        // mengembalikan jurnal yang sudah ada, bukan menjadi galat; dan
        // permintaan yang memakai referensi sama tetapi isi berbeda harus
        // ditolak secara eksplisit, bukan diam-diam memakai jurnal lama.
        $refType = $data['ref_type'] ?? null;
        $refId = $data['ref_id'] ?? null;
        $punyaReferensi = is_string($refType) && $refType !== ''
            && is_string($refId) && $refId !== '';

        if ($punyaReferensi) {
            $hasilReferensi = $this->periksaJurnalReferensi(
                $refType,
                $refId,
                (string) $lembagaId,
                $data,
                $baris,
                $totalDebit,
                $totalKredit,
            );

            if ($hasilReferensi !== null) {
                return $hasilReferensi;
            }
        }

        // Validasi COA: ada, aktif, dan milik lembaga konteks.
        $coaIds = collect($baris)->pluck('coa_id')->unique()->values();
        $coas = Coa::withoutGlobalScope('lembaga')->whereIn('id', $coaIds)->get();

        if ($coas->count() !== $coaIds->count() || $coas->contains(fn (Coa $c) => ! $c->is_aktif)) {
            return ['success' => false, 'error' => 'Sebagian akun tidak ditemukan atau tidak aktif.'];
        }

        $milikLembagaLain = $coas->contains(function (Coa $coa) use ($lembagaId) {
            return $coa->lembaga_id !== null && (string) $coa->lembaga_id !== (string) $lembagaId;
        });

        if ($milikLembagaLain) {
            return ['success' => false, 'error' => 'Sebagian akun tidak milik lembaga aktif.'];
        }

        // Periode yang sudah tertutup tidak boleh mendapat jurnal baru.
        // Pemeriksaan yang menentukan dilakukan DI DALAM transaksi
        // (lihat closure di bawah) dengan baris periode terkunci — bila
        // diperiksa sebelum transaksi, penutupan periode bisa menyalip
        // di antara pemeriksaan dan pencatatan.
        try {
            return DB::transaction(function () use ($data, $baris, $totalDebit, $totalKredit, $lembagaId) {
                $this->periodeTutup->assertTerbukaDenganLock(
                    Carbon::parse($data['tanggal']),
                    (string) $lembagaId,
                );

                $kategori = ! empty($data['kategori_id'])
                    ? KategoriJurnal::find($data['kategori_id'])
                    : null;
                $nomor = $this->jurnalNomor->generate(
                    (string) $lembagaId,
                    JurnalNomorPrefix::dariJenis($kategori?->jenis),
                    Carbon::parse($data['tanggal']),
                );

                $jurnal = JurnalUmum::create([
                    'id' => (string) Str::uuid(),
                    'nomor' => $nomor,
                    'tanggal' => $data['tanggal'],
                    'kategori_id' => $data['kategori_id'] ?? null,
                    'keterangan' => $data['keterangan'],
                    'ref_type' => $data['ref_type'] ?? null,
                    'ref_id' => $data['ref_id'] ?? null,
                    'total_debit' => $totalDebit,
                    'total_kredit' => $totalKredit,
                    'path_lampiran' => $data['path_lampiran'] ?? null,
                    'dibuat_oleh' => $data['userId'],
                    'lembaga_id' => $lembagaId,
                ]);

                foreach ($baris as $d) {
                    JurnalUmumDetail::create([
                        'id' => (string) Str::uuid(),
                        'jurnal_umum_id' => $jurnal->id,
                        'coa_id' => $d['coa_id'],
                        'debit' => $d['debit'],
                        'kredit' => $d['kredit'],
                        'keterangan' => $d['keterangan'] ?? null,
                    ]);
                }

                $this->audit('jurnal_umum.created', $jurnal, $data['userId'], [
                    'nomor' => $nomor,
                    'total_debit' => $totalDebit,
                    'total_kredit' => $totalKredit,
                ]);

                Log::info('jurnal_umum.created', [
                    'id' => $jurnal->id,
                    'nomor' => $nomor,
                ]);

                return ['success' => true, 'jurnal' => $jurnal->fresh(['details.coa', 'kategori'])];
            });
        } catch (PeriodeTutupException|JurnalKonteksLembagaException|JurnalNomorException $e) {
            // Hanya kegagalan domain yang dikonversi menjadi pesan. Exception
            // lain (mis. insert detail gagal karena constraint database)
            // harus menerus — kalau ikut ditangkap, kegagalan tak terduga
            // akan tersamar sebagai "validasi gagal" dan jurnal yatim bisa
            // lolos tanpa terdeteksi.
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (QueryException $e) {
            // Balapan referensi: request lain membuat jurnal untuk referensi
            // yang sama lebih dulu dan unique (ref_type, ref_id) menolak
            // insert ini.
            //
            // Exception ini datang DI LUAR `DB::transaction`, sehingga
            // transaksi sudah ter-rollback dan koneksi bersih — penting
            // untuk PostgreSQL, yang membatalkan seluruh transaksi pada
            // unique violation. Karena itu lookup ulang di bawah memakai
            // koneksi yang sudah bersih, bukan koneksi yang ter-abort.
            if ($punyaReferensi && $this->adalahPelanggaranReferensi($e)) {
                $hasilReferensi = $this->periksaJurnalReferensi(
                    $refType,
                    $refId,
                    (string) $lembagaId,
                    $data,
                    $baris,
                    $totalDebit,
                    $totalKredit,
                );

                if ($hasilReferensi !== null) {
                    return $hasilReferensi;
                }
            }

            // Kegagalan infrastruktur lain tidak boleh ditelan.
            throw $e;
        }
    }

    /**
     * Periksa jurnal yang sudah ada untuk referensi bisnis tertentu.
     *
     * Mengembalikan:
     * - `null`  → tidak ada jurnal untuk referensi ini; pemanggil boleh
     *              melanjutkan (atau exception-nya harus diteruskan).
     * - array    → keputusan: jurnal yang sudah ada (permintaan identik)
     *              atau penolakan (permintaan bentrok).
     *
     * Lookup selalu dibatasi pada tenant pemanggil. Jurnal milik tenant lain
     * tidak pernah dikembalikan — tenant lain yang memakai referensi sama
     * hanya dilaporkan sebagai konflik tanpa membuka isi jurnalnya.
     *
     * @param  array<int, array{coa_id: mixed, debit: mixed, kredit: mixed}>  $baris
     */
    private function periksaJurnalReferensi(
        string $refType,
        string $refId,
        string $lembagaId,
        array $data,
        array $baris,
        float $totalDebit,
        float $totalKredit,
    ): ?array {
        $existing = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('ref_type', $refType)
            ->where('ref_id', $refId)
            ->first();

        if ($existing instanceof JurnalUmum) {
            if ($this->isiJurnalSama($existing, $data, $baris, $totalDebit, $totalKredit)) {
                // Percobaan ulang yang identik: kembalikan jurnal yang sudah
                // ada. Tidak ada jurnal baru, tidak ada counter baru.
                return [
                    'success' => true,
                    'jurnal' => $existing->fresh(['details.coa', 'kategori']),
                    'idempotent' => true,
                ];
            }

            return [
                'success' => false,
                'error' => 'Referensi sudah dipakai jurnal lain dengan isi berbeda. '
                    .'Jurnal yang ada tidak dapat digantikan pada referensi yang sama.',
            ];
        }

        // Jurnal milik tenant lain pada referensi yang sama. Isinya tidak
        // diekspos — hanya dilaporkan sebagai konflik.
        $milikTenantLain = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', $refType)
            ->where('ref_id', $refId)
            ->exists();

        if ($milikTenantLain) {
            return [
                'success' => false,
                'error' => 'Referensi sudah dipakai pada transaksi lain dan tidak dapat dipakai ulang.',
            ];
        }

        return null;
    }

    /**
     * Apakah dua isi jurnal dianggap sama?
     *
     * Identitas sebuah jurnal adalah tanggal, kategori, total, dan himpunan
     * baris detailnya. Keterangan bersifat deskriptif sehingga tidak
     * dijadikan bagian dari identitas.
     *
     * @param  array<int, array{coa_id: mixed, debit: mixed, kredit: mixed}>  $baris
     */
    private function isiJurnalSama(JurnalUmum $jurnal, array $data, array $baris, float $totalDebit, float $totalKredit): bool
    {
        if ($this->nominal($jurnal->total_debit) !== $this->nominal($totalDebit)) {
            return false;
        }

        if ($this->nominal($jurnal->total_kredit) !== $this->nominal($totalKredit)) {
            return false;
        }

        if (Carbon::parse($jurnal->tanggal)->toDateString() !== Carbon::parse($data['tanggal'])->toDateString()) {
            return false;
        }

        if ((string) ($jurnal->kategori_id ?? '') !== (string) ($data['kategori_id'] ?? '')) {
            return false;
        }

        $lama = $jurnal->details->map(fn ($d) => $this->barisSignature($d->coa_id, $d->debit, $d->kredit))
            ->sort()->values()->all();

        $baru = collect($baris)
            ->map(fn ($d) => $this->barisSignature($d['coa_id'], $d['debit'] ?? 0, $d['kredit'] ?? 0))
            ->sort()->values()->all();

        return $lama === $baru;
    }

    private function barisSignature(mixed $coaId, mixed $debit, mixed $kredit): string
    {
        return implode('|', [
            (string) $coaId,
            $this->nominal($debit),
            $this->nominal($kredit),
        ]);
    }

    private function nominal(mixed $nilai): string
    {
        return number_format((float) $nilai, 2, '.', '');
    }

    /**
     * Apakah exception ini pelanggaran unique pada referensi jurnal?
     *
     * Hanya pelanggaran unique `(ref_type, ref_id)` yang boleh ditangani
     * sebagai balapan idempoten; pelanggaran unique lain (mis. nomor jurnal)
     * harus diteruskan sebagai kegagalan infrastruktur.
     */
    private function adalahPelanggaranReferensi(QueryException $e): bool
    {
        $sql = $e->getSql();

        if (! str_contains(strtolower($sql), 'jurnal_umum')) {
            return false;
        }

        $pesan = strtolower($e->getMessage());

        if (str_contains($pesan, 'jurnal_umum_ref_unique')) {
            return true;
        }

        // Pelanggaran unique pada referensi menyebut kedua kolomnya.
        // Menariknya, pelanggaran lain (mis. "data too long for column
        // 'ref_type'") juga menyebut `ref_type` — karena itu kedua nama
        // kolom harus muncul bersama-sama agar tidak salah klasifikasi.
        return str_contains($pesan, 'ref_type') && str_contains($pesan, 'ref_id');
    }

    /**
     * Auto-generate jurnal dari transaksi kas/bank (BKM/BKK/KKM/KKK).
     *
     * Support 2 format:
     * 1. Single: { nominal, akun_counterpart } → 2 baris (kas/bank + 1 counterpart)
     * 2. Multi:  { details[] }             → baris kas/bank + N baris counterpart
     *
     * @param array{
     *   jenis: string, tanggal: string,
     *   akun_kas_bank?: string,
     *   nominal?: float, akun_counterpart?: string,
     *   details?: array, keterangan?: string,
     *   ref_type?: string, ref_id?: string, userId: string
     * } $data
     * @return array{success, jurnal?, error?}
     */
    public function autoGenerateJurnal(array $data): array
    {
        $jenis = $data['jenis'] ?? null;
        if (! in_array($jenis, ['bkm', 'bkk', 'kkm', 'kkk'])) {
            return ['success' => false, 'error' => 'Jenis transaksi tidak valid.'];
        }

        $lembagaId = $data['lembaga_id'] ?? session('lembaga_id');
        if ($lembagaId === null) {
            return ['success' => false, 'error' => 'Konteks lembaga tidak tersedia. Pilih lembaga sebelum membuat jurnal.'];
        }

        $coaBank = $this->coaUntukLembaga($data['akun_kas_bank'] ?? null, $lembagaId);
        if (! $coaBank || ! $coaBank->is_aktif) {
            return ['success' => false, 'error' => 'Akun Kas/Bank tidak ditemukan atau tidak aktif.'];
        }

        $kategori = KategoriJurnal::where('jenis', $jenis)->first();
        $kategoriId = $kategori?->id;
        $isDebitKas = in_array($jenis, ['bkm', 'kkm']);

        // ── Format multi-row: details[] array ──────────────────────────────
        // Setiap detail[].nominal = amount untuk baris tersebut.
        // Kas/Bank line: total = SUM(semua detail.nominal), sisi berlawanan dari jenis transaksi.
        // Contoh BKM: Kas DEBIT 400k, Detail1 KREDIT 200k, Detail2 KREDIT 200k. ✓
        $detailsRaw = $data['details'] ?? [];
        if (count($detailsRaw) > 0) {
            // Setiap baris harus punya akun milik lemma konteks dan nominal
            // positif yang bisa direpresentasikan. Baris tidak valid ditolak
            // seluruhnya — bukan dilewati diam-diam, karena total kas/bank
            // dihitung dari baris yang lolos, sehingga baris yang dilewati
            // membuat jurnal terlihat seimbang padahal tidak pernah
            // dicatat.
            $details = [];
            $totalNominal = 0.0;

            foreach (array_values($detailsRaw) as $urutan => $r) {
                $nominal = $r['nominal'] ?? null;

                if (! JurnalAmount::nominalValid($nominal)) {
                    return ['success' => false, 'error' => 'Nominal pada baris rincian ke-'.($urutan + 1).' bukan angka yang valid.'];
                }

                $nominal = (float) $nominal;
                if ($nominal <= 0) {
                    return ['success' => false, 'error' => 'Nominal pada baris rincian ke-'.($urutan + 1).' harus lebih dari nol.'];
                }

                $coaDetail = $this->coaUntukLembaga($r['coa_id'] ?? null, $lembagaId);
                if (! $coaDetail || ! $coaDetail->is_aktif) {
                    return ['success' => false, 'error' => 'Sebagian akun di rincian tidak valid atau tidak aktif.'];
                }

                $totalNominal += $nominal;
                $details[] = [
                    'coa_id' => $coaDetail->id,
                    'debit' => $isDebitKas ? 0 : $nominal,
                    'kredit' => $isDebitKas ? $nominal : 0,
                    'keterangan' => $r['keterangan'] ?? null,
                ];
            }

            if ($totalNominal <= 0) {
                return ['success' => false, 'error' => 'Total nominal harus lebih dari nol.'];
            }

            // Baris Kas/Bank: total di sisi berlawanan dari jenis
            // BKM/KKM → kas masuk → kas DEBIT, counterpart KREDIT → kas di DEBIT
            // BKK/KKK → kas keluar → kas KREDIT, counterpart DEBIT → kas di KREDIT
            // Jadi: isDebitKas = (jenis == BKM/KKM) → Kas di DEBIT
            array_unshift($details, [
                'coa_id' => $coaBank->id,
                'debit' => $isDebitKas ? $totalNominal : 0,
                'kredit' => $isDebitKas ? 0 : $totalNominal,
                'keterangan' => "Kas/Bank ({$coaBank->kode} {$coaBank->nama})",
            ]);

            return $this->createJurnal([
                'tanggal' => $data['tanggal'],
                'kategori_id' => $kategoriId,
                'keterangan' => $data['keterangan'] ?? '',
                'details' => $details,
                'ref_type' => $data['ref_type'] ?? null,
                'ref_id' => $data['ref_id'] ?? null,
                'userId' => $data['userId'],
                'lembaga_id' => $lembagaId,
            ]);
        }

        // ── Format single-row (legacy) ────────────────────────────────────
        $nominal = $data['nominal'] ?? null;
        if (! JurnalAmount::nominalValid($nominal)) {
            return ['success' => false, 'error' => 'Nominal bukan angka yang valid.'];
        }

        $nominal = (float) $nominal;
        if ($nominal <= 0) {
            return ['success' => false, 'error' => 'Nominal harus lebih dari nol.'];
        }

        $coaCp = $this->coaUntukLembaga($data['akun_counterpart'] ?? null, $lembagaId);
        if (! $coaCp || ! $coaCp->is_aktif) {
            return ['success' => false, 'error' => 'Akun Counterpart tidak ditemukan atau tidak aktif.'];
        }

        $details = [
            [
                'coa_id' => $coaBank->id,
                'debit' => $isDebitKas ? $nominal : 0,
                'kredit' => $isDebitKas ? 0 : $nominal,
                'keterangan' => "Kas/Bank ({$coaBank->kode} {$coaBank->nama})",
            ],
            [
                'coa_id' => $coaCp->id,
                'debit' => $isDebitKas ? 0 : $nominal,
                'kredit' => $isDebitKas ? $nominal : 0,
                'keterangan' => "Counterpart ({$coaCp->kode} {$coaCp->nama})",
            ],
        ];

        return $this->createJurnal([
            'tanggal' => $data['tanggal'],
            'kategori_id' => $kategoriId,
            'keterangan' => $data['keterangan'] ?? '',
            'details' => $details,
            'ref_type' => $data['ref_type'] ?? null,
            'ref_id' => $data['ref_id'] ?? null,
            'userId' => $data['userId'],
            'lembaga_id' => $lembagaId,
        ]);
    }

    /**
     * Ambil COA berdasarkan id, tanpa global scope, lalu pastikan COA itu
     * boleh dipakai oleh lemma konteks.
     *
     * Global scope `lembaga` hanya aktif bila session punya lemma, sehingga
     * `Coa::find()` tanpa pemeriksaan tambahan membuka celah lintas tenant
     * ketika session kosong. Lookup di sini selalu eksplisit.
     */
    private function coaUntukLembaga(mixed $coaId, mixed $lembagaId): ?Coa
    {
        if (! is_string($coaId) || $coaId === '') {
            return null;
        }

        $coa = Coa::withoutGlobalScope('lembaga')->find($coaId);
        if (! $coa) {
            return null;
        }

        if ($coa->lembaga_id !== null && (string) $coa->lembaga_id !== (string) $lembagaId) {
            return null;
        }

        return $coa;
    }

    public function listJurnal(array $filters = []): Collection
    {
        $q = JurnalUmum::with(['kategori', 'details.coa', 'pembuat']);

        if (! empty($filters['kategori_id'])) {
            $q->where('kategori_id', $filters['kategori_id']);
        }
        if (! empty($filters['kategori_jenis'])) {
            $q->whereHas('kategori', fn ($k) => $k->where('jenis', $filters['kategori_jenis']));
        }
        if (! empty($filters['tahun']) && ! empty($filters['bulan'])) {
            $q->whereYear('tanggal', $filters['tahun'])
                ->whereMonth('tanggal', $filters['bulan']);
        }
        if (! empty($filters['tanggal_dari']) && ! empty($filters['tanggal_sampai'])) {
            $q->whereBetween('tanggal', [$filters['tanggal_dari'], $filters['tanggal_sampai']]);
        }
        if (! empty($filters['q'])) {
            $q->where(fn ($w) => $w
                ->where('nomor', 'like', "%{$filters['q']}%")
                ->orWhere('keterangan', 'like', "%{$filters['q']}%")
            );
        }

        $jurnals = $q->orderByDesc('tanggal')->orderByDesc('created_at')->limit(500)->get();

        // Peta bulan tertutup per tahun — supaya tidak perlu query per jurnal.
        $petaTertutup = $this->periodeTutup->petaBulanTertutup(
            $jurnals->map(fn (JurnalUmum $j) => (int) $j->tanggal->year)->all(),
        );

        return $jurnals->map(function (JurnalUmum $j) use ($petaTertutup) {
            $data = $this->presentJurnal($j);

            $tertutup = isset($petaTertutup[(int) $j->tanggal->year][(int) $j->tanggal->month]);
            $data['periode_tertutup'] = $tertutup;

            if ($tertutup) {
                $data['can_delete'] = false;
            }

            return $data;
        });
    }

    public function getJurnal(string $id): ?array
    {
        $j = JurnalUmum::with(['kategori', 'details.coa', 'pembuat'])->find($id);

        return $j ? $this->presentJurnal($j, withDetails: true) : null;
    }

    public function deleteJurnal(string $id, string $userId): bool
    {
        $j = JurnalUmum::find($id);
        if (! $j) {
            return false;
        }
        if ($j->ref_type) {
            throw new \RuntimeException('Jurnal berasal dari transaksi sistem. Tidak dapat dihapus.');
        }

        // Penghapusan jurnal pada periode tertutup ditolak. Pemeriksaan
        // dilakukan dengan baris periode terkunci di dalam transaksi —
        // supaya penghapusan tidak bisa lolos di antara pemeriksaan dan
        // hapus, dan detail + header terhapus secara atomik.
        return DB::transaction(function () use ($j, $userId) {
            $this->periodeTutup->assertTerbukaDenganLock(
                Carbon::parse($j->tanggal),
                $j->lembaga_id === null ? null : (string) $j->lembaga_id,
            );

            // Jejak audit penghapusan. Tanpa catatan ini, nomor jurnal yang
            // pernah terbit lalu dihapus menjadi indistinguishable dari
            // nomor yang hanya pernah dialokasikan — celah sekuensnya tidak
            // bisa dijelaskan pada audit rekonsiliasi.
            AuditTrail::create([
                'id' => (string) Str::uuid(),
                'aktor_id' => $userId,
                'aksi' => 'jurnal_umum.deleted',
                'target_type' => 'JurnalUmum',
                'target_id' => $j->id,
                'data_sebelum' => [
                    'nomor' => $j->nomor,
                    'tanggal' => Carbon::parse($j->tanggal)->toDateString(),
                    'total_debit' => (float) $j->total_debit,
                    'total_kredit' => (float) $j->total_kredit,
                ],
                'data_sesudah' => null,
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent() ?? 'system:AccountingService',
                'lembaga_id' => app(LembagaResolver::class)->resolve($j->lembaga_id, $userId),
            ]);

            $j->details()->delete();
            $j->delete();

            return true;
        });
    }

    // ═══════════════════════════════════════════════════════════════════════
    // General Ledger
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Buku Besar — saldo per akun dalam periode tertentu.
     * Menggabungkan data dari:
     *   1. Jurnal Umum (coa_id -> jurnal_umum_detail)
     *   2. LedgerEntry lama (coa mapping -> nominal_neto/debit/kredit)
     */
    public function bukuBesar(array $filters = []): array
    {
        $coaId = $filters['coa_id'] ?? null;
        $tahun = $filters['tahun'] ?? now()->year;
        $bulan = $filters['bulan'] ?? null;

        $tanggalDari = $bulan
            ? Carbon::create($tahun, $bulan, 1)->startOfMonth()
            : Carbon::create($tahun, 1, 1)->startOfYear();

        $tanggalSampai = $bulan
            ? Carbon::create($tahun, $bulan, 1)->endOfMonth()
            : Carbon::create($tahun, 12, 31)->endOfYear();

        // Get COA (either specific or all)
        $coaQuery = Coa::query()->aktif()->orderBy('kode');
        if ($coaId) {
            $coaQuery->where('id', $coaId);
        }
        $akuns = $coaQuery->get();

        $result = [];
        foreach ($akuns as $coa) {
            $saldoAwal = $this->saldoAwal($coa, $tanggalDari);
            $mutasi = $this->mutasiPeriode($coa, $tanggalDari, $tanggalSampai);
            $saldoAkhir = $this->saldoAkhirNormal($coa, $saldoAwal, $mutasi);

            // For normal debit accounts: saldo_debit = saldoAwal + mutasiDebit - mutasiKredit
            // For normal credit accounts: saldo_kredit = saldoAwal + mutasiKredit - mutasiDebit
            //
            // Saldo ditampilkan bertanda, TIDAK di-clamp ke nol. Saldo negatif
            // berarti saldo berada di sisi berlawanan dengan sisi normal akun
            // (mis. piutang usaha menjadi kredit karena overpayment) — itu
            // gejala yang harus terlihat, bukan sesuatu yang disembunyikan
            // dengan memaksa nilainya menjadi nol. Nilai absolut dan sisi
            // aktual disediakan terpisah supaya presentation layer tidak
            // perlu menebak.
            $saldoNormal = $this->saldoNormalTerpisah($coa, $saldoAkhir);

            $result[] = [
                'id' => $coa->id,
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'jenis' => $coa->jenis,
                'jenis_label' => Coa::$JENIS_LABEL[$coa->jenis] ?? $coa->jenis,
                'kelompok' => $coa->kelompok,
                'saldo_awal' => round((float) $saldoAwal, 2),
                'mutasi_debit' => round((float) $mutasi['debit'], 2),
                'mutasi_kredit' => round((float) $mutasi['kredit'], 2),
                'saldo_akhir' => round((float) $saldoAkhir, 2),
                'saldo_normal' => $saldoNormal,
            ];
        }

        return $result;
    }

    /**
     * Detail buku besar — semua baris jurnal per akun dalam periode.
     */
    public function bukuBesarDetail(string $coaId, array $filters = []): ?array
    {
        $coa = Coa::find($coaId);
        if (! $coa) {
            return null;
        }

        $tahun = $filters['tahun'] ?? now()->year;
        $bulan = $filters['bulan'] ?? null;

        $tanggalDari = $bulan
            ? Carbon::create($tahun, $bulan, 1)->startOfMonth()
            : Carbon::create($tahun, 1, 1)->startOfYear();

        $tanggalSampai = $bulan
            ? Carbon::create($tahun, $bulan, 1)->endOfMonth()
            : Carbon::create($tahun, 12, 31)->endOfYear();

        $saldoAwal = $this->saldoAwal($coa, $tanggalDari);

        $details = JurnalUmumDetail::with(['jurnal.kategori', 'coa'])
            ->join('jurnal_umum', 'jurnal_umum_detail.jurnal_umum_id', '=', 'jurnal_umum.id')
            ->where('jurnal_umum_detail.coa_id', $coaId)
            ->whereBetween('jurnal_umum.tanggal', [$tanggalDari->toDateString(), $tanggalSampai->toDateString()])
            ->orderBy('jurnal_umum.tanggal')
            ->orderBy('jurnal_umum.created_at')
            ->get(['jurnal_umum_detail.*'])
            ->map(fn (JurnalUmumDetail $d) => [
                'id' => $d->id,
                'jurnal_id' => $d->jurnal_umum_id,
                'nomor_jurnal' => $d->jurnal?->nomor,
                'tanggal' => $d->jurnal?->tanggal?->toDateString(),
                'keterangan_jurnal' => $d->jurnal?->keterangan,
                'kategori' => $d->jurnal?->kategori?->nama,
                'debit' => (float) $d->debit,
                'kredit' => (float) $d->kredit,
                'keterangan_baris' => $d->keterangan,
            ]);

        $mutasi = $this->mutasiPeriode($coa, $tanggalDari, $tanggalSampai);

        return [
            'coa' => [
                'id' => $coa->id,
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'jenis' => $coa->jenis,
                'jenis_label' => Coa::$JENIS_LABEL[$coa->jenis] ?? $coa->jenis,
                'kelompok' => $coa->kelompok,
            ],
            'periode' => [
                'dari' => $tanggalDari->toDateString(),
                'sampai' => $tanggalSampai->toDateString(),
                'tahun' => (int) $tahun,
                'bulan' => $bulan ? (int) $bulan : null,
            ] + $this->periodeTutup->statusLaporan((int) $tahun, $bulan ? (int) $bulan : null),
            'saldo_awal' => round((float) $saldoAwal, 2),
            'total_debit' => round((float) $mutasi['debit'], 2),
            'total_kredit' => round((float) $mutasi['kredit'], 2),
            'saldo_akhir' => $this->saldoAkhirNormal($coa, $saldoAwal, $mutasi),
            'details' => $details,
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Dashboard
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Dashboard akuntansi untuk satu periode.
     *
     * Filter `tahun` + `bulan` (opsional).
     *   - Tanpa filter sama sekali → bulan berjalan (perilaku lama).
     *   - `tahun` saja            → satu tahun penuh.
     *   - `tahun` + `bulan`       → satu bulan.
     */
    public function dashboard(array $filters = []): array
    {
        $now = now();

        $pakaiFilter = array_key_exists('tahun', $filters) || array_key_exists('bulan', $filters);
        $tahun = $pakaiFilter ? (int) (($filters['tahun'] ?? null) ?: $now->year) : $now->year;

        // Bulan di luar rentang 1-12 dianggap "tanpa bulan" → satu tahun penuh.
        $bulan = $pakaiFilter ? ($filters['bulan'] ?? null) : $now->month;
        $bulan = ($bulan && (int) $bulan >= 1 && (int) $bulan <= 12) ? (int) $bulan : null;

        $dari = $bulan
            ? Carbon::create($tahun, (int) $bulan, 1)->startOfMonth()
            : Carbon::create($tahun, 1, 1)->startOfYear();

        $sampai = $bulan
            ? Carbon::create($tahun, (int) $bulan, 1)->endOfMonth()
            : Carbon::create($tahun, 12, 31)->endOfYear();

        $dariStr = $dari->toDateString();
        $sampaiStr = $sampai->toDateString();

        // Baris jurnal periode terpilih — dihitung dari jurnal yang sama persis
        // dengan yang ditampilkan di halaman Jurnal Umum.
        $baris = JurnalUmumDetail::query()
            ->with('coa:id,kode,nama,jenis,kelompok')
            ->whereHas('jurnal', fn ($j) => $j->whereBetween('tanggal', [$dariStr, $sampaiStr]))
            ->get(['id', 'coa_id', 'debit', 'kredit']);

        $totalDebit = '0';
        $totalKredit = '0';
        $totalPendapatan = '0'; // net: kredit - debit
        $totalBeban = '0';      // net: debit - kredit

        foreach ($baris as $b) {
            $debit = (string) $b->debit;
            $kredit = (string) $b->kredit;

            $totalDebit = bcadd($totalDebit, $debit, 2);
            $totalKredit = bcadd($totalKredit, $kredit, 2);

            $jenis = $b->coa?->jenis;
            if (in_array($jenis, [Coa::JENIS_PENDAPATAN, Coa::JENIS_PENDAPATAN_LAIN], true)) {
                $totalPendapatan = bcadd($totalPendapatan, bcsub($kredit, $debit, 2), 2);
            } elseif (in_array($jenis, [Coa::JENIS_BEBAN, Coa::JENIS_BEBAN_LAIN], true)) {
                $totalBeban = bcadd($totalBeban, bcsub($debit, $kredit, 2), 2);
            }
        }

        $jumlahJurnal = JurnalUmum::whereBetween('tanggal', [$dariStr, $sampaiStr])->count();

        // Saldo kas & bank — akumulasi seluruh jurnal s.d. akhir periode.
        // Hanya akun kas & bank, bukan seluruh aktiva lancar (piutang/
        // persediaan tidak boleh ikut dihitung sebagai kas).
        // Untuk periode berjalan, batasnya "hari ini" supaya jurnal bertanggal
        // masa depan di bulan yang sama tidak ikut terhitung.
        $sampaiHitung = $sampai->copy()->min($now);
        $saldoKasBank = '0';
        foreach ($this->akunKasBank() as $coa) {
            $saldoKasBank = bcadd($saldoKasBank, $this->saldoAkhir($coa, $sampaiHitung), 2);
        }

        $labaRugi = bcsub($totalPendapatan, $totalBeban, 2);

        return [
            'periode' => [
                'tahun' => $tahun,
                'bulan' => $bulan ? (int) $bulan : null,
                'dari' => $dariStr,
                'sampai' => $sampaiStr,
            ] + $this->periodeTutup->statusLaporan($tahun, $bulan),
            'ringkasan' => [
                'total_debit' => (float) $totalDebit,
                'total_kredit' => (float) $totalKredit,
                'jumlah_jurnal' => $jumlahJurnal,
                'saldo_kas_bank' => (float) $saldoKasBank,
                'total_pendapatan' => (float) $totalPendapatan,
                'total_beban' => (float) $totalBeban,
                'laba_rugi' => (float) $labaRugi,
            ],
            'jumlah_coa' => Coa::query()->aktif()->count(),
            'jumlah_kategori' => KategoriJurnal::where('is_aktif', true)->count(),
            'tanggal_snapshot' => $sampaiHitung->toDateString(),
        ];
    }

    /**
     * Status tutup buku untuk satu periode — dipakai halaman buku besar dan
     * daftar jurnal supaya pengguna tahu angka yang tampilannya sudah final.
     *
     * @return array{tertutup: bool, sebagian_tertutup: bool, jumlah_bulan_tertutup: int, jumlah_bulan: int}
     */
    public function statusPeriode(int $tahun, ?int $bulan = null): array
    {
        return $this->periodeTutup->statusLaporan($tahun, $bulan);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Private helpers
    // ═══════════════════════════════════════════════════════════════════════

    private function saldoAwal(Coa $coa, Carbon $tanggalDari): string
    {
        $before = $tanggalDari->copy()->subDay()->toDateString();

        $jDetails = JurnalUmumDetail::where('coa_id', $coa->id)
            ->whereHas('jurnal', fn ($j) => $j->where('tanggal', '<=', $before))
            ->get();

        $totalDebit = '0';
        $totalKredit = '0';
        foreach ($jDetails as $d) {
            $totalDebit = bcadd($totalDebit, $d->debit, 2);
            $totalKredit = bcadd($totalKredit, $d->kredit, 2);
        }

        if ($coa->isDebitNormal()) {
            return bcsub($totalDebit, $totalKredit, 2);
        }

        return bcsub($totalKredit, $totalDebit, 2);
    }

    /**
     * Sisi normal sebuah akun beserta saldo bertandanya.
     *
     * - `tipe`   : sisi normal akun (tidak berubah).
     * - `nilai`  : saldo bertanda pada sisi normal. Negatif berarti saldo
     *              berada di sisi berlawanan.
     * - `sisi_aktual`: sisi tempat saldo sebenarnya berada.
     */
    private function saldoNormalTerpisah(Coa $coa, float $saldoAkhir): array
    {
        $sisiNormal = $coa->isDebitNormal() ? 'debit' : 'kredit';
        $sisiAktual = $saldoAkhir < 0
            ? ($sisiNormal === 'debit' ? 'kredit' : 'debit')
            : $sisiNormal;

        return [
            'tipe' => $sisiNormal,
            'nilai' => round((float) $saldoAkhir, 2),
            'nilai_absoluta' => round(abs((float) $saldoAkhir), 2),
            'sisi_aktual' => $sisiAktual,
            'berlawanan_dengan_sisi_normal' => $saldoAkhir < 0,
        ];
    }

    /**
     * Saldo akhir sebuah akun pada sisi normalnya.
     *
     * Debit-normal: saldoAwal + mutasi debit − mutasi kredit.
     * Kredit-normal: saldoAwal + mutasi kredit − mutasi debit.
     *
     * Nilai negatif berarti saldo berada di sisi berlawanan dengan sisi
     * normal akun (mis. akun kas dengan saldo kredit) — bukan error.
     * Rumus ini dipakai bersama oleh daftar buku besar dan detailnya
     * sehingga keduanya tidak pernah menampilkan angka berbeda.
     */
    private function saldoAkhirNormal(Coa $coa, string $saldoAwal, array $mutasi): float
    {
        $debit = bcadd($saldoAwal, $mutasi['debit'], 2);
        $kredit = bcadd($mutasi['kredit'], 0, 2);

        return round((float) ($coa->isDebitNormal()
            ? bcsub($debit, $kredit, 2)
            : bcsub($kredit, $debit, 2)), 2);
    }

    private function mutasiPeriode(Coa $coa, Carbon $dari, Carbon $sampai): array
    {
        $details = JurnalUmumDetail::where('coa_id', $coa->id)
            ->whereHas('jurnal', fn ($j) => $j
                ->whereBetween('tanggal', [$dari->toDateString(), $sampai->toDateString()])
            )
            ->get();

        return [
            'debit' => (string) $details->sum('debit'),
            'kredit' => (string) $details->sum('kredit'),
        ];
    }

    /**
     * Saldo akhir satu akun s.d. tanggal (inklusif).
     *
     * Akumulasi langsung seluruh jurnal — bukan "saldo awal + mutasi
     * periode", karena saldo awal sudah memuat mutasi periode tersebut
     * sehingga hasilnya dobel hitung.
     */
    private function saldoAkhir(Coa $coa, Carbon $tanggal): string
    {
        $details = JurnalUmumDetail::where('coa_id', $coa->id)
            ->whereHas('jurnal', fn ($j) => $j->where('tanggal', '<=', $tanggal->toDateString()))
            ->get(['debit', 'kredit']);

        $totalDebit = '0';
        $totalKredit = '0';
        foreach ($details as $d) {
            $totalDebit = bcadd($totalDebit, (string) $d->debit, 2);
            $totalKredit = bcadd($totalKredit, (string) $d->kredit, 2);
        }

        if ($coa->isDebitNormal()) {
            return bcsub($totalDebit, $totalKredit, 2);
        }

        return bcsub($totalKredit, $totalDebit, 2);
    }

    /**
     * Akun kas & bank yang dipakai modul keuangan.
     *
     * Klasifikasi tidak lagi memakai daftar kode global. Sumbernya
     * {@see AkunKasService}: penunjuk eksplisit milik lembaga
     * (`lembaga.default_bank_coa_id`) dan konvensi kode warisan yang
     * **hanya** berlaku untuk akun milik lembaga itu sendiri. Setiap akun
     * divalidasi kelayakannya (jenis aktiva lancar, kelompok debit) dan
     * keterbatasan klasifikasinya dilaporkan pada laporan arus kas.
     *
     * Pencocokan nama (`LIKE 'kas%'` / `LIKE '%bank%'`) tetap tidak
     * dipakai: akun non-kas yang namanya mengandung kata tersebut —
     * misalnya "Kasbon Piutang" pada `aktiva_lancar` — akan ikut
     * terhitung sebagai kas dan membuat arus kas salah.
     *
     * Akun non-aktif tetap dihitung karena saldonya masih ada di buku
     * besar.
     */
    public function akunKasBank(): Collection
    {
        return $this->akunKas->akunKasBank(session('lembaga_id'));
    }

    /**
     * Keterbatasan klasifikasi kas/bank yang aktif untuk lembaga saat ini.
     *
     * @return array<int, string>
     */
    public function keterbatasanAkunKasBank(): array
    {
        return $this->akunKas->keterbatasan(session('lembaga_id'));
    }

    /**
     * Asal klasifikasi kas/bank yang aktif untuk lembaga saat ini.
     *
     * dipakai laporan arus kas supaya sumber klasifikasinya terlihat:
     * penunjuk eksplisit milik lembaga, konvensi kode warisan, atau tidak
     * ada akun kas sama sekali.
     *
     * @return array{sumber: string, akun_eksplisit: array<int, string>, akun_warisan: array<int, string>, akun_ditolak: array<int, array{coa_id: string, kode: string, alasan: string}>}
     */
    public function sumberKlasifikasiKasBank(): array
    {
        return $this->akunKas->sumberKlasifikasi(session('lembaga_id'));
    }

    private function presentJurnal(JurnalUmum $j, bool $withDetails = false): array
    {
        $base = [
            'id' => $j->id,
            'nomor' => $j->nomor,
            'tanggal' => $j->tanggal?->toDateString(),
            'kategori' => $j->kategori ? [
                'id' => $j->kategori->id,
                'nama' => $j->kategori->nama,
                'jenis' => $j->kategori->jenis,
            ] : null,
            'keterangan' => $j->keterangan,
            'ref_type' => $j->ref_type,
            'total_debit' => (float) $j->total_debit,
            'total_kredit' => (float) $j->total_kredit,
            'is_balanced' => $j->isBalanced(),
            'dibuat_oleh' => $j->pembuat?->nama ?? $j->dibuat_oleh,
            'tanggal_dibuat' => $j->created_at?->toIso8601String(),
            'can_delete' => $j->ref_type === null,
        ];

        if ($withDetails) {
            $base['details'] = $j->details->map(fn (JurnalUmumDetail $d) => [
                'id' => $d->id,
                'coa' => $d->coa ? [
                    'id' => $d->coa->id,
                    'kode' => $d->coa->kode,
                    'nama' => $d->coa->nama,
                    'jenis' => $d->coa->jenis,
                ] : null,
                'debit' => (float) $d->debit,
                'kredit' => (float) $d->kredit,
                'keterangan' => $d->keterangan,
            ])->values();
        }

        return $base;
    }

    private function audit(string $aksi, JurnalUmum $j, string $userId, array $extra): void
    {
        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $userId,
            'aksi' => $aksi,
            'target_type' => 'JurnalUmum',
            'target_id' => $j->id,
            'lembaga_id' => app(LembagaResolver::class)->resolve($j->lembaga_id, $userId),
            'data_sebelum' => null,
            'data_sesudah' => array_merge([
                'nomor' => $j->nomor,
                'total' => (float) $j->total_debit,
            ], $extra),
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }
}
