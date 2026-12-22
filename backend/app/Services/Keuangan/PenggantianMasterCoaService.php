<?php

namespace App\Services\Keuangan;

use App\Models\Coa;
use App\Models\Lembaga;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * PenggantianMasterCoaService — mengganti master akun lama dengan
 * **Daftar Kode Akun LMN** (`QA/Daftar-Kode-Akun.xlsx`).
 *
 * Urutan pekerjaan (satu transaksi per lembaga):
 *
 *   1. buat / perbarui 59 akun baru dengan id deterministik;
 *   2. alihkan `jurnal_umum_detail.coa_id` dari akun lama ke akun baru
 *      (pemetaan kontekstual: piutang & pendapatan survei per jenis faskes,
 *      utang honor per peran);
 *   3. arahkan ulang penunjuk akun milik lembaga (`default_bank_coa_id`,
 *      `customer_credit_liability_coa_id`);
 *   4. hapus akun lama yang sudah tidak dirujuk jurnal mana pun.
 *
 * Fail-closed: bila ada baris jurnal yang **tidak bisa** dipetakan ke akun
 * baru, penggantian untuk lemma itu dibatalkan — akun lama tidak dihapus
 * dan jurnal tidak menyentuh apa pun. Jurnal yang salah akun lebih berbahaya
 * daripada master lama yang masih ada.
 */
class PenggantianMasterCoaService
{
    public function __construct(
        private MasterAkuntansiService $master,
    ) {}

    /**
     * Rencana penggantian — tanpa mengubah apa pun.
     *
     * @return array<string, array<string, mixed>> keyed by lemma id
     */
    public function rencana(?array $lembagaIds = null): array
    {
        $lembagaIds = $lembagaIds ?: Lembaga::query()->orderBy('id')->pluck('id')->all();

        $hasil = [];

        foreach ($lembagaIds as $lembagaId) {
            $hasil[$lembagaId] = $this->rencanaLembaga((string) $lembagaId);
        }

        return $hasil;
    }

    /**
     * Jalankan penggantian untuk seluruh lemma (atau lemma tertentu).
     *
     * @return array<string, array<string, mixed>> keyed by lemma id
     */
    public function jalankan(?array $lembagaIds = null): array
    {
        $hasil = [];

        foreach ($this->rencana($lembagaIds) as $lembagaId => $rencana) {
            $hasil[$lembagaId] = DB::transaction(function () use ($lembagaId, $rencana) {
                return $this->jalankanLembaga((string) $lembagaId, $rencana);
            });
        }

        return $hasil;
    }

    /**
     * @return array<string, mixed>
     */
    private function rencanaLembaga(string $lembagaId): array
    {
        $kodeBaru = array_column(MasterCoaDaftar::akun(), 'kode');
        $peta = MasterCoaDaftar::petaLama();

        $akun = DB::table('coa')->where('lembaga_id', $lembagaId)->orderBy('kode')->get();

        $akunBaru = [];
        $akunLama = [];

        foreach ($akun as $row) {
            if (in_array($row->kode, $kodeBaru, true)) {
                $akunBaru[$row->kode] = $row;
            } else {
                $akunLama[$row->kode] = $row;
            }
        }

        // Akun lama yang belum dipetakan (kode di luar peta) tetap bisa
        // dihapus asal tidak dirujuk jurnal mana pun.
        $akunLamaTidakDipetakan = array_values(array_diff(array_keys($akunLama), array_keys($peta)));

        $detail = $this->detailJurnal($lembagaId, $akunLama);

        $remap = [];
        $belumTerpetakan = [];

        foreach ($detail as $baris) {
            $kodeBaruUntuk = $this->kodeBaruUntuk($baris, $peta);

            if ($kodeBaruUntuk === null) {
                $belumTerpetakan[] = $baris;

                continue;
            }

            $remap[] = $baris + ['kode_baru' => $kodeBaruUntuk];
        }

        return [
            'lembaga_id' => $lembagaId,
            'nama' => optional(Lembaga::query()->find($lembagaId))->nama,
            'jumlah_akun_lama' => count($akunLama),
            'jumlah_akun_baru' => count($kodeBaru),
            'akun_lama' => array_map(fn ($r) => ['kode' => $r->kode, 'nama' => $r->nama], array_values($akunLama)),
            'akun_lama_tidak_dipetakan' => $akunLamaTidakDipetakan,
            'baris_remap' => $remap,
            'baris_belum_terpetakan' => $belumTerpetakan,
            'referensi_lembaga' => $this->referensiLembaga($lembagaId, $akunLama, $peta),
            'akun_lama_dirujuk_jurnal' => array_values(array_unique(array_map(
                fn ($b) => $b['kode_lama'],
                array_merge($remap, $belumTerpetakan),
            ))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jalankanLembaga(string $lembagaId, array $rencana): array
    {
        if ($rencana['baris_belum_terpetakan'] !== []) {
            throw new \RuntimeException(sprintf(
                'Penggantian master COA untuk lemma %s dibatalkan: ada %d baris jurnal yang tidak bisa dipetakan ke akun baru.',
                $lembagaId,
                count($rencana['baris_belum_terpetakan']),
            ));
        }

        $kodeKeId = $this->simpanAkunBaru($lembagaId);

        $terpeta = 0;

        foreach ($rencana['baris_remap'] as $baris) {
            $coaIdBaru = $kodeKeId[$baris['kode_baru']] ?? null;

            if (! $coaIdBaru) {
                throw new \RuntimeException(sprintf(
                    'Penggantian master COA untuk lemma %s dibatalkan: akun baru %s tidak tersimpan.',
                    $lembagaId,
                    $baris['kode_baru'],
                ));
            }

            $affected = DB::table('jurnal_umum_detail')
                ->where('id', $baris['detail_id'])
                ->update(['coa_id' => $coaIdBaru]);

            $terpeta += $affected;
        }

        $repoint = $this->arahkanUlangPenunjuk($lembagaId, $rencana['referensi_lembaga'], $kodeKeId);

        $dihapus = $this->hapusAkunLama($lembagaId, $rencana);

        Log::info('akuntansi.master_coa_diganti', [
            'lembaga_id' => $lembagaId,
            'baris_remap' => $terpeta,
            'penunjuk_diarahkan' => count($repoint),
            'akun_lama_dihapus' => $dihapus,
        ]);

        return [
            'lembaga_id' => $lembagaId,
            'baris_remap' => $terpeta,
            'penunjuk_diarahkan' => $repoint,
            'akun_lama_dihapus' => $dihapus,
            'jumlah_akun_akhir' => DB::table('coa')->where('lembaga_id', $lembagaId)->count(),
        ];
    }

    /**
     * Simpan 59 akun baru — id deterministik agar replikasi ulang aman.
     *
     * @return array<string, string> kode → id akun
     */
    private function simpanAkunBaru(string $lembagaId): array
    {
        $kodeKeId = [];

        foreach (MasterCoaDaftar::akun() as $akun) {
            $id = $this->master->idDeterministik('coa', $lembagaId, $akun['kode']);

            $payload = [
                'kode' => $akun['kode'],
                'nama' => $akun['nama'],
                'jenis' => $akun['jenis'],
                'kelompok' => $akun['kelompok'],
                'kategori_id' => null,
                'is_aktif' => true,
                'urutan' => $akun['urutan'],
                'deskripsi' => null,
                'updated_at' => now(),
            ];

            $ada = DB::table('coa')->where('id', $id)->exists();

            if ($ada) {
                DB::table('coa')->where('id', $id)->update($payload);
            } else {
                DB::table('coa')->insert($payload + [
                    'id' => $id,
                    'lembaga_id' => $lembagaId,
                    'created_at' => now(),
                ]);
            }

            $kodeKeId[$akun['kode']] = $id;
        }

        return $kodeKeId;
    }

    /**
     * Arahkan ulang penunjuk akun milik lembaga.
     *
     * @param  array<int, array<string, mixed>>  $referensi
     * @param  array<string, string>  $kodeKeId
     * @return array<int, string>
     */
    private function arahkanUlangPenunjuk(string $lembagaId, array $referensi, array $kodeKeId): array
    {
        $hasil = [];

        foreach ($referensi as $r) {
            $idBaru = $kodeKeId[$r['kode_baru']] ?? null;

            if (! $idBaru) {
                continue;
            }

            DB::table('lembaga')->where('id', $lembagaId)->update([$r['kolom'] => $idBaru]);

            $hasil[] = $r['kolom'].' → '.$r['kode_baru'];
        }

        return $hasil;
    }

    /**
     * Hapus akun lama yang sudah tidak dirujuk jurnal mana pun.
     *
     * Akun yang masih ditunjuk `lembaga` (mis. akun kewajiban kredit
     * pelanggan) tidak ikut dihapus — kolom penunjuk itu ber-FK ke `coa`.
     */
    private function hapusAkunLama(string $lembagaId, array $rencana): int
    {
        $ids = DB::table('coa')
            ->where('lembaga_id', $lembagaId)
            ->whereNotIn('kode', array_column(MasterCoaDaftar::akun(), 'kode'))
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        $masihDirujuk = DB::table('jurnal_umum_detail')
            ->whereIn('coa_id', $ids->all())
            ->distinct()
            ->pluck('coa_id');

        $ditunjukLembaga = DB::table('lembaga')
            ->where('id', $lembagaId)
            ->first();

        if ($ditunjukLembaga) {
            foreach (['default_bank_coa_id', 'customer_credit_liability_coa_id'] as $kolom) {
                if (! property_exists($ditunjukLembaga, $kolom) || ! $ditunjukLembaga->{$kolom}) {
                    continue;
                }

                $masihDirujuk = $masihDirujuk->push($ditunjukLembaga->{$kolom});
            }
        }

        $bolehDihapus = $ids->diff($masihDirujuk->unique())->values();

        if ($bolehDihapus->isNotEmpty()) {
            DB::table('coa')->whereIn('id', $bolehDihapus->all())->delete();
        }

        return $bolehDihapus->count();
    }

    /**
     * Baris jurnal yang memakai akun lama.
     *
     * @param  array<string, mixed>  $akunLama
     * @return array<int, array<string, mixed>>
     */
    private function detailJurnal(string $lembagaId, array $akunLama): array
    {
        if ($akunLama === []) {
            return [];
        }

        $idKeKode = [];

        foreach ($akunLama as $row) {
            $idKeKode[$row->id] = $row->kode;
        }

        $baris = DB::table('jurnal_umum_detail as d')
            ->join('jurnal_umum as j', 'j.id', '=', 'd.jurnal_umum_id')
            ->whereIn('d.coa_id', array_keys($idKeKode))
            ->where('j.lembaga_id', $lembagaId)
            ->orderBy('j.tanggal')
            ->orderBy('j.nomor')
            ->orderBy('d.id')
            ->get([
                'd.id as detail_id',
                'd.jurnal_umum_id',
                'd.coa_id',
                'd.debit',
                'd.kredit',
                'd.keterangan',
                'j.nomor as nomor',
                'j.ref_type',
                'j.ref_id',
            ]);

        $hasil = [];

        foreach ($baris as $b) {
            $hasil[] = [
                'detail_id' => $b->detail_id,
                'jurnal_umum_id' => $b->jurnal_umum_id,
                'nomor' => $b->nomor,
                'ref_type' => $b->ref_type,
                'ref_id' => $b->ref_id,
                'kode_lama' => $idKeKode[$b->coa_id],
                'debit' => $b->debit,
                'kredit' => $b->kredit,
                'keterangan' => $b->keterangan,
            ];
        }

        return $hasil;
    }

    /**
     * Penunjuk akun milik lembaga yang menunjuk akun lama.
     *
     * @param  array<string, mixed>  $akunLama
     * @param  array<string, ?string>  $peta
     * @return array<int, array<string, mixed>>
     */
    private function referensiLembaga(string $lembagaId, array $akunLama, array $peta): array
    {
        $idKeKode = [];

        foreach ($akunLama as $row) {
            $idKeKode[$row->id] = $row->kode;
        }

        $kolom = ['default_bank_coa_id', 'customer_credit_liability_coa_id'];
        $hasil = [];

        $lembaga = DB::table('lembaga')->where('id', $lembagaId)->first();

        if (! $lembaga) {
            return $hasil;
        }

        foreach ($kolom as $namaKolom) {
            if (! property_exists($lembaga, $namaKolom)) {
                continue;
            }

            $kodeLama = $idKeKode[$lembaga->{$namaKolom}] ?? null;

            if (! $kodeLama) {
                continue;
            }

            // Utang usaha/operasional lama dipetakan ke akun kewajiban
            // jangka pendek; kas/bank lama ke kas bank master.
            $kodeBaru = $peta[$kodeLama] ?? null;

            if (! $kodeBaru) {
                continue;
            }

            $hasil[] = [
                'kolom' => $namaKolom,
                'kode_lama' => $kodeLama,
                'kode_baru' => $kodeBaru,
            ];
        }

        return $hasil;
    }

    /**
     * Kode akun baru untuk satu baris jurnal.
     *
     * Pemetaan kontekstual dipakai pada tiga kode lama:
     *   - `1105` piutang usaha & `4101` pendapatan → per jenis faskes;
     *   - `2107` utang honor → per peran honor.
     *
     * @param  array<string, mixed>  $baris
     * @param  array<string, ?string>  $peta
     */
    private function kodeBaruUntuk(array $baris, array $peta): ?string
    {
        $kodeLama = $baris['kode_lama'];

        if ($kodeLama === '1105' || $kodeLama === '4101') {
            $tipe = $this->tipeSurveyJurnal($baris);

            if ($tipe === null) {
                return null;
            }

            return $kodeLama === '1105'
                ? MasterCoaDaftar::kodePiutangSurvey($tipe)
                : MasterCoaDaftar::kodePendapatanSurvey($tipe);
        }

        if ($kodeLama === '2107') {
            $peran = $this->peranHonorJurnal($baris);

            if ($peran === null) {
                return null;
            }

            return MasterCoaDaftar::kodeUtangHonor($peran);
        }

        return $peta[$kodeLama] ?? null;
    }

    /**
     * Jenis faskes dari konteks jurnal — invoice acuan.
     */
    private function tipeSurveyJurnal(array $baris): ?string
    {
        $invoiceId = $this->invoiceIdDariJurnal($baris);

        if (! $invoiceId) {
            return null;
        }

        $siklusId = DB::table('invoice')->where('id', $invoiceId)->value('siklus_id');

        if (! $siklusId) {
            return null;
        }

        $jenisFaskes = DB::table('siklus_akreditasi as s')
            ->join('faskes as f', 'f.id', '=', 's.faskes_id')
            ->join('jenis_faskes as jf', 'jf.id', '=', 'f.jenis_faskes_id')
            ->where('s.id', $siklusId)
            ->value('jf.nama');

        return $jenisFaskes ? MasterCoaDaftar::tipeSurvey($jenisFaskes) : null;
    }

    /**
     * Invoice acuan sebuah jurnal — dari ref_type jurnal.
     */
    private function invoiceIdDariJurnal(array $baris): ?string
    {
        $refType = (string) ($baris['ref_type'] ?? '');
        $refId = (string) ($baris['ref_id'] ?? '');

        if ($refId === '') {
            return null;
        }

        if (in_array($refType, ['akrual_pendapatan_invoice', 'akrual_pendapatan_reversal'], true)) {
            return $refId;
        }

        if ($refType === 'settlement_piutang') {
            return DB::table('bukti_pembayaran')->where('id', $refId)->value('invoice_id');
        }

        return null;
    }

    /**
     * Peran honor dari konteks jurnal.
     *
     * Sumbernya, berurutan: baris JOURNAL yang sama (baris beban honor
     * di jurnal akrual), lalu ledger entry acuan (jurnal akrual), lalu
     * detail pembayaran (jurnal settlement honor).
     */
    private function peranHonorJurnal(array $baris): ?string
    {
        $peranDariBeban = [
            '5101' => 'ap_honor_surveior',
            '5102' => 'ap_honor_verifikator',
            '5103' => 'ap_honor_rekomendator',
        ];

        $sibling = DB::table('jurnal_umum_detail as d')
            ->join('coa as c', 'c.id', '=', 'd.coa_id')
            ->where('d.jurnal_umum_id', $baris['jurnal_umum_id'])
            ->pluck('c.kode')
            ->map(fn ($k) => $peranDariBeban[$k] ?? null)
            ->filter()
            ->unique()
            ->values();

        if ($sibling->count() === 1) {
            return (string) $sibling->first();
        }

        $refType = (string) ($baris['ref_type'] ?? '');
        $refId = (string) ($baris['ref_id'] ?? '');

        if ($refId === '') {
            return null;
        }

        if (in_array($refType, ['akrual_beban_honor', 'akrual_beban_honor_reversal'], true)) {
            return DB::table('ledger_entries')->where('id', $refId)->value('tipe');
        }

        if ($refType === 'settlement_ap_honor') {
            return DB::table('ledger_entries')
                ->join('pembayaran_honor_detail as p', 'p.ledger_entry_id', '=', 'ledger_entries.id')
                ->where('p.pembayaran_honor_id', $refId)
                ->distinct()
                ->pluck('ledger_entries.tipe')
                ->filter()
                ->unique()
                ->first();
        }

        return null;
    }

    /**
     * Akun aktif milik satu lembaga — dipakai saat verifikasi.
     */
    public function akunAktif(string $lembagaId): int
    {
        return Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->aktif()
            ->count();
    }
}
