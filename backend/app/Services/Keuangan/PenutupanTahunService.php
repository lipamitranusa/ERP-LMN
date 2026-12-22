<?php

namespace App\Services\Keuangan;

use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\JurnalUmum;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * PenutupanTahunService — penutupan buku tahunan (C.5).
 *
 * Penutupan **bulanan** dan **tahunan** adalah dua operasi berbeda:
 *
 *   - `PeriodeTutupService` mengunci satu bulan. Tidak ada jurnal yang
 *     dibuat; angka bulan itu hanya dibekukan.
 *   - Service ini memindahkan saldo akun nominal (pendapatan dan beban)
 *     ke akun modal yang **dipetakan pemanggil**, lalu mengunci bulan
 *     penutup. Hanya satu jurnal penutup yang boleh ada untuk satu tahun buku.
 *
 * Yang **tidak** dilakukan aplikasi ini — dan memang tidak boleh ditebak:
 *
 *   - **Pemetaan akun modal.** Tidak ada default. Akun 3102/3103 yang
 *     disebut di register adalah **kandidat**, belum keputusan — jadi
 *     pemetaan harus diberikan pemanggil dan divalidasi (akun modal,
 *     kredit-normal, aktif, milik lembaga yang sama).
 *   - **Tanggal penutupan.** Tanggal yang diminta dipakai apa adanya;
 *     tidak dipindahkan ke hari ini.
 *
 * Yang **sudah** diputuskan (arah Product Owner, disetujui) dan diterapkan
 * di sini:
 *
 *   - **Kalender tahun buku = 1 Januari – 31 Desember.** Batas periode
 *     penuh tidak lagi harus disebut pemanggil; kalau pemanggil tidak
 *     menyebutnya, arah kalender itu yang dipakai
 *     (`PeriodeBukuService`). Periode yang tetap dipanggil sendiri
 *     diproses apa adanya dan perbedaannya **diumumkan** sebagai
 *     peringatan. Tahun buku historis tidak pernah diubah, di-backfill,
 *     atau ditafsir ulang.
 *   - **Aktor penutup tidak boleh dipalsukan.** Aktor diturunkan dari
 *     pengguna yang terautentikasi bila ada, harus ada, dan harus
 *     menjadi anggota lembaga aktif.
 *
 * Karena itu jalur tulisannya **fail-closed**: bila keputusan yang
 * diperlukan tidak diberikan, operasi ditolak dengan blocker yang
 * eksplisit, dan `pratinjau()` tetap bisa dipakai untuk melihat apa yang
 * akan terjadi tanpa menulis apa pun.
 *
 * Jurnal penutup:
 *   - memakai `AccountingService::createJurnal()` sehingga penomoran
 *     atomik, validasi COA, dan idempotensi berbasis
 *     `(ref_type, ref_id)` tetap berlaku;
 *   - `ref_id` memuat id lembaga sehingga unik secara global;
 *   - **tidak** memuat nomor/nilai fiktif: setiap nominal ditutup dengan
 *     saldo bertanda sebenarnya, dan sisi ekuitas memakai nilai yang
 *     sama persis — tidak ada pembulatan atau "koreksi laba ditahan";
 *   - tahun tanpa hasil tidak menghasilkan jurnal isi nol;
 *   - akun ekuitas tujuan yang **sudah memuat hasil tahun buku ini**
 *     ditolak: menutupnya lagi akan menghitung laba berjalan dua kali.
 */
class PenutupanTahunService
{
    /**
     * Identitas jurnal penutup tahunan di `jurnal_umum.ref_type`.
     */
    public const REF_JURNAL_PENUTUP = 'jurnal_penutup_tahun';

    public function __construct(
        private AccountingService $accounting,
        private PeriodeTutupService $periodeTutup,
        private PeriodeBukuService $periodeBuku,
    ) {}

    // ═══════════════════════════════════════════════════════════════════════
    // Pratinjau — read-only
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Pratinjau penutupan: apa yang akan dipindahkan, ke mana, dan apa
     * yang masih menjadi penghalang.
     *
     * Tidak menulis apa pun ke database.
     *
     * @param  array{
     *     tahun?: int|string|null,
     *     periode_awal?: string|null,
     *     periode_akhir?: string|null,
     *     tanggal?: string|null,
     *     pemetaan_ekuitas?: array<string, int|string|float>|null
     * }  $params
     * @return array<string, mixed>
     */
    public function pratinjau(array $params = []): array
    {
        return $this->analisis($params);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Penutupan — guarded write
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Tutup tahun buku: post jurnal penutup, lalu kunci bulan penutup.
     *
     * @param  array{
     *     tahun?: int|string|null,
     *     periode_awal?: string|null,
     *     periode_akhir?: string|null,
     *     tanggal?: string|null,
     *     pemetaan_ekuitas?: array<string, int|string|float>|null,
     *     userId?: string|null,
     *     catatan?: string|null
     * }  $params
     * @return array<string, mixed>
     */
    public function tutupTahun(array $params = []): array
    {
        $lembagaId = session('lembaga_id');

        if (! $lembagaId) {
            return [
                'success' => false,
                'error' => 'Konteks lembaga tidak tersedia. Penutupan tahun buku hanya bisa dilakukan pada satu lembaga.',
                'blocker' => ['Konteks lembaga tidak tersedia.'],
            ];
        }

        $analisis = $this->analisis($params);

        // Percobaan ulang: jurnal penutup untuk tahun buku ini sudah ada.
        // Pemeriksaan ini harus mendahului blocker "periode sudah tertutup",
        // karena penutupan yang berhasil memang meninggalkan bulan penutup
        // terkunci.
        $refId = self::refId((string) $lembagaId, (int) ($params['tahun'] ?? 0));
        $jurnalAda = $this->cariJurnalPenutup((string) $lembagaId, $refId);

        if ($jurnalAda !== null) {
            $sama = $this->isiSamaDenganPermintaan($jurnalAda, $analisis);

            if (! $sama) {
                return [
                    'success' => false,
                    'error' => 'Tahun buku ini sudah ditutup dengan jurnal penutup yang berbeda isinya. Jurnal yang ada tidak dapat digantikan.',
                    'jurnal' => $jurnalAda,
                    'idempotent' => false,
                ];
            }

            return [
                'success' => true,
                'idempotent' => true,
                'jurnal' => $jurnalAda,
                'hasil_tahun' => $analisis['hasil_tahun'],
                'message' => 'Tahun buku ini sudah ditutup. Jurnal penutup yang ada dikembalikan tanpa membuat jurnal baru.',
            ];
        }

        if (! $analisis['siap']) {
            return [
                'success' => false,
                'error' => 'Penutupan tahun buku belum bisa dijalankan.',
                'blocker' => $analisis['blocker'],
                'peringatan' => $analisis['peringatan'],
            ];
        }

        $userId = $params['userId'] ?? null;
        $tanggal = Carbon::parse($analisis['tanggal'])->startOfDay();
        $tahun = (int) $analisis['tahun'];
        $bulanPenutup = $tanggal->month;

        try {
            return DB::transaction(function () use ($lembagaId, $refId, $analisis, $tanggal, $tahun, $bulanPenutup, $userId, $params) {
                // Kunci baris periode bulan penutup — mutex yang sama dengan
                // pencatatan jurnal dan penutupan bulanan.
                $this->periodeTutup->kunciPeriode((string) $lembagaId, $tahun, $bulanPenutup);

                // Balapan close/close: proses lain mungkin sudah menutup
                // tahun buku ini sambil menunggu kunci. Jurnal yang ada
                // dikembalikan apa adanya.
                $jurnalAda = $this->cariJurnalPenutup((string) $lembagaId, $refId);

                if ($jurnalAda !== null) {
                    return [
                        'success' => true,
                        'idempotent' => true,
                        'jurnal' => $jurnalAda,
                        'hasil_tahun' => $analisis['hasil_tahun'],
                        'message' => 'Tahun buku ini sudah ditutup oleh proses lain. Jurnal penutup yang ada dikembalikan.',
                    ];
                }

                // Pemeriksaan diulang di dalam kunci.
                $analisisUlang = $this->analisis($params, true);

                if (! $analisisUlang['siap']) {
                    return [
                        'success' => false,
                        'error' => 'Penutupan tahun buku belum bisa dijalankan.',
                        'blocker' => $analisisUlang['blocker'],
                        'peringatan' => $analisisUlang['peringatan'],
                    ];
                }

                // Tahun tanpa hasil: tidak ada jurnal isi nol yang dibuat.
                // Periodenya tetap dikunci.
                if (! $analisisUlang['boleh_posting_jurnal']) {
                    $tutup = $this->periodeTutup->tutup(
                        $tahun,
                        $bulanPenutup,
                        $userId,
                        'Penutupan tahun buku '.$tahun.' — tidak ada hasil untuk ditutup.',
                    );

                    if (! ($tutup['success'] ?? false)) {
                        throw new RuntimeException('Gagal mengunci bulan penutup: '.(string) ($tutup['error'] ?? 'tidak diketahui'));
                    }

                    return [
                        'success' => true,
                        'tanpa_jurnal' => true,
                        'jurnal' => null,
                        'hasil_tahun' => $analisisUlang['hasil_tahun'],
                        'message' => 'Tidak ada saldo akun nominal pada periode ini, sehingga tidak ada jurnal penutup. Bulan penutup tetap dikunci.',
                    ];
                }

                $hasilJurnal = $this->accounting->createJurnal([
                    'details' => $analisisUlang['baris_jurnal'],
                    'tanggal' => $tanggal->toDateString(),
                    'keterangan' => 'Penutupan buku '.$tahun.' — pemindahan hasil tahun ke modal',
                    'ref_type' => self::REF_JURNAL_PENUTUP,
                    'ref_id' => $refId,
                    'userId' => $userId,
                ]);

                if (! ($hasilJurnal['success'] ?? false)) {
                    throw new RuntimeException('Jurnal penutup gagal dibuat: '.(string) ($hasilJurnal['error'] ?? 'tidak diketahui'));
                }

                // Titik injeksi kegagalan — dipakai bukti bahwa jurnal dan
                // penguncian periode ikut digulung kalau salah satunya gagal.
                $this->setelahJurnalTercatat();

                $tutup = $this->periodeTutup->tutup(
                    $tahun,
                    $bulanPenutup,
                    $userId,
                    $params['catatan'] ?? ('Penutupan tahun buku '.$tahun.'.'),
                );

                if (! ($tutup['success'] ?? false)) {
                    throw new RuntimeException('Gagal mengunci bulan penutup: '.(string) ($tutup['error'] ?? 'tidak diketahui'));
                }

                Log::info('penutupan_tahun.selesai', [
                    'lembaga_id' => $lembagaId,
                    'tahun' => $tahun,
                    'jurnal_id' => (string) ($hasilJurnal['jurnal']->id ?? ''),
                    'jurnal_nomor' => (string) ($hasilJurnal['jurnal']->nomor ?? ''),
                    'oleh' => $userId,
                ]);

                return [
                    'success' => true,
                    'idempotent' => (bool) ($hasilJurnal['idempotent'] ?? false),
                    'jurnal' => $hasilJurnal['jurnal'] ?? null,
                    'hasil_tahun' => $analisisUlang['hasil_tahun'],
                    'message' => 'Tahun buku '.$tahun.' berhasil ditutup.',
                ];
            });
        } catch (RuntimeException $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Titik injeksi kegagalan setelah jurnal tercatat dan sebelum periode
     * dikunci.
     *
     * Kelas turunan pada test dapat menimpanya untuk membuktikan bahwa
     * jurnal ikut tergulung saat operasi gagal — tidak boleh ada keadaan
     * keuangan separuh.
     */
    protected function setelahJurnalTercatat(): void
    {
        // Sengaja kosong.
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Analisis (baca-saja)
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Menghitung apa yang akan ditutup dan apa yang masih menghambat.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function analisis(array $params, bool $lewatiPemetaan = false): array
    {
        $lembagaId = (string) (session('lembaga_id') ?? '');
        $blocker = [];
        $peringatan = [];

        $tahun = (int) ($params['tahun'] ?? 0);

        if ($tahun < 1900 || $tahun > 2200) {
            $blocker[] = 'Tahun buku wajib diisi dengan tahun yang valid.';
        }

        // Aktor penutup harus ada, milik lembaga aktif, dan tidak boleh
        // dipalsukan — jejak audit tanpa pelaku yang sah tidak diterima.
        $aktorId = (string) ($params['userId'] ?? '');

        if ($aktorId === '') {
            $blocker[] = 'Aktor penutup wajib diisi.';
        } else {
            $aktor = AkunPengguna::withoutGlobalScope('lembaga')->find($aktorId);

            if (! $aktor) {
                $blocker[] = 'Aktor penutup tidak ditemukan.';
            } elseif (! $aktor->belongsToLembaga($lembagaId)) {
                $blocker[] = 'Aktor penutup bukan anggota lembaga aktif.';
            } else {
                // Bila ada pengguna yang terautentikasi, akornya harus
                // orang itu juga. Pemanggil tidak boleh menunjuk pelaku
                // lain.
                $pengguna = auth()->user();

                if ($pengguna !== null && (string) $pengguna->id !== $aktorId) {
                    $blocker[] = 'Aktor penutup harus sama dengan pengguna yang sedang masuk.';
                }
            }
        }

        // Batas periode: yang diminta pemanggil, atau arah kalender
        // Product Owner (1 Januari – 31 Desember) bila tidak disebut.
        $window = $this->periodeBuku->windowEfektif($tahun, $params);

        $awal = $this->parseTanggal($window['periode_awal']);
        $akhir = $this->parseTanggal($window['periode_akhir']);
        $tanggal = $this->parseTanggal($window['tanggal']);

        if ($awal === null || $akhir === null || $tanggal === null) {
            $blocker[] = 'Periode awal, periode akhir, dan tanggal penutupan harus memakai format YYYY-MM-DD.';
        } elseif ($awal->gt($akhir)) {
            $blocker[] = 'Periode awal tidak boleh berada setelah periode akhir.';
        } elseif ($tanggal->lt($awal) || $tanggal->gt($akhir)) {
            $blocker[] = 'Tanggal penutupan harus berada di dalam periode tahun buku.';
        } elseif ($tanggal->gt(Carbon::today()->endOfDay())) {
            $blocker[] = 'Tanggal penutupan tidak boleh berada di masa depan.';
        } else {
            // Kelayakan arah kalender untuk lembaga ini dan tahun buku
            // historisnya — dilaporkan, tidak mengubah apa pun.
            $kelayakan = $this->periodeBuku->kelayakan($lembagaId, $tahun, $window);

            foreach ($kelayakan['peringatan'] as $catatan) {
                $peringatan[] = $catatan;
            }
        }

        if ($blocker !== [] || $awal === null || $akhir === null || $tanggal === null) {
            return $this->hasilAnalisis($blocker, $peringatan, $tahun, null, null, null, [], []);
        }

        // ── Saldo akun nominal dalam periode tahun buku ──────────────────
        $nominal = $this->saldoNominal((string) $lembagaId, $awal, $akhir);

        $totalSaldo = Desimal::nol();
        $barisNominal = [];

        foreach ($nominal as $akun) {
            $saldo = Desimal::dari($akun['saldo'], 'saldo akun nominal');

            if (Desimal::samaDengan($saldo, Desimal::nol())) {
                continue;
            }

            $totalSaldo = Desimal::tambah($totalSaldo, $saldo);

            $barisNominal[] = [
                'coa_id' => $akun['coa_id'],
                'kode' => $akun['kode'],
                'nama' => $akun['nama'],
                'saldo' => $saldo,
                // Baris penutup: membalik saldo bertanda sebenarnya.
                'debit' => Desimal::lebihKecil($saldo, Desimal::nol()) ? Desimal::kurang(Desimal::nol(), $saldo) : Desimal::nol(),
                'kredit' => Desimal::lebihBesar($saldo, Desimal::nol()) ? $saldo : Desimal::nol(),
            ];
        }

        // Hasil tahun = kredit nominal − debit nominal.
        $hasilTahun = Desimal::kurang(Desimal::nol(), $totalSaldo);
        $hasilTahunAbs = Desimal::lebihKecil($hasilTahun, Desimal::nol())
            ? Desimal::kurang(Desimal::nol(), $hasilTahun)
            : $hasilTahun;

        // ── Mutasi setelah tanggal penutupan ─────────────────────────────
        $jurnalSetelah = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereBetween('tanggal', [$tanggal->copy()->addDay()->toDateString(), $akhir->toDateString()])
            ->count();

        if ($jurnalSetelah > 0) {
            $blocker[] = 'Masih ada '.$jurnalSetelah.' jurnal setelah tanggal penutupan di dalam periode tahun buku. Tutup periode yang tersisa lebih dulu.';
        }

        // ── Jurnal tidak seimbang di dalam periode ──────────────────────
        $tidakSeimbang = $this->jurnalTidakSeimbang((string) $lembagaId, $awal, $akhir);

        if ($tidakSeimbang > 0) {
            $blocker[] = 'Ada '.$tidakSeimbang.' jurnal yang tidak seimbang di dalam periode tahun buku.';
        }

        // ── Pemetaan akun modal ──────────────────────────────────────────
        $pemetaan = [];
        $barisJurnal = [];

        if (Desimal::samaDengan($hasilTahunAbs, Desimal::nol())) {
            // Tidak ada hasil: tidak butuh pemetaan dan tidak boleh ada
            // jurnal isi nol.
            if (! $lewatiPemetaan && ! empty($params['pemetaan_ekuitas'])) {
                $peringatan[] = 'Pemetaan ekuitas diabaikan karena periode ini tidak memiliki saldo akun nominal.';
            }
        } else {
            $pemetaan = $this->validasiPemetaan($params['pemetaan_ekuitas'] ?? null, (string) $lembagaId, $hasilTahunAbs, $blocker, $peringatan);

            if ($pemetaan !== []) {
                // Akun ekuitas tujuan tidak boleh sudah memuat hasil tahun
                // buku ini — menutupnya lagi akan menghitung laba berjalan
                // dua kali (satu di akun nominal, satu di akun modal).
                $this->cekGandaAkunTujuan($pemetaan, (string) $lembagaId, $hasilTahun, $awal, $akhir, $blocker, $peringatan);

                $sisiEkuitas = Desimal::lebihKecil($hasilTahun, Desimal::nol()) ? 'debit' : 'kredit';

                foreach ($pemetaan as $coaId => $nilai) {
                    $barisJurnal[] = [
                        'coa_id' => $coaId,
                        'debit' => $sisiEkuitas === 'debit' ? (float) $nilai : 0.0,
                        'kredit' => $sisiEkuitas === 'kredit' ? (float) $nilai : 0.0,
                        'keterangan' => 'Pemindahan hasil tahun buku ke modal',
                    ];
                }
            }
        }

        // Baris penutup akun nominal.
        foreach ($barisNominal as $baris) {
            $barisJurnal[] = [
                'coa_id' => $baris['coa_id'],
                'debit' => (float) $baris['debit'],
                'kredit' => (float) $baris['kredit'],
                'keterangan' => 'Penutupan akun '.$baris['kode'],
            ];
        }

        // ── Kesiapan periode ─────────────────────────────────────────────
        $bulanTertutup = $this->bulanHarusTertutup($awal, $tanggal);

        if ($bulanTertutup !== []) {
            $peta = $this->periodeTutup->petaBulanTertutup(array_keys($bulanTertutup), $lembagaId);

            foreach ($bulanTertutup as $tahunBulan => $bulan) {
                $sudah = (bool) (($peta[$tahunBulan][$bulan] ?? false));

                if (! $sudah) {
                    $blocker[] = 'Bulan '.$bulan.'/'.$tahunBulan.' belum ditutup. Tutup buku bulanan sebelum menutup tahun buku.';
                }
            }
        }

        $bulanPenutup = $tanggal->month;
        $petaPenutup = $this->periodeTutup->petaBulanTertutup([$tanggal->year], $lembagaId);

        if ((bool) (($petaPenutup[$tanggal->year][$bulanPenutup] ?? false))) {
            $blocker[] = 'Bulan penutup '.$bulanPenutup.'/'.$tanggal->year.' sudah tertutup.';
        }

        $bolehPosting = $blocker === []
            && ! Desimal::samaDengan($hasilTahunAbs, Desimal::nol())
            && count($barisJurnal) >= 2;

        return $this->hasilAnalisis(
            $blocker,
            $peringatan,
            $tahun,
            $awal,
            $akhir,
            $tanggal,
            $barisJurnal,
            $barisNominal,
            $hasilTahun,
            $pemetaan,
            $bolehPosting
        );
    }

    /**
     * @param  array<int, string>  $blocker
     * @param  array<int, string>  $peringatan
     * @param  array<int, array<string, mixed>>  $barisNominal
     * @param  array<string, string>  $pemetaan
     * @return array<string, mixed>
     */
    private function hasilAnalisis(
        array $blocker,
        array $peringatan,
        int $tahun,
        ?Carbon $awal,
        ?Carbon $akhir,
        ?Carbon $tanggal,
        array $barisJurnal = [],
        array $barisNominal = [],
        ?string $hasilTahun = null,
        array $pemetaan = [],
        bool $bolehPosting = false,
    ): array {
        return [
            // `siap` = penutupan boleh dijalankan (periode bisa dikunci).
            // `boleh_posting_jurnal` =closing menghasilkan jurnal penutup.
            // Tahun tanpa hasil tetap `siap`: periodenya dikunci tanpa
            // jurnal isi nol.
            'siap' => $blocker === [],
            'boleh_posting_jurnal' => $bolehPosting,
            'tahun' => $tahun,
            'periode_awal' => $awal?->toDateString(),
            'periode_akhir' => $akhir?->toDateString(),
            'tanggal' => $tanggal?->toDateString(),
            'hasil_tahun' => [
                'akun' => array_map(fn (array $b) => [
                    'kode' => $b['kode'],
                    'nama' => $b['nama'],
                    'saldo' => $b['saldo'],
                    'debit_penutup' => $b['debit'],
                    'kredit_penutup' => $b['kredit'],
                ], $barisNominal),
                'total_akun_nominal' => count($barisNominal),
                'laba_rugi_tahun' => $hasilTahun,
            ],
            'pemetaan_ekuitas' => $pemetaan,
            'baris_jurnal' => $barisJurnal,
            'blocker' => $blocker,
            'peringatan' => $peringatan,
        ];
    }

    /**
     * Validasi pemetaan akun modal yang diberikan pemanggil.
     *
     * @param  array<int, string>  $blocker
     * @param  array<int, string>  $peringatan
     * @return array<string, string>
     */
    private function validasiPemetaan(mixed $pemetaan, string $lembagaId, string $hasilTahunAbs, array &$blocker, array &$peringatan): array
    {
        if (! is_array($pemetaan) || $pemetaan === []) {
            $blocker[] = 'Pemetaan akun ekuitas wajib diberikan. Aplikasi tidak punya pemetaan bawaan — akun kandidat di register belum menjadi keputusan.';

            return [];
        }

        $hasil = [];
        $total = Desimal::nol();

        foreach ($pemetaan as $coaId => $nilai) {
            $coa = Coa::withoutGlobalScope('lembaga')->find($coaId);

            if (! $coa instanceof Coa) {
                $blocker[] = 'Akun ekuitas '.$coaId.' tidak ditemukan.';

                continue;
            }

            if ((string) $coa->lembaga_id !== $lembagaId) {
                $blocker[] = 'Akun ekuitas '.$coa->kode.' bukan milik lembaga aktif.';

                continue;
            }

            if ($coa->jenis !== Coa::JENIS_MODAL) {
                $blocker[] = 'Akun '.$coa->kode.' bukan akun modal, sehingga tidak bisa menerima hasil tahun buku.';

                continue;
            }

            if ($coa->kelompok !== Coa::KELOMPOK_KREDIT) {
                $blocker[] = 'Akun '.$coa->kode.' bukan kredit-normal, sehingga tidak bisa menerima hasil tahun buku.';

                continue;
            }

            if (! $coa->is_aktif) {
                $blocker[] = 'Akun '.$coa->kode.' tidak aktif.';

                continue;
            }

            try {
                $nilaiDesimal = Desimal::dari((string) $nilai, 'nilai pemetaan ekuitas '.$coa->kode);
            } catch (\InvalidArgumentException $e) {
                $blocker[] = 'Nilai pemetaan ekuitas '.$coa->kode.' tidak valid.';

                continue;
            }

            if (Desimal::lebihKecil($nilaiDesimal, Desimal::nol())) {
                $blocker[] = 'Nilai pemetaan ekuitas '.$coa->kode.' tidak boleh negatif.';

                continue;
            }

            if (Desimal::samaDengan($nilaiDesimal, Desimal::nol())) {
                continue;
            }

            $hasil[(string) $coa->id] = $nilaiDesimal;
            $total = Desimal::tambah($total, $nilaiDesimal);
        }

        if ($hasil !== [] && ! Desimal::samaDengan($total, $hasilTahunAbs)) {
            $blocker[] = 'Total pemetaan ekuitas ('.$total.') harus sama dengan besar hasil tahun buku ('.$hasilTahunAbs.').';
        }

        return $hasil;
    }

    /**
     * Tolak pemetaan ekuitas yang akan menghitung laba berjalan dua kali.
     *
     * Hasil tahun buku dihitung dari akun nominal. Kalau akun modal tujuan
     * **sudah** memuat hasil tahun itu — misalnyaClosing manual sudah
     * memindahkan laba ke akun "Laba Tahun Berjalan" — maka menutup lagi
     * akan menghitung laba yang sama dua kali: satu di akun nominal, satu
     * di akun modal.
     *
     * Bukti yang dipakai adalah mutasi akun tujuan di dalam periode, bukan
     * namanya: nama akun bukan bukti, dan kode akun pun bukan bukti.
     *
     * @param  array<string, mixed>  $pemetaan
     */
    private function cekGandaAkunTujuan(
        array $pemetaan,
        string $lembagaId,
        string $hasilTahun,
        Carbon $awal,
        Carbon $akhir,
        array &$blocker,
        array &$peringatan,
    ): void {
        foreach (array_keys($pemetaan) as $coaId) {
            $mutasi = $this->mutasiAkun($lembagaId, (string) $coaId, $awal, $akhir);

            if (Desimal::samaDengan($mutasi, Desimal::nol())) {
                continue;
            }

            $coa = Coa::withoutGlobalScope('lembaga')->find($coaId);
            $kode = $coa?->kode ?? $coaId;

            if (Desimal::samaDengan($mutasi, $hasilTahun)) {
                $blocker[] = 'Akun ekuitas '.$kode.' sudah memuat hasil tahun buku ini (mutasi '
                    .$mutasi.'), sehingga menutupnya lagi akan menghitung laba berjalan dua kali.';

                continue;
            }

            $peringatan[] = 'Akun ekuitas '.$kode.' sudah punya mutasi '.$mutasi.' di dalam periode '
                .'tahun buku. Periksa pemetaannya agar hasil tahun tidak dihitung dua kali.';
        }
    }

    /**
     * Mutasi satu akun di dalam periode (kredit − debit), tanpa jurnal
     * penutup tahunan — supaya hasil tahun ini belum ikut terhitung.
     */
    private function mutasiAkun(string $lembagaId, string $coaId, Carbon $awal, Carbon $akhir): string
    {
        $row = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.lembaga_id', $lembagaId)
            ->where('jurnal_umum_detail.coa_id', $coaId)
            ->whereBetween('jurnal_umum.tanggal', [$awal->toDateString(), $akhir->toDateString()])
            ->where(function ($q) {
                $q->whereNull('jurnal_umum.ref_type')
                    ->orWhere('jurnal_umum.ref_type', '!=', self::REF_JURNAL_PENUTUP);
            })
            ->selectRaw('SUM(jurnal_umum_detail.debit) as debit, SUM(jurnal_umum_detail.kredit) as kredit')
            ->first();

        if ($row === null) {
            return Desimal::nol();
        }

        $debit = Desimal::dari((string) ($row->debit ?? 0), 'debit agregat akun');
        $kredit = Desimal::dari((string) ($row->kredit ?? 0), 'kredit agregat akun');

        return Desimal::kurang($kredit, $debit);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Saldo akun nominal dalam satu periode, TANPA jurnal penutup
     * sebelumnya.
     *
     * @return array<int, array<string, mixed>>
     */
    private function saldoNominal(string $lembagaId, Carbon $awal, Carbon $akhir): array
    {
        $rows = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.lembaga_id', $lembagaId)
            ->whereBetween('jurnal_umum.tanggal', [$awal->toDateString(), $akhir->toDateString()])
            ->where(function ($q) {
                $q->whereNull('jurnal_umum.ref_type')
                    ->orWhere('jurnal_umum.ref_type', '!=', self::REF_JURNAL_PENUTUP);
            })
            ->groupBy('jurnal_umum_detail.coa_id')
            ->selectRaw('jurnal_umum_detail.coa_id as coa_id, SUM(jurnal_umum_detail.debit) as debit, SUM(jurnal_umum_detail.kredit) as kredit')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $coas = Coa::withoutGlobalScope('lembaga')
            ->whereIn('id', $rows->pluck('coa_id')->all())
            ->get()
            ->keyBy('id');

        $hasil = [];

        foreach ($rows as $row) {
            $coa = $coas->get($row->coa_id);

            if (! $coa instanceof Coa) {
                continue;
            }

            if (! in_array($coa->jenis, [
                Coa::JENIS_PENDAPATAN,
                Coa::JENIS_PENDAPATAN_LAIN,
                Coa::JENIS_BEBAN,
                Coa::JENIS_BEBAN_LAIN,
            ], true)) {
                continue;
            }

            $debit = Desimal::dari((string) $row->debit, 'debit agregat');
            $kredit = Desimal::dari((string) $row->kredit, 'kredit agregat');

            $hasil[] = [
                'coa_id' => (string) $coa->id,
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                // Saldo bertanda: debit positif, kredit negatif.
                'saldo' => Desimal::kurang($debit, $kredit),
            ];
        }

        return $hasil;
    }

    /**
     * Berapa banyak jurnal tidak seimbang dalam periode.
     */
    private function jurnalTidakSeimbang(string $lembagaId, Carbon $awal, Carbon $akhir): int
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereBetween('tanggal', [$awal->toDateString(), $akhir->toDateString()])
            ->get()
            ->filter(fn (JurnalUmum $j) => ! $j->isBalanced())
            ->count();
    }

    /**
     * Bulan-bulan yang harus sudah tertutup sebelum bulan penutup.
     *
     * @return array<int, int> [tahun => bulan]
     */
    private function bulanHarusTertutup(Carbon $awal, Carbon $tanggal): array
    {
        $hasil = [];
        $periode = $awal->copy()->startOfMonth();

        while ($periode->lt($tanggal->copy()->startOfMonth())) {
            $hasil[$periode->year] = $periode->month;
            $periode->addMonth();
        }

        return $hasil;
    }

    private function parseTanggal(mixed $nilai): ?Carbon
    {
        if (! is_string($nilai) || trim($nilai) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($nilai))->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Identitas jurnal penutup: unik per lembaga dan per tahun buku.
     *
     * `ref_id` bertipe UUID dan unique index-nya bersifat global, jadi
     * UUID diturunkan secara deterministik dari (lembaga, tahun buku):
     * pemutaran ulang menghasilkan ref yang sama, dan lembaga lain tidak
     * mungkin bentrok.
     */
    public static function refId(string $lembagaId, int $tahun): string
    {
        return Uuid::uuid5(
            Uuid::NAMESPACE_URL,
            'erp-akreditasi|'.$lembagaId.'|penutupan_tahun|'.$tahun
        )->toString();
    }

    private function cariJurnalPenutup(string $lembagaId, string $refId): ?JurnalUmum
    {
        return JurnalUmum::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('ref_type', self::REF_JURNAL_PENUTUP)
            ->where('ref_id', $refId)
            ->first();
    }

    /**
     * Apakah jurnal penutup yang ada identik dengan permintaan sekarang.
     *
     * Identitas jurnal: tanggal + himpunan baris detail. Keterangan bukan
     * bagian dari identitas.
     *
     * @param  array<string, mixed>  $analisis
     */
    private function isiSamaDenganPermintaan(JurnalUmum $jurnal, array $analisis): bool
    {
        if (Carbon::parse($jurnal->tanggal)->toDateString() !== (string) ($analisis['tanggal'] ?? '')) {
            return false;
        }

        $lama = $jurnal->details
            ->map(fn ($d) => $this->barisSignature($d->coa_id, $d->debit, $d->kredit))
            ->sort()
            ->values()
            ->all();

        $baru = collect($analisis['baris_jurnal'] ?? [])
            ->map(fn (array $d) => $this->barisSignature($d['coa_id'], $d['debit'] ?? 0, $d['kredit'] ?? 0))
            ->sort()
            ->values()
            ->all();

        return $lama === $baru;
    }

    private function barisSignature(mixed $coaId, mixed $debit, mixed $kredit): string
    {
        return implode('|', [
            (string) $coaId,
            number_format((float) $debit, 2, '.', ''),
            number_format((float) $kredit, 2, '.', ''),
        ]);
    }
}
