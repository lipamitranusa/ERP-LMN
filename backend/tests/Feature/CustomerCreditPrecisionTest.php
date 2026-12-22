<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\CustomerCreditFixtures;
use Tests\TestCase;

/**
 * Batch C.1B-M — kontrak presisi desimal untuk kolom uang M-7.
 *
 * Kontrak: kolom uang memakai `decimal(15,2)` sejak awal, dan seluruh
 * aritmetika dilakukan di atas tipe desimal — bukan float biner.
 *
 * Alasan: `float` 64-bit **tidak** merepresentasikan 0,01 secara tepat
 * (`0.01` → `0.01000000000000000021`). Properti yang benar dan dipakai
 * di sini adalah fidelitas dua desimal pada rentang yang jauh lebih
 * kecil: 2^53/100 ≈ 9,007e13, sehingga nilai `decimal(15,2)` — maksimum
 * 9999999999999,99 — tersimpan dan kembali apa adanya.
 */
class CustomerCreditPrecisionTest extends TestCase
{
    use CustomerCreditFixtures;
    use RefreshDatabase;

    public function test_nilai_desimal_kembal_persis_setelah_disimpan(): void
    {
        $lembaga = $this->tenant();
        $nilai = ['0.01', '1.00', '0.10', '1234.56', '9999999999999.99'];

        foreach ($nilai as $satu) {
            $id = $this->headerCustomerCredit($lembaga, null, $satu);

            $tersimpan = (string) DB::table('customer_credit')->where('id', $id)->value('saldo');

            $this->assertSame(
                0,
                bccomp($tersimpan, $satu, 2),
                "Nilai {$satu} berubah menjadi {$tersimpan}."
            );
        }
    }

    public function test_penjumlahan_database_atas_desimal_kecil_adalah_tepat(): void
    {
        // 100 × 0,01 harus tepat 1,00. Dengan float biner hasilnya
        // 0,9999999999999999; dengan desimal hasilnya tepat.
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        for ($i = 1; $i <= 100; $i++) {
            $this->mutasi($lembaga, $header, $jurnal, [
                'tipe' => 'terima',
                'arah' => 'tambah',
                'nominal' => '0.01',
                'saldo_sebelum' => '0.00',
                'saldo_setelah' => '0.01',
                'idempotency_key' => 'cc:presisi-'.$i,
            ]);
        }

        $total = (string) DB::table('customer_credit_mutation')->sum('nominal');

        $this->assertSame(0, bccomp($total, '1.00', 2), "Total database: {$total}");
    }

    public function test_perkalian_float_memunculkan_drift_yang_tidak_ada_di_desimal(): void
    {
        // Kontrak presisi dibuktikan dengan kontras: penjumlahan float
        // melenceng, penjumlahan desimal di database tidak.
        $driftFloat = 0.0;
        for ($i = 0; $i < 100; $i++) {
            $driftFloat += 0.01;
        }

        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->mutasi($lembaga, $header, $jurnal, [
            'nominal' => '0.01',
            'saldo_sebelum' => '0.00',
            'saldo_setelah' => '0.01',
            'idempotency_key' => 'cc:drift-1',
        ]);

        $total = (string) DB::table('customer_credit_mutation')->sum('nominal');

        $this->assertNotSame(1.0, $driftFloat, 'Float biner seharusnya melenceng pada 0,01.');
        $this->assertSame(0, bccomp($total, '0.01', 2));
    }

    public function test_perbandingan_saldo_menggunakan_arismetika_desimal(): void
    {
        // CHECK snapshot memakai `saldo_setelah = saldo_sebelum + nominal`.
        // Dengan kolom desimal, 0,10 + 0,20 = 0,30 tepat dan diterima.
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->mutasi($lembaga, $header, $jurnal, [
            'arah' => 'tambah',
            'nominal' => '0.20',
            'saldo_sebelum' => '0.10',
            'saldo_setelah' => '0.30',
            'idempotency_key' => 'cc:desimal-1',
        ]);

        $this->assertSame(1, DB::table('customer_credit_mutation')->count());
    }

    public function test_selisih_satu_sen_pada_snapshot_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->expectException(QueryException::class);

        $this->mutasi($lembaga, $header, $jurnal, [
            'arah' => 'tambah',
            'nominal' => '0.20',
            'saldo_sebelum' => '0.10',
            'saldo_setelah' => '0.31',
            'idempotency_key' => 'cc:desimal-2',
        ]);
    }

    public function test_nilai_di_luar_rentang_decimal_15_2_ditolak(): void
    {
        // Maksimum decimal(15,2) adalah 9999999999999,99. Nilai yang
        // lebih besar tidak boleh tersimpan terpotong atau dibulatkan.
        $lembaga = $this->tenant();

        try {
            // Transaksi bersarang (savepoint) menjaga transaksi luar
            // `RefreshDatabase` tetap bisa dipakai setelah kegagalan.
            DB::transaction(fn () => DB::table('customer_credit')->insert([
                'id' => (string) Str::uuid(),
                'lembaga_id' => $lembaga,
                'saldo' => '10000000000000.00',
                'status' => 'aktif',
            ]));
        } catch (QueryException) {
            $this->assertSame(0, DB::table('customer_credit')->where('lembaga_id', $lembaga)->count());

            return;
        }

        $this->fail('Nilai di luar rentang decimal(15,2) seharusnya ditolak.');
    }

    public function test_saldo_akhir_setelah_mutasi_kembal_persis(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->mutasi($lembaga, $header, $jurnal, [
            'arah' => 'tambah',
            'nominal' => '1234.56',
            'saldo_sebelum' => '0.00',
            'saldo_setelah' => '1234.56',
            'idempotency_key' => 'cc:akhir-1',
        ]);

        $saldo = (string) DB::table('customer_credit_mutation')->value('saldo_setelah');

        $this->assertSame(0, bccomp($saldo, '1234.56', 2));
    }

    public function test_migrasi_tidak_menggunakan_tipe_apapun_berbasis_float(): void
    {
        // Penjaga bentuk kode: kolom uang M-7 tidak boleh memakai
        // `float()` atau `double()` — hanya `decimal(15, 2)`.
        $sumber = file_get_contents(
            database_path('migrations/2026_12_08_100000_create_customer_credit_tables.php')
        );

        $this->assertIsString($sumber);
        $this->assertStringContainsString("decimal('saldo', 15, 2)", $sumber);
        $this->assertStringNotContainsString('float(', $sumber);
        $this->assertStringNotContainsString('double(', $sumber);
    }
}
