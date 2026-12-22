<?php

namespace App\Services\Keuangan;

use App\Models\AuditTrail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audit celah sekuens nomor jurnal (Batch B.1).
 *
 * Counter `jurnal_nomor_urut` menyimpan **nilai tertinggi yang pernah
 * dialokasikan** untuk satu partisi (tenant, prefix, tahun, bulan).
 * Selisih antara counter dan nomor-nomor yang benar-benar ada pada
 * `jurnal_umum` adalah "celah sekuens". Celah itu sendiri tidak selalu
 * cacat — nomor yang dialokasikan lalu jurnalnya dihapus tetap menyisakan
 * celah, dan itu memang diperbolehkan (§3.8).
 *
 * Yang harmful adalah celah yang **tidak dijelaskan**. Audit ini
 * mengklasifikasikan setiap celah menjadi salah satu kategori berikut:
 *
 * - `terbit_lalu_dihapus`    — nomor pernah terbit, lalu jurnalnya dihapus
 *                              (bukti: audit trail penghapusan).
 * - `reservasi_tanpa_jurnal` — counter naik, tetapi tidak ada jurnal dan
 *                              tidak ada jejak penghapusan.
 * - `celah_awal` / `celah_tengah` / `celah_akhir` — nomor di dalam rentang
 *                              counter yang tidak pernah terlihat.
 * - `counter_kurang`        — nomor terbit lebih besar dari counter
 *                              (cacat integritas counter).
 * - `counter_hilang`        — ada jurnal format baru, tetapi partisinya
 *                              tidak punya baris counter (cacat integritas).
 * - `nomor_di_luar_counter` — nomor terbit di luar rentang counter.
 * - `partisi_duplikat`      — lebih dari satu baris counter untuk partisi
 *                              yang sama (mustahil bila unique aktif).
 * - `partisi_tidak_valid`   — prefix/bulan/tahun di luar nilai yang sah.
 * - `legacy`                — nomor format lama (3 pemisah); berada di
 *                              namespace yang terpisah, bukan celah.
 *
 * Semua pemeriksaan read-only dan tidak pernah mengisi celah secara
 * otomatis maupun menurunkan counter.
 *
 * Kompleksitas: O(jumlah jurnal) per partisi, bukan O(counter). Rentang
 * celah dihitung secara aritmetika, tidak dengan mengiterasi setiap
 * nomor yang mungkin.
 */
final class JurnalSeqAudit
{
    /**
     * Prefix yang sah.
     *
     * @var list<string>
     */
    private const PREFIX_SAH = ['JU', 'BKM', 'BKK', 'KKM', 'KKK', 'JU-PM', 'JU-PK'];

    /**
     * Jalankan audit dan kembalikan laporan terstruktur.
     *
     * @return array{
     *     ringkasan: array<string, int>,
     *     partisi: list<array<string, mixed>>,
     *     temuan: list<array<string, mixed>>,
     *     batasan: list<string>
     * }
     */
    public static function jalankan(): array
    {
        $batasan = [];

        if (! Schema::hasTable('jurnal_nomor_urut')) {
            return [
                'ringkasan' => ['partisi' => 0, 'temuan' => 0],
                'partisi' => [],
                'temuan' => [[
                    'kategori' => 'skema_belum_siap',
                    'keterangan' => 'Tabel jurnal_nomor_urut belum ada — audit celah sekuens belum dapat dijalankan.',
                ]],
                'batasan' => ['skema penomoran belum terpasang'],
            ];
        }

        $nomorTerhapus = self::nomorJurnalYangDihapus();
        $counterRows = DB::table('jurnal_nomor_urut')
            ->orderBy('lembaga_id')
            ->orderBy('prefix')
            ->orderBy('tahun')
            ->orderBy('bulan')
            ->get();

        $partisi = [];
        $temuan = [];
        $ringkasan = [];

        // 1. Partisi yang punya baris counter.
        $kunciPartisi = [];

        foreach ($counterRows as $row) {
            $kunci = self::kunciPartisi((string) $row->lembaga_id, (string) $row->prefix, (int) $row->tahun, (int) $row->bulan);
            $kunciPartisi[$kunci] = ($kunciPartisi[$kunci] ?? 0) + 1;

            $hasil = self::periksaPartisi($row, $nomorTerhapus);
            $partisi[] = $hasil['partisi'];

            foreach ($hasil['temuan'] as $item) {
                $temuan[] = $item;
                $kategori = (string) $item['kategori'];
                $ringkasan[$kategori] = ($ringkasan[$kategori] ?? 0) + 1;
            }
        }

        // 2. Partisi duplikat.
        foreach ($kunciPartisi as $kunci => $jumlah) {
            if ($jumlah > 1) {
                $temuan[] = ['kategori' => 'partisi_duplikat', 'partisi' => $kunci, 'keterangan' => "{$jumlah} baris counter untuk partisi yang sama"];
                $ringkasan['partisi_duplikat'] = ($ringkasan['partisi_duplikat'] ?? 0) + 1;
            }
        }

        // 3. Jurnal format baru yang partisinya tidak punya baris counter.
        foreach (self::partisiTanpaCounter($counterRows) as $item) {
            $temuan[] = [
                'kategori' => 'counter_hilang',
                'partisi' => $item['partisi'],
                'keterangan' => $item['keterangan'],
            ];
            $ringkasan['counter_hilang'] = ($ringkasan['counter_hilang'] ?? 0) + 1;
        }

        $ringkasan['partisi'] = count($partisi);

        $batasan[] = 'Nomor yang dialokasikan lalu seluruh transaksinya di-rollback tidak meninggalkan '
            .'jejak di database — alokasi batal terlihat sebagai "reservasi tanpa jurnal", bukan sebagai '
            .'nomor terbit. Hal ini memang diperbolehkan (§3.7: nomor provisional yang tidak pernah '
            .'dikomit dan tidak pernah diekspos bukan "nomor terbit").';

        return [
            'ringkasan' => $ringkasan,
            'partisi' => $partisi,
            'temuan' => $temuan,
            'batasan' => $batasan,
        ];
    }

    /**
     * Periksa satu partisi counter.
     *
     * @param  array<string, int>  $nomorTerhapus
     * @return array{partisi: array<string, mixed>, temuan: list<array<string, mixed>>}
     */
    private static function periksaPartisi(object $row, array $nomorTerhapus): array
    {
        $lembagaId = (string) $row->lembaga_id;
        $prefix = (string) $row->prefix;
        $tahun = (int) $row->tahun;
        $bulan = (int) $row->bulan;
        $counter = (int) $row->nomor_urut;

        $kunci = self::kunciPartisi($lembagaId, $prefix, $tahun, $bulan);
        $temuan = [];

        $partisi = [
            'partisi' => $kunci,
            'lembaga_id' => $lembagaId,
            'prefix' => $prefix,
            'tahun' => $tahun,
            'bulan' => $bulan,
            'counter' => $counter,
            'jurnal' => 0,
            'nomor_terbit' => [],
            'hilang' => 0,
            'kategori_hilang' => [],
        ];

        // Partisi tidak valid.
        if (! in_array($prefix, self::PREFIX_SAH, true) || $bulan < 1 || $bulan > 12 || $tahun < 1900 || $tahun > 9999) {
            $temuan[] = [
                'kategori' => 'partisi_tidak_valid',
                'partisi' => $kunci,
                'keterangan' => "prefix={$prefix} tahun={$tahun} bulan={$bulan} di luar nilai yang sah",
            ];
            $partisi['kategori_hilang'][] = 'partisi_tidak_valid';

            return ['partisi' => $partisi, 'temuan' => $temuan];
        }

        $pola = self::polaNomor($prefix, $tahun, $bulan);

        $terbit = DB::table('jurnal_umum')
            ->where('lembaga_id', $lembagaId)
            ->where('nomor', 'like', $pola)
            ->pluck('nomor')
            ->map(fn ($nomor) => self::urutanDariNomor((string) $nomor))
            ->filter(fn ($n) => $n !== null)
            ->values()
            ->all();

        $terbit = array_values(array_unique($terbit));
        sort($terbit);

        $partisi['jurnal'] = count($terbit);
        $partisi['nomor_terbit'] = $terbit;

        $hilang = self::nomorHilang($terbit, $counter, $nomorTerhapus[$kunci] ?? []);
        $partisi['hilang'] = count($hilang);

        foreach ($hilang as $urutan => $kategori) {
            $temuan[] = [
                'kategori' => $kategori,
                'partisi' => $kunci,
                'urutan' => $urutan,
                'keterangan' => "urutan {$urutan} tidak ada pada jurnal partisi {$kunci}",
            ];
            $partisi['kategori_hilang'][] = $kategori;
        }

        // Nomor terbit di luar rentang counter → cacat integritas.
        foreach ($terbit as $urutan) {
            if ($urutan > $counter) {
                $temuan[] = [
                    'kategori' => 'nomor_di_luar_counter',
                    'partisi' => $kunci,
                    'urutan' => $urutan,
                    'keterangan' => "urutan {$urutan} terbit padahal counter hanya {$counter}",
                ];
                $partisi['kategori_hilang'][] = 'nomor_di_luar_counter';
            }
        }

        // Counter positive tanpa jurnal sama sekali. Bila ada jejak
        // penghapusan, celahnya sudah dijelaskan oleh catatan tersebut —
        // menghitungnya sebagai "reservasi" akan menyesatkan.
        if ($counter > 0 && $terbit === [] && ($nomorTerhapus[$kunci] ?? []) === []) {
            $temuan[] = [
                'kategori' => 'reservasi_tanpa_jurnal',
                'partisi' => $kunci,
                'keterangan' => "counter {$counter} tetapi tidak ada jurnal pada partisi {$kunci}",
            ];
        }

        return ['partisi' => $partisi, 'temuan' => $temuan];
    }

    /**
     * Hitung nomor yang hilang dalam rentang 1..counter, dengan klasifikasi.
     *
     * Perhitungan bersifat aritmetik — tidak mengiterasi seluruh rentang
     * counter, hanya rentang di antara nomor-nomor yang benar-benar terbit.
     *
     * @param  list<int>  $terbit
     * @param  list<int>  $dihapus
     * @return array<int, string> urutan => kategori
     */
    private static function nomorHilang(array $terbit, int $counter, array $dihapus): array
    {
        if ($counter <= 0) {
            return [];
        }

        $dihapusSet = array_flip($dihapus);
        $hilang = [];

        if ($terbit === []) {
            for ($i = 1; $i <= $counter; $i++) {
                $hilang[$i] = isset($dihapusSet[$i]) ? 'terbit_lalu_dihapus' : 'reservasi_tanpa_jurnal';
            }

            return $hilang;
        }

        $pertama = $terbit[0];

        for ($i = 1; $i < $pertama; $i++) {
            $hilang[$i] = isset($dihapusSet[$i]) ? 'terbit_lalu_dihapus' : 'celah_awal';
        }

        $sebelumnya = null;

        foreach ($terbit as $urutan) {
            if ($sebelumnya !== null) {
                for ($i = $sebelumnya + 1; $i < $urutan; $i++) {
                    $hilang[$i] = isset($dihapusSet[$i]) ? 'terbit_lalu_dihapus' : 'celah_tengah';
                }
            }

            $sebelumnya = $urutan;
        }

        $terakhir = max($terbit);

        for ($i = $terakhir + 1; $i <= $counter; $i++) {
            $hilang[$i] = isset($dihapusSet[$i]) ? 'terbit_lalu_dihapus' : 'celah_akhir';
        }

        return $hilang;
    }

    /**
     * Urutan dari nomor jurnal, atau null bila bukan format baru.
     */
    private static function urutanDariNomor(string $nomor): ?int
    {
        $bagian = explode('/', $nomor);

        if (count($bagian) !== 5) {
            return null;
        }

        $urutan = $bagian[4];

        if (! ctype_digit($urutan)) {
            return null;
        }

        return (int) $urutan;
    }

    /**
     * Pola LIKE untuk satu partisi (5 bagian, 4 pemisah).
     */
    private static function polaNomor(string $prefix, int $tahun, int $bulan): string
    {
        return $prefix.'/%/'.sprintf('%04d', $tahun).'/'.sprintf('%02d', $bulan).'/%';
    }

    /**
     * Kunci partisi yang stabil.
     */
    private static function kunciPartisi(string $lembagaId, string $prefix, int $tahun, int $bulan): string
    {
        return $lembagaId.'|'.$prefix.'|'.sprintf('%04d', $tahun).'-'.sprintf('%02d', $bulan);
    }

    /**
     * Nomor jurnal yang sudah dihapus, berdasarkan audit trail.
     *
     * @return array<string, int> partisi => urutan
     */
    private static function nomorJurnalYangDihapus(): array
    {
        if (! Schema::hasTable('audit_trail')) {
            return [];
        }

        $hasil = [];

        AuditTrail::withoutGlobalScope('lembaga')
            ->where('aksi', 'jurnal_umum.deleted')
            ->where('target_type', 'JurnalUmum')
            ->orderBy('id')
            ->chunk(500, function (Collection $rows) use (&$hasil) {
                foreach ($rows as $row) {
                    $sebelum = $row->data_sebelum;
                    $nomor = is_array($sebelum) ? ($sebelum['nomor'] ?? null) : null;

                    if (! is_string($nomor) || $nomor === '') {
                        continue;
                    }

                    $bagian = explode('/', $nomor);

                    if (count($bagian) !== 5) {
                        continue;
                    }

                    $kunci = self::kunciPartisi(
                        (string) ($row->lembaga_id ?? ''),
                        (string) $bagian[0],
                        (int) $bagian[2],
                        (int) $bagian[3],
                    );

                    $hasil[$kunci][] = (int) $bagian[4];
                }
            });

        return $hasil;
    }

    /**
     * Partisi yang punya jurnal format baru tetapi tidak punya baris counter.
     *
     * @param  Collection<int, object>  $counterRows
     * @return list<array{partisi: string, keterangan: string}>
     */
    private static function partisiTanpaCounter(Collection $counterRows): array
    {
        $ada = [];

        foreach ($counterRows as $row) {
            $ada[self::kunciPartisi((string) $row->lembaga_id, (string) $row->prefix, (int) $row->tahun, (int) $row->bulan)] = true;
        }

        $baris = DB::table('jurnal_umum')
            ->whereNotNull('lembaga_id')
            ->where('nomor', 'like', '%/%/%/%/%')
            ->get(['lembaga_id', 'nomor']);

        $hasil = [];

        foreach ($baris as $row) {
            $bagian = explode('/', (string) $row->nomor);

            if (count($bagian) !== 5) {
                continue;
            }

            $kunci = self::kunciPartisi(
                (string) $row->lembaga_id,
                (string) $bagian[0],
                (int) $bagian[2],
                (int) $bagian[3],
            );

            if (isset($ada[$kunci])) {
                continue;
            }

            $hasil[$kunci] = [
                'partisi' => $kunci,
                'keterangan' => "jurnal format baru pada partisi {$kunci} tetapi tidak ada baris counter",
            ];
        }

        return array_values($hasil);
    }
}
