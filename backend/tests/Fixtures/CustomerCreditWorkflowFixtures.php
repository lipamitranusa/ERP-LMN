<?php

namespace Tests\Fixtures;

use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\CustomerCreditMutation;
use App\Models\Faskes;
use App\Models\Invoice;
use App\Models\Lembaga;
use App\Models\Role;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\CustomerCreditHakAkses;
use App\Services\Keuangan\CustomerCreditOtorisasi;
use App\Services\Keuangan\CustomerCreditPostingService;
use App\Services\Keuangan\Desimal;
use App\Services\Keuangan\SettlementJournalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Fixture untuk alur Batch C.2A — reservasi, persetujuan, alokasi, dan
 * koreksi moneter.
 *
 * Berbeda dengan `CustomerCreditFixtures` (C.1B-M) yang sengaja menulis
 * lewat `DB::table()` untuk menguji **jaminan database**, fixture ini
 * memakai Eloquent dan layanan-layanan produksi, karena yang diuji di
 * C.2A adalah **perilaku aplikasi**, bukan skema.
 *
 * Peran dan izin customer credit dibuat lewat
 * `CustomerCreditOtorisasi::daftarkan()`, yang **hanya** boleh dipanggil
 * pada lingkungan `testing`. Tidak ada seeder operasional, tidak ada
 * provisioning COA, tidak ada akun nyata yang tersentuh.
 */
trait CustomerCreditWorkflowFixtures
{
    protected CustomerCreditOtorisasi $otorisasi;

    /**
     * Tenant uji lengkap: COA standar, akun kendali kewajiban kredit
     * pelanggan, dan pendaftaran peran + izin customer credit.
     */
    protected function siapkanTenantC2A(string $nama = 'Lembaga Uji C.2A'): Lembaga
    {
        $lembaga = $this->makeLembaga($nama);
        $this->makeStandardCoa();
        $this->makeKewajibanKreditPelanggan($lembaga);

        $this->otorisasi = app(CustomerCreditOtorisasi::class);
        $this->otorisasi->daftarkan();

        return $lembaga;
    }

    /**
     * Akun pengguna dengan peran customer credit tertentu.
     */
    protected function makeAkunPeran(string $peran, string $sufiks = 'staff'): AkunPengguna
    {
        $role = Role::where('nama_role', $peran)->firstOrFail();

        $akun = AkunPengguna::create([
            'id' => (string) Str::uuid(),
            'email' => 'c2a-'.$sufiks.'-'.Str::lower(Str::random(8)).'@test.local',
            'username' => 'c2a-'.$sufiks.'-'.Str::lower(Str::random(6)),
            'password_hash' => Hash::make('password'),
            'role_id' => $role->id,
            'nama' => 'Akun C.2A '.$sufiks,
            'tenaga_ahli_id' => null,
            'faskes_id' => null,
            'status_akun' => 'Aktif',
        ]);

        $akun->lembagas()->syncWithoutDetaching([session('lembaga_id')]);

        return $akun;
    }

    protected function makeStaff(): AkunPengguna
    {
        return $this->makeAkunPeran(CustomerCreditHakAkses::PERAN_STAFF, 'staff');
    }

    protected function makeManager(): AkunPengguna
    {
        return $this->makeAkunPeran(CustomerCreditHakAkses::PERAN_MANAGER, 'manager');
    }

    /**
     * Pelanggan dengan saldo kewajiban kredit pelanggan yang sudah
     * diposting.
     *
     * @return array{0: string, 1: string} id header dan id faskes
     */
    protected function makePelanggan(string $nominal = '3000000.00', ?string $faskesId = null): array
    {
        $faskesId = $faskesId ?? $this->makeFaskes()->id;

        $coaPiutang = $this->coaAktif('1105');
        $coaKewajiban = $this->coaAktif('2108');

        $hasil = app(CustomerCreditPostingService::class)->posting(
            lembagaId: (string) session('lembaga_id'),
            tipe: CustomerCreditMutation::TIPE_TERIMA,
            arah: CustomerCreditMutation::ARAH_TAMBAH,
            nominal: $nominal,
            idempotencyKey: 'cc:uji:terima:'.Str::random(10),
            sourceType: CustomerCreditMutation::SOURCE_SETTLEMENT,
            sourceId: (string) Str::uuid(),
            barisJurnal: [
                [
                    'coa_id' => $coaPiutang->id,
                    'debit' => $nominal,
                    'kredit' => Desimal::nol(),
                    'keterangan' => 'Piutang usaha',
                ],
                [
                    'coa_id' => $coaKewajiban->id,
                    'debit' => Desimal::nol(),
                    'kredit' => $nominal,
                    'keterangan' => 'Kewajiban kredit pelanggan',
                ],
            ],
            faskesId: $faskesId,
            userId: null,
        );

        return [(string) $hasil['mutasi']->customer_credit_id, $faskesId];
    }

    /**
     * Invoice terakru — jurnal pengakuan pendapatan sudah tercatat.
     *
     * @return array{0: Invoice, 1: string} invoice dan id siklus
     */
    protected function makeInvoiceTerakru(
        float $tagihan = 5_000_000,
        string $tanggal = '2026-03-10',
        ?string $faskesId = null,
    ): array {
        $faskes = $faskesId !== null
            ? Faskes::withoutGlobalScope('lembaga')->find($faskesId)
            : $this->makeFaskes();

        $siklus = $this->makeSiklus($faskes);
        $invoice = $this->makeInvoice($siklus, $tagihan, $tanggal);

        app(AccrualJournalService::class)->recordPendapatanInvoice($invoice, null);

        return [$invoice, (string) $siklus->id];
    }

    /**
     * Invoice terakru **dan** sudah dibayar (jurnal settlement posted).
     *
     * @return array{0: Invoice, 1: string}
     */
    protected function makeInvoiceTerakruTerbayar(
        float $tagihan = 5_000_000,
        float $bayar = 5_000_000,
        string $tanggal = '2026-03-10',
        ?string $faskesId = null,
    ): array {
        [$invoice, $siklusId] = $this->makeInvoiceTerakru($tagihan, $tanggal, $faskesId);

        $this->makeBukti($invoice, $bayar);

        app(SettlementJournalService::class)->recordArBankMasuk($invoice, null, null);

        return [$invoice, $siklusId];
    }

    /**
     * Akun COA aktif pada tenant uji.
     */
    protected function coaAktif(string $kode): Coa
    {
        return Coa::withoutGlobalScope('lembaga')
            ->where('kode', $kode)
            ->where('lembaga_id', session('lembaga_id'))
            ->firstOrFail();
    }

    /**
     * Saldo bersih satu akun di buku besar (dr - kr), persis dalam
     * aritmetika string desimal.
     *
     * `jurnal_umum_detail` tidak punya kolom `lembaga_id`; kepemilikan
     * tenant ada di header jurnal, jadi keduanya digabung.
     */
    protected function glNettoCoa(string $coaId): string
    {
        $baris = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum.lembaga_id', (string) session('lembaga_id'))
            ->where('jurnal_umum_detail.coa_id', $coaId)
            ->selectRaw('COALESCE(SUM(jurnal_umum_detail.debit), 0) AS total_debit')
            ->selectRaw('COALESCE(SUM(jurnal_umum_detail.kredit), 0) AS total_kredit')
            ->first();

        return Desimal::kurang(
            Desimal::dari((string) $baris->total_debit, 'total debit'),
            Desimal::dari((string) $baris->total_kredit, 'total kredit'),
        );
    }
}
