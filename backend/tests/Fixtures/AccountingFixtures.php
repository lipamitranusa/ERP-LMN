<?php

namespace Tests\Fixtures;

use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\Coa;
use App\Models\Faskes;
use App\Models\Invoice;
use App\Models\KategoriJurnal;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\Pks;
use App\Models\Role;
use App\Models\SiklusAkreditasi;
use App\Services\Keuangan\AccountingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Fixture bersama untuk test invariant akuntansi (Batch 1).
 *
 * Semua data dibuat di dalam test (bukan setUp) supaya tiap test case
 * punya data dummy sendiri dan tidak saling bergantung.
 */
trait AccountingFixtures
{
    /**
     * Id aktor standar untuk test.
     *
     * `hutang_pajak.dibuat_oleh` punya FK ke `akun_pengguna` (M-16), jadi
     * id ini harus menunjuk akun yang benar-benar ada.
     */
    public const AKTOR_UJI = AktorUji::ID;

    protected ?AkunPengguna $akunUji = null;

    /**
     * Akun uji per id.
     *
     * Satu test bisa saja butuh lebih dari satu aktor: sebagian test
     * memakai id aktor bawaan, sebagian lagi memakai id tetangganya.
     * Karena itu cache dipisah per id.
     *
     * @var array<string, AkunPengguna>
     */
    protected array $akunUjiPerId = [];

    protected function accounting(): AccountingService
    {
        return app(AccountingService::class);
    }

    /**
     * Membuat lembaga baru dan menjadikannya konteks session aktif.
     */
    protected function makeLembaga(string $nama = 'Lembaga Uji Invariant'): Lembaga
    {
        $lembaga = Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => $nama,
        ]);

        session(['lembaga_id' => $lembaga->id]);

        $this->makeAkunPengguna();

        return $lembaga;
    }

    /**
     * Akun pengguna uji.
     *
     * Dibuat bersama lembaga pertama supaya id aktor yang dipakai test
     * (lihat `AKTOR_UJI`) selalu menunjuk baris `akun_pengguna` yang
     * benar-benar ada — `hutang_pajak.dibuat_oleh` punya FK ke tabel itu
     * sejak M-16.
     */
    protected function makeAkunPengguna(string $id = self::AKTOR_UJI): AkunPengguna
    {
        if (isset($this->akunUjiPerId[$id])) {
            return $this->akunUjiPerId[$id];
        }

        // Test yang membuat akun sendiri dengan id yang sama tidak boleh
        // bentrok — baris yang sudah ada dipakai apa adanya.
        $ada = AkunPengguna::withoutGlobalScope('lembaga')->find($id);

        if ($ada) {
            $ada->forceFill(['lembaga_id' => session('lembaga_id')])->save();
            $ada->lembagas()->syncWithoutDetaching([session('lembaga_id')]);

            return $this->akunUjiPerId[$id] = $ada;
        }

        // Peran dengan nama sendiri: `RolesSeeder` memakai `updateOrInsert`
        // dengan id tetap untuk peran-peran sistem (Administrator, dll), dan
        // `roles.nama_role` unik. Kalau fixture membuat peran 'Administrator'
        // dengan id acak, seeding berikutnya akan bentrok pada unique index.
        $role = Role::firstOrCreate(['nama_role' => 'Peran Aktor Uji']);

        // `id` tidak ada di `$fillable` AkunPengguna, jadi assignment
        // dilakukan tanpa mass-assignment guard supaya id aktor tetap
        // persis seperti yang dipakai test.
        //
        // Email dan username harus unik per aktor — satu test bisa
        // membuat lebih dari satu akun.
        $akun = AkunPengguna::unguarded(fn (): AkunPengguna => AkunPengguna::create([
            'id' => $id,
            'email' => 'aktor-uji-'.substr(str_replace('-', '', $id), -8).'@test.local',
            'username' => 'aktor-uji-'.substr(str_replace('-', '', $id), -8),
            'password_hash' => Hash::make('password'),
            'role_id' => $role->id,
            'nama' => 'Aktor Uji',
            'status_akun' => 'Aktif',
            'lembaga_id' => session('lembaga_id'),
        ]));

        $akun->lembagas()->syncWithoutDetaching([session('lembaga_id')]);

        return $this->akunUjiPerId[$id] = $akun;
    }

    protected function makeCoa(
        string $kode,
        string $nama,
        string $jenis = Coa::JENIS_AKTIVA_LANCAR,
        string $kelompok = Coa::KELOMPOK_DEBIT,
    ): Coa {
        return Coa::create([
            'id' => (string) Str::uuid(),
            'kode' => $kode,
            'nama' => $nama,
            'jenis' => $jenis,
            'kelompok' => $kelompok,
            'is_aktif' => true,
            'urutan' => 0,
            'lembaga_id' => session('lembaga_id'),
        ]);
    }

    /**
     * Set COA standar yang dipakai seluruh jalur jurnal di aplikasi.
     */
    protected function makeStandardCoa(): void
    {
        $this->makeCoa('1101', 'Kas Tunai', Coa::JENIS_AKTIVA_LANCAR, Coa::KELOMPOK_DEBIT);
        $this->makeCoa('1102', 'Bank BCA', Coa::JENIS_AKTIVA_LANCAR, Coa::KELOMPOK_DEBIT);
        $this->makeCoa('1105', 'Piutang Usaha', Coa::JENIS_AKTIVA_LANCAR, Coa::KELOMPOK_DEBIT);
        $this->makeCoa('2102', 'Utang PPh 21', Coa::JENIS_KEWAJIBAN_LANCAR, Coa::KELOMPOK_KREDIT);
        $this->makeCoa('2104', 'Utang PPN', Coa::JENIS_KEWAJIBAN_LANCAR, Coa::KELOMPOK_KREDIT);
        $this->makeCoa('2107', 'Utang Honor', Coa::JENIS_KEWAJIBAN_LANCAR, Coa::KELOMPOK_KREDIT);
        $this->makeCoa('4101', 'Pendapatan Survei Akreditasi', Coa::JENIS_PENDAPATAN, Coa::KELOMPOK_KREDIT);
        $this->makeCoa('5101', 'Beban Honor Surveior', Coa::JENIS_BEBAN, Coa::KELOMPOK_DEBIT);
        $this->makeCoa('5102', 'Beban Honor Verifikator', Coa::JENIS_BEBAN, Coa::KELOMPOK_DEBIT);
        $this->makeCoa('5103', 'Beban Honor Rekomendator', Coa::JENIS_BEBAN, Coa::KELOMPOK_DEBIT);
    }

    /**
     * Akun kendali kewajiban kredit pelanggan beserta pemetaannya di
     * lembaga.
     *
     * Kode `2108` dipakai **hanya** pada fixture disposable di dalam
     * test — tidak pernah menjadi lookup runtime. Pemetaan disetel lewat
     * `customer_credit_liability_coa_id` (M-12), bukan lewat kredensial
     * atau fallback.
     */
    protected function makeKewajibanKreditPelanggan(
        Lembaga $lembaga,
        string $kode = '2108',
        string $nama = 'Kewajiban Kredit Pelanggan',
    ): Coa {
        $coa = $this->makeCoa($kode, $nama, Coa::JENIS_KEWAJIBAN_LANCAR, Coa::KELOMPOK_KREDIT);

        $lembaga->forceFill(['customer_credit_liability_coa_id' => $coa->id])->save();

        return $coa;
    }

    protected function makeKategori(string $nama, string $jenis = KategoriJurnal::JENIS_ADJUSTMENT): KategoriJurnal
    {
        return KategoriJurnal::create([
            'id' => (string) Str::uuid(),
            'nama' => $nama,
            'jenis' => $jenis,
            'urutan' => 0,
            'is_aktif' => true,
            'lembaga_id' => session('lembaga_id'),
        ]);
    }

    protected function makeFaskes(string $nama = 'RS Uji Invariant'): Faskes
    {
        return Faskes::create([
            'id' => (string) Str::uuid(),
            'nama' => $nama,
            'tipe_faskes' => 'Rumah Sakit',
            'alamat' => 'Jl. Uji Invariant',
            'status' => 'Aktif',
            'telepon' => '081234567890',
            'email' => Str::lower(Str::random(6)).'@example.com',
        ]);
    }

    protected function makeSiklus(Faskes $faskes, ?string $lembagaId = null): SiklusAkreditasi
    {
        return SiklusAkreditasi::create([
            'id' => (string) Str::uuid(),
            'faskes_id' => $faskes->id,
            'lembaga_id' => $lembagaId ?? session('lembaga_id'),
            'tanggal_pengajuan' => '2026-01-15',
            'status' => 'menunggu_dokumen',
            'status_kelengkapan' => 'lengkap',
            'created_at' => '2026-01-15 08:00:00',
        ]);
    }

    /**
     * Invoice + PKS induknya.
     */
    protected function makeInvoice(
        SiklusAkreditasi $siklus,
        float $total = 5_000_000,
        string $tanggalTerbit = '2026-03-10',
        string $status = Invoice::STATUS_BELUM_BAYAR,
    ): Invoice {
        $pks = Pks::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'nomor_pks' => 'PKS/UJI/'.Str::upper(Str::random(6)),
            'status' => Pks::STATUS_DISETUJUI,
            'tanggal_disetujui' => '2026-01-20',
        ]);

        return Invoice::create([
            'id' => (string) Str::uuid(),
            'pks_id' => $pks->id,
            'siklus_id' => $siklus->id,
            'nomor_invoice' => 'INV/UJI/'.Str::upper(Str::random(6)),
            'total_tagihan' => $total,
            'status' => $status,
            'diterbitkan_pada' => $tanggalTerbit,
            'due_date' => '2026-04-10',
        ]);
    }

    protected function makeBukti(
        Invoice $invoice,
        float $nominal,
        string $status = BuktiPembayaran::STATUS_DITERIMA,
        ?string $tanggalVerifikasi = '2026-03-20',
    ): BuktiPembayaran {
        return BuktiPembayaran::create([
            'id' => (string) Str::uuid(),
            'invoice_id' => $invoice->id,
            'submitted_by' => null,
            'diverifikasi_oleh' => null,
            'nominal' => $nominal,
            'metode' => BuktiPembayaran::METODE_TRANSFER,
            'status_verifikasi' => $status,
            'path_bukti' => 'uji/invariant.pdf',
            'tanggal_submit' => '2026-03-18',
            'tanggal_verifikasi' => $tanggalVerifikasi,
        ]);
    }

    /**
     * Ledger entry honor (surveior/verifikator/rekomendator).
     */
    protected function makeHonorEntry(
        SiklusAkreditasi $siklus,
        string $tipe = LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
        float $bruto = 1_000_000,
        float $pph = 50_000,
        float $ppn = 0,
        string $status = LedgerEntry::STATUS_BELUM_DIBAYAR,
    ): LedgerEntry {
        return LedgerEntry::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tipe' => $tipe,
            'status_pembayaran' => $status,
            'nominal_bruto' => $bruto,
            'potongan_ppn' => $ppn,
            'potongan_pph' => $pph,
            'nominal_neto' => $bruto - $pph - $ppn,
            'detail' => ['penerima_nama' => 'Penerima Uji'],
            'created_at' => '2026-03-05 09:00:00',
        ]);
    }

    /**
     * Saldo bersih sebuah akun di buku besar (debit positif, kredit negatif),
     * dibatasi pada lembaga aktif.
     */
    protected function glNetto(string $coaId): float
    {
        $query = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum_detail.coa_id', $coaId);

        if (session('lembaga_id') !== null) {
            $query->where('jurnal_umum.lembaga_id', session('lembaga_id'));
        }

        $row = $query->selectRaw(
            'COALESCE(SUM(jurnal_umum_detail.debit), 0) as d, COALESCE(SUM(jurnal_umum_detail.kredit), 0) as k'
        )->first();

        return round((float) $row->d - (float) $row->k, 2);
    }

    /**
     * Saldo akun pada sisi normalnya (positif = normal debit).
     */
    protected function glSaldoNormal(string $coaId): float
    {
        $coa = Coa::withoutGlobalScope('lembaga')->find($coaId);
        $netto = $this->glNetto($coaId);

        return $coa && ! $coa->isDebitNormal() ? round(-$netto, 2) : $netto;
    }
}
