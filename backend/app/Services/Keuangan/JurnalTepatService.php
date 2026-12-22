<?php

namespace App\Services\Keuangan;

use App\Exceptions\CustomerCreditPostingException;
use App\Models\AuditTrail;
use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\JurnalUmumDetail;
use App\Models\KategoriJurnal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pembuatan jurnal umum dengan aritmetika **eksak**.
 *
 * Jurnal yang dibuat lewat helper bawaan proyek (`createBalancedJurnal`)
 * memakai `JurnalAmount` — helper berbasis `float`. Pada jalur customer
 * credit dan koreksi moneter, pembulatan satu sen sudah bisa membuat saldo
 * piutang dan kewajiban pelanggan tidak cocok, dan mismatch seperti itu
 * tidak boleh "diperbaiki" diam-diam.
 *
 * Jadi jurnal pada jalur ini:
 *
 *   - nominal dinormalisasi dengan BCMath lewat `Desimal`;
 *   - `float` **ditolak**, bukan dikonversi;
 *   - presisi lebih dari 2 desimal ditolak, bukan dibulatkan;
 *   - header dan detail disimpan sebagai string desimal kanonik;
 *   - penomoran memakai `JurnalNomorService` (jaminan atomik Batch B);
 *   - periode tertutup ditolak **di dalam transaksi** dengan baris periode
 *     terkunci.
 *
 * Metode ini **wajib** dipanggil di dalam `DB::transaction()`.
 */
class JurnalTepatService
{
    public function __construct(
        private JurnalNomorService $jurnalNomor,
        private PeriodeTutupService $periodeTutup,
    ) {}

    /**
     * Buat satu jurnal umum seimbang.
     *
     * @param  array<int, array{coa_id: mixed, debit?: mixed, kredit?: mixed, keterangan?: mixed}>  $details
     *
     * @throws CustomerCreditPostingException
     */
    public function buat(
        string $lembagaId,
        Carbon $tanggal,
        string $kategoriJenis,
        string $keterangan,
        string $refType,
        string $refId,
        ?string $userId,
        array $details,
        string $aksiAudit = 'jurnal.created',
        ?array $dataAudit = null,
        string $label = 'jurnal',
    ): JurnalUmum {
        $baris = $this->normalisasi($details, $label);
        $totalDebit = $this->totalSisi($baris, 'debit');
        $totalKredit = $this->totalSisi($baris, 'kredit');

        if (! Desimal::samaDengan($totalDebit, $totalKredit)) {
            throw new CustomerCreditPostingException(sprintf(
                'Jurnal %s tidak seimbang: debit=%s kredit=%s.',
                $label,
                $totalDebit,
                $totalKredit,
            ));
        }

        if (! Desimal::lebihBesar($totalDebit, Desimal::nol())) {
            throw new CustomerCreditPostingException(sprintf(
                'Jurnal %s tidak boleh bernilai nol.',
                $label,
            ));
        }

        $this->assertAkunBolehDipakai($baris, $lembagaId, $label);

        // Periode tertutup ditolak DI DALAM transaksi, dengan baris periode
        // terkunci — supaya penutupan periode tidak bisa menyalip di antara
        // pemeriksaan dan pencatatan.
        $this->periodeTutup->assertTerbukaDenganLock($tanggal, $lembagaId);

        $nomor = $this->jurnalNomor->generate(
            $lembagaId,
            JurnalNomorPrefix::dariJenis($kategoriJenis),
            $tanggal,
        );

        $kategori = KategoriJurnal::where('jenis', $kategoriJenis)
            ->where('lembaga_id', $lembagaId)
            ->first()
            ?? KategoriJurnal::where('jenis', $kategoriJenis)
                ->whereNull('lembaga_id')
                ->first();

        $jurnal = JurnalUmum::create([
            'nomor' => $nomor,
            'tanggal' => $tanggal->toDateString(),
            'kategori_id' => $kategori?->id,
            'keterangan' => $keterangan,
            'ref_type' => $refType,
            'ref_id' => $refId,
            'total_debit' => $totalDebit,
            'total_kredit' => $totalKredit,
            'dibuat_oleh' => $userId,
            'lembaga_id' => $lembagaId,
        ]);

        foreach ($baris as $barisDetail) {
            JurnalUmumDetail::create([
                'id' => (string) Str::uuid(),
                'jurnal_umum_id' => $jurnal->id,
                'coa_id' => $barisDetail['coa_id'],
                'debit' => $barisDetail['debit'],
                'kredit' => $barisDetail['kredit'],
                'keterangan' => $barisDetail['keterangan'] ?? null,
            ]);
        }

        AuditTrail::create([
            'id' => (string) Str::uuid(),
            'aktor_id' => $userId,
            'aksi' => $aksiAudit,
            'target_type' => 'JurnalUmum',
            'target_id' => $jurnal->id,
            'data_sebelum' => null,
            'data_sesudah' => $dataAudit ?? [
                'ref_type' => $refType,
                'ref_id' => $refId,
                'nomor' => $nomor,
                'total_debit' => $totalDebit,
                'total_kredit' => $totalKredit,
            ],
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ?? 'system:JurnalTepatService',
            'lembaga_id' => $lembagaId,
            'created_at' => now(),
        ]);

        return $jurnal;
    }

    /**
     * Normalisasi baris jurnal: nominal jadi string desimal kanonik, dan
     * tiap baris hanya boleh punya satu sisi.
     *
     * @param  array<int, array{coa_id?: mixed, debit?: mixed, kredit?: mixed, keterangan?: mixed}>  $details
     * @return array<int, array{coa_id: string, debit: string, kredit: string, keterangan: string|null}>
     */
    public function normalisasi(array $details, string $label = 'jurnal'): array
    {
        if ($details === []) {
            throw new CustomerCreditPostingException(sprintf(
                'Jurnal %s harus punya minimal satu baris detail.',
                $label,
            ));
        }

        $siap = [];

        foreach (array_values($details) as $index => $barisDetail) {
            $coaId = (string) ($barisDetail['coa_id'] ?? '');

            if (trim($coaId) === '') {
                throw new CustomerCreditPostingException(sprintf(
                    'Baris detail ke-%d jurnal %s tidak memiliki akun.',
                    $index + 1,
                    $label,
                ));
            }

            $debit = Desimal::dari($barisDetail['debit'] ?? '0', 'debit baris detail');
            $kredit = Desimal::dari($barisDetail['kredit'] ?? '0', 'kredit baris detail');

            $debitPositif = Desimal::lebihBesar($debit, Desimal::nol());
            $kreditPositif = Desimal::lebihBesar($kredit, Desimal::nol());

            if ($debitPositif === $kreditPositif) {
                throw new CustomerCreditPostingException(sprintf(
                    'Baris detail ke-%d jurnal %s harus berisi debit atau kredit saja.',
                    $index + 1,
                    $label,
                ));
            }

            $siap[] = [
                'coa_id' => $coaId,
                'debit' => $debitPositif ? $debit : Desimal::nol(),
                'kredit' => $kreditPositif ? $kredit : Desimal::nol(),
                'keterangan' => $barisDetail['keterangan'] ?? null,
            ];
        }

        return $siap;
    }

    /**
     * @param  array<int, array{coa_id: string, debit: string, kredit: string}>  $baris
     */
    public function totalSisi(array $baris, string $sisi): string
    {
        $total = Desimal::nol();

        foreach ($baris as $barisDetail) {
            $total = Desimal::tambah($total, $barisDetail[$sisi]);
        }

        return $total;
    }

    /**
     * Akun pada jurnal harus ada, aktif, dan boleh dipakai tenant ini.
     *
     * Akun milik tenant lain tidak boleh dipakai. Akun master bersama
     * (`lembaga_id` NULL) boleh — itulah bentuk master COA yang dipakai
     * jurnal settlement dan akrual yang sudah berjalan.
     *
     * @param  array<int, array{coa_id: string}>  $baris
     */
    private function assertAkunBolehDipakai(array $baris, string $lembagaId, string $label): void
    {
        $coaIds = array_values(array_unique(array_map(
            static fn (array $b): string => $b['coa_id'],
            $baris,
        )));

        $coas = Coa::withoutGlobalScope('lembaga')->whereIn('id', $coaIds)->get()->keyBy('id');

        foreach ($coaIds as $coaId) {
            $coa = $coas->get($coaId);

            if (! $coa) {
                throw new CustomerCreditPostingException(
                    sprintf('Sebagian akun pada jurnal %s tidak ditemukan.', $label)
                );
            }

            if (! $coa->is_aktif) {
                throw new CustomerCreditPostingException(sprintf(
                    'Akun %s (%s) tidak aktif, jurnal %s tidak dapat dibuat.',
                    (string) $coa->kode,
                    (string) $coa->nama,
                    $label,
                ));
            }

            if ($coa->lembaga_id !== null && (string) $coa->lembaga_id !== (string) $lembagaId) {
                throw new CustomerCreditPostingException(sprintf(
                    'Akun %s (%s) bukan milik lembaga aktif, jurnal %s tidak dapat dibuat.',
                    (string) $coa->kode,
                    (string) $coa->nama,
                    $label,
                ));
            }
        }
    }
}
