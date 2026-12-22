<?php

namespace App\Services\Keuangan;

use App\Exceptions\PeriodeNonaktifException;
use App\Models\JurnalUmum;
use App\Models\PeriodeAkuntansi;
use App\Models\PeriodeTutup;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * PeriodeAkuntansiService — master periode akuntansi per lembaga.
 *
 * Master ini mendaftarkan periode-periode buku yang dikenali sistem:
 * tahun, bulan, rentang tanggal, dan apakah periode itu aktif untuk
 * pencatatan.
 *
 * Batas tanggung jawabnya sengaja sempit supaya tidak menggeser sumber
 * kebenaran akuntansi:
 *   - "Apakah periode ini sudah ditutup/final?" tetap dijawab oleh
 *     `PeriodeTutup` (dibekukan angka, ada jejak audit reopen).
 *   - Master ini hanya menjawab "periode ini terdaftar atau tidak, dan
 *     boleh dipakai untuk pencatatan atau tidak".
 *
 * Periode yang tidak terdaftar di master **tidak** diblokir (fail-open),
 * sehingga periode lama yang belum dimasterkan tetap bisa dipakai.
 * Yang ditolak hanya periode yang terdaftar dan berstatus nonaktif.
 */
class PeriodeAkuntansiService
{
    /** Nama bulan — dipakai untuk label dan pesan. */
    public const NAMA_BULAN = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
    ];

    /**
     * Daftar periode satu tahun untuk satu lembaga.
     *
     * Setiap bulan selalu dikembalikan, walau belum terdaftar di master,
     * supaya pengguna bisa melihat periode mana saja yang belum
     * dimasterkan.
     *
     * @return array<string, mixed>
     */
    public function daftar(string $lembagaId, int $tahun): array
    {
        $master = PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tahun)
            ->get()
            ->keyBy('bulan');

        $tertutup = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tahun)
            ->get()
            ->keyBy('bulan');

        $bulan = [];

        for ($i = 1; $i <= 12; $i++) {
            $rec = $master->get($i);
            $lock = $tertutup->get($i);

            $bulan[] = [
                'bulan' => $i,
                'nama_bulan' => self::NAMA_BULAN[$i],
                'label' => self::NAMA_BULAN[$i].' '.$tahun,
                'terdaftar' => $rec !== null,
                'id' => $rec?->id,
                'status' => $rec?->status ?? PeriodeAkuntansi::STATUS_TERDAFTAR,
                'tanggal_mulai' => $rec?->tanggal_mulai?->toDateString()
                    ?? Carbon::create($tahun, $i, 1)->startOfMonth()->toDateString(),
                'tanggal_selesai' => $rec?->tanggal_selesai?->toDateString()
                    ?? Carbon::create($tahun, $i, 1)->endOfMonth()->toDateString(),
                'catatan' => $rec?->catatan,
                'dibuat_oleh' => $rec?->dibuatOleh?->nama,
                'tertutup' => (bool) $lock?->isTertutup(),
                'ditutup_pada' => $lock?->ditutup_pada?->toDateTimeString(),
                'jumlah_jurnal' => $this->jumlahJurnal($lembagaId, $tahun, $i),
            ];
        }

        return [
            'lembaga_id' => $lembagaId,
            'tahun' => $tahun,
            'bulan' => $bulan,
            'tahun_terdaftar' => $this->tahunTerdaftar($lembagaId),
            'ringkasan' => [
                'terdaftar' => count(array_filter($bulan, fn ($b) => $b['terdaftar'])),
                'belum_terdaftar' => count(array_filter($bulan, fn ($b) => ! $b['terdaftar'])),
                'nonaktif' => count(array_filter($bulan, fn ($b) => $b['terdaftar'] && $b['status'] === PeriodeAkuntansi::STATUS_NONAKTIF)),
                'tertutup' => count(array_filter($bulan, fn ($b) => $b['tertutup'])),
            ],
        ];
    }

    /**
     * Tahun yang sudah punya baris master untuk satu lembaga.
     *
     * Dipakai frontend supaya tahun yang sudah terdaftar tetap bisa dipilih
     * walau sudah keluar dari rentang tahun default yang ditampilkan.
     *
     * @return array<int, int>
     */
    public function tahunTerdaftar(string $lembagaId): array
    {
        return PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->distinct()
            ->orderBy('tahun')
            ->pluck('tahun')
            ->map(fn ($t) => (int) $t)
            ->all();
    }

    /**
     * Daftarkan satu periode.
     *
     * Satu periode = satu bulan pada satu lembaga, jadi pendaftaran ulang
     * untuk bulan yang sama memperbarui baris yang ada, bukan
     * menggandakan.
     *
     * @param  array<string, mixed>  $data
     */
    public function simpan(string $lembagaId, array $data, ?string $userId = null): PeriodeAkuntansi
    {
        $tahun = (int) $data['tahun'];
        $bulan = (int) $data['bulan'];

        $rec = PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->first();

        if (! $rec) {
            $rec = new PeriodeAkuntansi([
                'lembaga_id' => $lembagaId,
                'tahun' => $tahun,
                'bulan' => $bulan,
            ]);
        }

        $rec->fill([
            'tanggal_mulai' => $data['tanggal_mulai'] ?? Carbon::create($tahun, $bulan, 1)->startOfMonth()->toDateString(),
            'tanggal_selesai' => $data['tanggal_selesai'] ?? Carbon::create($tahun, $bulan, 1)->endOfMonth()->toDateString(),
            'status' => $data['status'] ?? PeriodeAkuntansi::STATUS_TERDAFTAR,
            'catatan' => $data['catatan'] ?? null,
        ]);

        if (! $rec->dibuat_oleh) {
            $rec->dibuat_oleh = $userId;
        }

        $rec->save();

        return $rec;
    }

    /**
     * Daftarkan seluruh periode dalam satu rentang bulan.
     *
     * Idempoten: bulan yang sudah terdaftar tidak ditimpa, kecuali
     * `$perbarui` aktif.
     *
     * @return array<int, PeriodeAkuntansi>
     */
    public function daftarPeriode(string $lembagaId, int $tahun, int $bulanAwal, int $bulanAkhir, ?string $userId = null, bool $perbarui = false): array
    {
        $ada = PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tahun)
            ->pluck('bulan')
            ->all();

        $hasil = [];

        for ($bulan = $bulanAwal; $bulan <= $bulanAkhir; $bulan++) {
            if (! $perbarui && in_array($bulan, $ada, true)) {
                continue;
            }

            $hasil[] = $this->simpan($lembagaId, [
                'tahun' => $tahun,
                'bulan' => $bulan,
            ], $userId);
        }

        return $hasil;
    }

    /**
     * Hapus satu baris master.
     *
     * Periode yang sudah ditutup tidak boleh dihapus dari master: angka
     * periode itu sudah final dan jejak auditnya harus tetap utuh.
     */
    public function hapus(string $lembagaId, PeriodeAkuntansi $rec): void
    {
        $tertutup = PeriodeTutup::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $rec->tahun)
            ->where('bulan', $rec->bulan)
            ->where('status', PeriodeTutup::STATUS_TERTUTUP)
            ->exists();

        if ($tertutup) {
            throw new PeriodeNonaktifException(
                'Periode '.$rec->tahun.'-'.$rec->bulan.' sudah ditutup dan tidak bisa dihapus dari master.',
                $rec->tahun,
                $rec->bulan,
            );
        }

        PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('id', $rec->id)
            ->delete();
    }

    /**
     * Apakah periode ini terdaftar dan dinonaktifkan?
     *
     * Periode yang tidak terdaftar tidak memblokir apa pun (fail-open).
     */
    public function isNonaktif(?string $lembagaId, int $tahun, int $bulan): bool
    {
        if (! $lembagaId) {
            return false;
        }

        return PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->where('status', PeriodeAkuntansi::STATUS_NONAKTIF)
            ->exists();
    }

    /**
     * Lempar exception bila periode terdaftar tapi dinonaktifkan.
     */
    public function assertAktif(?string $lembagaId, int $tahun, int $bulan): void
    {
        if ($this->isNonaktif($lembagaId, $tahun, $bulan)) {
            throw new PeriodeNonaktifException(
                'Periode '.self::NAMA_BULAN[$bulan].' '.$tahun.' berstatus nonaktif dan tidak bisa dipakai untuk pencatatan.',
                $tahun,
                $bulan,
            );
        }
    }

    /**
     * Jumlah jurnal pada satu bulan.
     */
    private function jumlahJurnal(string $lembagaId, int $tahun, int $bulan): int
    {
        return JurnalUmum::query()
            ->where('lembaga_id', $lembagaId)
            ->whereBetween('tanggal', [
                Carbon::create($tahun, $bulan, 1)->startOfMonth()->toDateString(),
                Carbon::create($tahun, $bulan, 1)->endOfMonth()->toDateString(),
            ])
            ->count();
    }

    /**
     * Filter periode aktif (terdaftar dan bukan nonaktif) untuk satu tahun.
     *
     * @return Collection<int, PeriodeAkuntansi>
     */
    public function periodeAktif(string $lembagaId, int $tahun): Collection
    {
        return PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->where('tahun', $tahun)
            ->where('status', PeriodeAkuntansi::STATUS_TERDAFTAR)
            ->get();
    }
}
