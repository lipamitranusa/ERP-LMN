<?php

namespace Tests\Fixtures;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Fixture bersama untuk pengujian fondasi customer credit (Batch C.1B-M).
 *
 * Semua penulisan memakai `DB::table()` — bukan model — dengan sengaja:
 * yang diuji adalah **jaminan database**, bukan Eloquent.
 *
 * Nilai uang selalu ditulis sebagai **string desimal** ("100.00"), bukan
 * float. `float` untuk nominal adalah penyebab drift pembulatan yang
 * justru dikoreksi di Batch C.1B-M (lihat
 * `QA/CUSTOMER_CREDIT_DATA_DICTIONARY.md` §8.6.4).
 */
trait CustomerCreditFixtures
{
    /**
     * Baris yang dibuat fixture ini, dikelompokkan per tabel.
     *
     * Diperlukan oleh pengujian yang **tidak** memakai `RefreshDatabase`
     * (tanpa transaksi): tanpa `RefreshDatabase`, baris yang dibuat tidak
     * otomatis hilang dan akan bocor ke test berikutnya.
     *
     * @var array<string, list<string>>
     */
    private array $barisDibuat = [];

    /**
     * Buat tenant uji dan kembalikan id-nya.
     */
    protected function tenant(string $nama = 'Lembaga Uji Customer Credit'): string
    {
        $id = (string) Str::uuid();

        DB::table('lembaga')->insert([
            'id' => $id,
            'nama' => $nama,
        ]);

        $this->catatBaris('lembaga', $id);

        return $id;
    }

    /**
     * Buat satu akun COA dan kembalikan id-nya.
     *
     * Kode bawaannya `2108` — kandidat akun kewajiban kredit pelanggan
     * yang disetujui Product Owner. Kode dipakai **hanya** pada fixture
     * disposable di dalam test.
     */
    protected function coa(
        string $lembagaId,
        string $kode = '2108',
        string $nama = 'Kewajiban Kredit Pelanggan',
        string $jenis = 'kewajiban_lancar',
        string $kelompok = 'kredit',
        bool $aktif = true,
    ): string {
        $id = (string) Str::uuid();

        DB::table('coa')->insert([
            'id' => $id,
            'kode' => $kode,
            'nama' => $nama,
            'jenis' => $jenis,
            'kelompok' => $kelompok,
            'kategori_id' => null,
            'is_aktif' => $aktif,
            'urutan' => 27,
            'lembaga_id' => $lembagaId,
        ]);

        $this->catatBaris('coa', $id);

        return $id;
    }

    /**
     * Buat satu jurnal umum seimbang beserta satu baris detailnya.
     */
    protected function jurnal(string $lembagaId, string $coaId, string $nominal = '100.00'): string
    {
        $id = (string) Str::uuid();

        DB::table('jurnal_umum')->insert([
            'id' => $id,
            'nomor' => 'JU/UJI/'.strtoupper(Str::random(8)),
            'tanggal' => '2026-12-08',
            'keterangan' => 'Jurnal fixture customer credit',
            'ref_type' => null,
            'ref_id' => null,
            'total_debit' => $nominal,
            'total_kredit' => $nominal,
            'lembaga_id' => $lembagaId,
        ]);

        $detailId = (string) Str::uuid();

        DB::table('jurnal_umum_detail')->insert([
            'id' => $detailId,
            'jurnal_umum_id' => $id,
            'coa_id' => $coaId,
            'debit' => $nominal,
            'kredit' => '0.00',
        ]);

        $this->catatBaris('jurnal_umum', $id);
        $this->catatBaris('jurnal_umum_detail', $detailId);

        return $id;
    }

    /**
     * Buat header saldo pelanggan dan kembalikan id-nya.
     */
    protected function headerCustomerCredit(
        string $lembagaId,
        ?string $faskesId = null,
        string $saldo = '0.00',
        string $status = 'aktif',
    ): string {
        $id = (string) Str::uuid();

        DB::table('customer_credit')->insert([
            'id' => $id,
            'lembaga_id' => $lembagaId,
            'faskes_id' => $faskesId,
            'no_referensi' => null,
            'kode_pajak' => null,
            'nama_pelanggan' => 'Pelanggan Uji',
            'saldo' => $saldo,
            'status' => $status,
        ]);

        $this->catatBaris('customer_credit', $id);

        return $id;
    }

    /**
     * Buat baris mutasi dan kembalikan id-nya.
     *
     * @param  array<string, mixed>  $ubah
     */
    protected function mutasi(string $lembagaId, string $customerCreditId, string $jurnalId, array $ubah = []): string
    {
        $id = (string) Str::uuid();

        DB::table('customer_credit_mutation')->insert(array_merge([
            'id' => $id,
            'lembaga_id' => $lembagaId,
            'customer_credit_id' => $customerCreditId,
            'tipe' => 'terima',
            'arah' => 'tambah',
            'nominal' => '100.00',
            'saldo_sebelum' => '0.00',
            'saldo_setelah' => '100.00',
            'idempotency_key' => 'cc:terima:uji:'.Str::random(10),
            'source_type' => 'settlement',
            'source_id' => (string) Str::uuid(),
            'invoice_id' => null,
            'jurnal_umum_id' => $jurnalId,
            'disetujui_oleh' => null,
            'disetujui_pada' => null,
            'catatan' => null,
        ], $ubah));

        $this->catatBaris('customer_credit_mutation', $id);

        return $id;
    }

    /**
     * Buat baris reservasi dan kembalikan id-nya.
     *
     * @param  array<string, mixed>  $ubah
     */
    protected function reservasi(string $lembagaId, string $customerCreditId, array $ubah = []): string
    {
        $id = (string) Str::uuid();

        DB::table('customer_credit_reservation')->insert(array_merge([
            'id' => $id,
            'lembaga_id' => $lembagaId,
            'customer_credit_id' => $customerCreditId,
            'tipe' => 'alokasi',
            'nominal' => '50.00',
            'status' => 'menunggu',
            'idempotency_key' => 'cc:reservasi:uji:'.Str::random(10),
            'invoice_id' => null,
            'reservasi_ref' => null,
            'requested_by' => (string) Str::uuid(),
            'decided_by' => null,
            'decided_at' => null,
            'alasan' => null,
            'sumber_bukti' => null,
        ], $ubah));

        $this->catatBaris('customer_credit_reservation', $id);

        return $id;
    }

    /**
     * Catat baris agar bisa dihapus kembali oleh `bersihkanBarisDibuat()`.
     */
    protected function catatBaris(string $tabel, string $id): void
    {
        $this->barisDibuat[$tabel][] = $id;
    }

    /**
     * Hapus semua baris yang dibuat fixture ini.
     *
     * Urutan penghapusan mengikuti dependensi foreign key.
     */
    protected function bersihkanBarisDibuat(): void
    {
        if (Schema::hasColumn('lembaga', 'customer_credit_liability_coa_id')) {
            // Putuskan dulu tenant dari akun kendali — kalau tidak, COA
            // tidak bisa dihapus karena masih dirujuk pemetaan.
            foreach ($this->barisDibuat['lembaga'] ?? [] as $id) {
                DB::table('lembaga')->where('id', $id)->update([
                    'customer_credit_liability_coa_id' => null,
                ]);
            }
        }

        $urutan = [
            'customer_credit_mutation',
            'customer_credit_reservation',
            'customer_credit',
            'jurnal_umum_detail',
            'jurnal_umum',
            'coa',
            'lembaga',
        ];

        foreach ($urutan as $tabel) {
            foreach ($this->barisDibuat[$tabel] ?? [] as $id) {
                if (! Schema::hasTable($tabel)) {
                    continue;
                }

                DB::table($tabel)->where('id', $id)->delete();
            }
        }

        $this->barisDibuat = [];
    }
}
