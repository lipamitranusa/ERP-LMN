<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Fixtures\CustomerCreditFixtures;
use Tests\TestCase;

/**
 * Batch C.1B-M — jaminan database M-7 dan M-12.
 *
 * Setiap pengujian menulis langsung ke database (bukan lewat Eloquent)
 * lalu membuktikan bahwa database **menolak** operasi yang tidak
 * diizinkan. Yang diuji adalah batasan yang ditegakkan mesin, bukan
 * logika aplikasi.
 *
 * Batasan yang ditegakkan database dan yang **tidak** ditegakkan
 * database sengaja dipisahkan:
 *
 * - Tegak database: CHECK, NOT NULL, FK, UNIQUE, `ON DELETE RESTRICT`.
 * - Lateran aplikasi: kecocokan tenant antara mutasi dan jurnal,
 *   kecocokan tenant antara pemetaan COA dan tenant. FK hanya bisa
 *   memastikan id induk ada, tidak bisa membandingkan kolom tenant
 *   milik dua tabel (QA/BATCH_C1BM_APPROVAL_VERIFICATION.md §"batasan
 *   yang tidak ditegakkan database").
 */
class CustomerCreditConstraintTest extends TestCase
{
    use CustomerCreditFixtures;
    use RefreshDatabase;

    // ─── CHECK: saldo dan status header ───────────────────────────────────

    public function test_saldo_negatif_ditolak(): void
    {
        $lembaga = $this->tenant();

        $this->assertDitolak(
            fn () => DB::table('customer_credit')->insert([
                'id' => (string) Str::uuid(),
                'lembaga_id' => $lembaga,
                'saldo' => '-1.00',
                'status' => 'aktif',
            ]),
            'check'
        );
    }

    public function test_status_header_di_luar_daftar_ditolak(): void
    {
        $lembaga = $this->tenant();

        $this->assertDitolak(
            fn () => DB::table('customer_credit')->insert([
                'id' => (string) Str::uuid(),
                'lembaga_id' => $lembaga,
                'saldo' => '0.00',
                'status' => 'menang',
            ]),
            'check'
        );
    }

    public function test_status_header_yang_valid_diterima(): void
    {
        $lembaga = $this->tenant();

        foreach (['aktif', 'nol', 'belum_teridentifikasi', 'ditutup'] as $status) {
            DB::table('customer_credit')->insert([
                'id' => (string) Str::uuid(),
                'lembaga_id' => $lembaga,
                'saldo' => '0.00',
                'status' => $status,
            ]);
        }

        $this->assertSame(4, DB::table('customer_credit')->where('lembaga_id', $lembaga)->count());
    }

    // ─── CHECK: mutasi ────────────────────────────────────────────────────

    public function test_mutasi_dengan_nominal_nol_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->assertDitolak(
            fn () => $this->mutasi($lembaga, $header, $jurnal, ['nominal' => '0.00', 'saldo_setelah' => '0.00']),
            'check'
        );
    }

    public function test_mutasi_dengan_arah_di_luar_daftar_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->assertDitolak(
            fn () => $this->mutasi($lembaga, $header, $jurnal, ['arah' => 'naik']),
            'check'
        );
    }

    public function test_mutasi_dengan_tipe_di_luar_daftar_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->assertDitolak(
            fn () => $this->mutasi($lembaga, $header, $jurnal, ['tipe' => 'transfer']),
            'check'
        );
    }

    public function test_mutasi_dengan_saldo_setelah_negatif_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->assertDitolak(
            fn () => $this->mutasi($lembaga, $header, $jurnal, [
                'arah' => 'kurang',
                'nominal' => '100.00',
                'saldo_sebelum' => '50.00',
                'saldo_setelah' => '-50.00',
            ]),
            'check'
        );
    }

    public function test_mutasi_dengan_snapshotsaldo_tidak_konsisten_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        // arah = tambah, tetapi saldo_setelah bukan saldo_sebelum + nominal.
        $this->assertDitolak(
            fn () => $this->mutasi($lembaga, $header, $jurnal, [
                'arah' => 'tambah',
                'nominal' => '100.00',
                'saldo_sebelum' => '50.00',
                'saldo_setelah' => '999.00',
            ]),
            'check'
        );
    }

    public function test_mutasi_kurang_dengan_snapshot_konsisten_diterima(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga, null, '150.00');
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->mutasi($lembaga, $header, $jurnal, [
            'arah' => 'kurang',
            'nominal' => '100.00',
            'saldo_sebelum' => '150.00',
            'saldo_setelah' => '50.00',
        ]);

        $this->assertSame(1, DB::table('customer_credit_mutation')->count());
    }

    // ─── CHECK: reservasi ─────────────────────────────────────────────────

    public function test_reservasi_dengan_nominal_negatif_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);

        $this->assertDitolak(
            fn () => $this->reservasi($lembaga, $header, ['nominal' => '-50.00']),
            'check'
        );
    }

    public function test_reservasi_dengan_tipe_di_luar_daftar_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);

        $this->assertDitolak(
            fn () => $this->reservasi($lembaga, $header, ['tipe' => 'koreksi']),
            'check'
        );
    }

    public function test_reservasi_dengan_status_di_luar_daftar_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);

        $this->assertDitolak(
            fn () => $this->reservasi($lembaga, $header, ['status' => 'selesai']),
            'check'
        );
    }

    public function test_reservasi_pending_berstatus_menunggu_diterima(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);

        $this->reservasi($lembaga, $header, ['status' => 'menunggu']);

        $this->assertSame('menunggu', DB::table('customer_credit_reservation')->value('status'));
    }

    // ─── NOT NULL ─────────────────────────────────────────────────────────

    public function test_mutasi_tanpa_jurnal_umum_id_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->assertDitolak(
            fn () => DB::table('customer_credit_mutation')->insert([
                'id' => (string) Str::uuid(),
                'lembaga_id' => $lembaga,
                'customer_credit_id' => $header,
                'tipe' => 'terima',
                'arah' => 'tambah',
                'nominal' => '100.00',
                'saldo_sebelum' => '0.00',
                'saldo_setelah' => '100.00',
                'idempotency_key' => 'cc:tanpa-jurnal',
                'source_type' => 'settlement',
                'source_id' => (string) Str::uuid(),
                'jurnal_umum_id' => null,
            ]),
            'not_null'
        );
    }

    public function test_header_tanpa_lembaga_id_ditolak(): void
    {
        $this->assertDitolak(
            fn () => DB::table('customer_credit')->insert([
                'id' => (string) Str::uuid(),
                'lembaga_id' => null,
                'saldo' => '0.00',
                'status' => 'aktif',
            ]),
            'not_null'
        );
    }

    public function test_reservasi_tanpa_requested_by_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);

        $this->assertDitolak(
            fn () => DB::table('customer_credit_reservation')->insert([
                'id' => (string) Str::uuid(),
                'lembaga_id' => $lembaga,
                'customer_credit_id' => $header,
                'tipe' => 'alokasi',
                'nominal' => '50.00',
                'status' => 'menunggu',
                'idempotency_key' => 'cc:tanpa-pemohon',
                'requested_by' => null,
            ]),
            'not_null'
        );
    }

    // ─── Foreign key ──────────────────────────────────────────────────────

    public function test_mutasi_dengan_customer_credit_tidak_ada_ditolak(): void
    {
        $lembaga = $this->tenant();
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->assertDitolak(
            fn () => $this->mutasi($lembaga, (string) Str::uuid(), $jurnal),
            'fk_tidak_ada'
        );
    }

    public function test_mutasi_dengan_jurnal_tidak_ada_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);

        $this->assertDitolak(
            fn () => $this->mutasi($lembaga, $header, (string) Str::uuid()),
            'fk_tidak_ada'
        );
    }

    public function test_mutasi_dengan_tenant_tidak_ada_ditolak(): void
    {
        $header = $this->headerCustomerCredit($this->tenant());
        $jurnal = $this->jurnal($this->tenant(), $this->coa($this->tenant()));

        $this->assertDitolak(
            fn () => $this->mutasi((string) Str::uuid(), $header, $jurnal),
            'fk_tidak_ada'
        );
    }

    public function test_reservasi_dengan_invoice_tidak_ada_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);

        $this->assertDitolak(
            fn () => $this->reservasi($lembaga, $header, ['invoice_id' => (string) Str::uuid()]),
            'fk_tidak_ada'
        );
    }

    public function test_jurnal_yang_dirujuk_mutasi_tidak_bisa_dihapus(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));
        $this->mutasi($lembaga, $header, $jurnal);

        $this->assertDitolak(
            fn () => DB::table('jurnal_umum')->where('id', $jurnal)->delete(),
            'fk_terpakai'
        );
    }

    public function test_header_yang_punya_mutasi_tidak_bisa_dihapus(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));
        $this->mutasi($lembaga, $header, $jurnal);

        $this->assertDitolak(
            fn () => DB::table('customer_credit')->where('id', $header)->delete(),
            'fk_terpakai'
        );
    }

    public function test_header_yang_punya_reservasi_tidak_bisa_dihapus(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $this->reservasi($lembaga, $header);

        $this->assertDitolak(
            fn () => DB::table('customer_credit')->where('id', $header)->delete(),
            'fk_terpakai'
        );
    }

    public function test_tenant_yang_punya_saldo_tidak_bisa_dihapus(): void
    {
        $lembaga = $this->tenant();
        $this->headerCustomerCredit($lembaga);

        $this->assertDitolak(
            fn () => DB::table('lembaga')->where('id', $lembaga)->delete(),
            'fk_terpakai'
        );
    }

    public function test_coa_yang_sudah_dipetakan_tidak_bisa_dihapus(): void
    {
        $lembaga = $this->tenant();
        $coa = $this->coa($lembaga);

        DB::table('lembaga')->where('id', $lembaga)->update([
            'customer_credit_liability_coa_id' => $coa,
        ]);

        $this->assertDitolak(
            fn () => DB::table('coa')->where('id', $coa)->delete(),
            'fk_terpakai'
        );
    }

    // ─── UNIQUE dan idempotensi ──────────────────────────────────────────

    public function test_idempotency_key_kembar_dalam_tenant_sama_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));

        $this->mutasi($lembaga, $header, $jurnal, ['idempotency_key' => 'cc:inv-2026-0001']);

        $this->assertDitolak(
            fn () => $this->mutasi($lembaga, $header, $jurnal, ['idempotency_key' => 'cc:inv-2026-0001']),
            'unik'
        );
    }

    public function test_idempotency_key_sama_di_tenant_berbeda_diterima(): void
    {
        $lembagaA = $this->tenant('Tenant A');
        $lembagaB = $this->tenant('Tenant B');

        $this->mutasi($lembagaA, $this->headerCustomerCredit($lembagaA), $this->jurnal($lembagaA, $this->coa($lembagaA)), [
            'idempotency_key' => 'cc:inv-2026-0002',
        ]);
        $this->mutasi($lembagaB, $this->headerCustomerCredit($lembagaB), $this->jurnal($lembagaB, $this->coa($lembagaB)), [
            'idempotency_key' => 'cc:inv-2026-0002',
        ]);

        $this->assertSame(2, DB::table('customer_credit_mutation')->count());
    }

    public function test_idempotency_key_reservasi_kembar_ditolak(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);

        $this->reservasi($lembaga, $header, ['idempotency_key' => 'cc:res-2026-0001']);

        $this->assertDitolak(
            fn () => $this->reservasi($lembaga, $header, ['idempotency_key' => 'cc:res-2026-0001']),
            'unik'
        );
    }

    public function test_pelanggan_yang_sama_dalam_tenant_sama_ditolak(): void
    {
        $lembaga = $this->tenant();
        $faskes = (string) Str::uuid();

        $this->headerCustomerCredit($lembaga, $faskes);

        $this->assertDitolak(
            fn () => $this->headerCustomerCredit($lembaga, $faskes),
            'unik'
        );
    }

    public function test_no_referensi_kembar_dalam_tenant_sama_ditolak(): void
    {
        $lembaga = $this->tenant();

        DB::table('customer_credit')->insert([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $lembaga,
            'no_referensi' => 'INV-2026-001',
            'saldo' => '0.00',
            'status' => 'aktif',
        ]);

        $this->assertDitolak(
            fn () => DB::table('customer_credit')->insert([
                'id' => (string) Str::uuid(),
                'lembaga_id' => $lembaga,
                'no_referensi' => 'INV-2026-001',
                'saldo' => '0.00',
                'status' => 'aktif',
            ]),
            'unik'
        );
    }

    public function test_pelanggan_tanpa_identitas_boleh_berdiri_lebih_dari_satu(): void
    {
        // NULL pada unique index tidak dianggap sama dengan NULL, sehingga
        // beberapa dana "belum teridentifikasi" boleh berdiri berdampingan.
        $lembaga = $this->tenant();

        $this->headerCustomerCredit($lembaga, null, '10.00', 'belum_teridentifikasi');
        $this->headerCustomerCredit($lembaga, null, '20.00', 'belum_teridentifikasi');

        $this->assertSame(2, DB::table('customer_credit')->where('lembaga_id', $lembaga)->count());
    }

    // ─── Batas yang ditegakkan aplikasi, bukan database ───────────────────

    public function test_kecocokan_tenant_antara_mutasi_dan_jurnal_bukan_jaminan_database(): void
    {
        // Karakterisasi batas: FK hanya memastikan id induk ada. Mutasi
        // tenant A yang menunjuk jurnal tenant B **diterima** database —
        // kecocokan tenant adalah tanggung jawab transaksi aplikasi pada C.1B.
        $tenantA = $this->tenant('Tenant A');
        $tenantB = $this->tenant('Tenant B');

        $header = $this->headerCustomerCredit($tenantA);
        $jurnalTenantB = $this->jurnal($tenantB, $this->coa($tenantB));

        $this->mutasi($tenantA, $header, $jurnalTenantB, [
            'idempotency_key' => 'cc:lintas-tenant',
        ]);

        $this->assertSame(1, DB::table('customer_credit_mutation')->count());
    }

    public function test_reservasi_pending_tidak_mengubah_saldo_pelanggan(): void
    {
        // Option A: pending tidak mereservasi saldo. Jaminan ini berasal
        // dari tidak adanya trigger di database — reservasi dan saldo
        // adalah tabel terpisah tanpa penulisan otomatis.
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga, null, '100.00');

        $this->reservasi($lembaga, $header, ['nominal' => '50.00', 'status' => 'menunggu']);

        $this->assertSame('100.00', (string) DB::table('customer_credit')->where('id', $header)->value('saldo'));
        $this->assertSame(0, DB::table('customer_credit_mutation')->count());
    }

    // ─── Helper ───────────────────────────────────────────────────────────

    /**
     * Buktikan database menolak operasi, lalu periksa kode kesalahannya.
     *
     * Aksi dibungkus transaksi **bersarang** (savepoint) supaya pada
     * PostgreSQL kegagalan satu pernyataan tidak membatalkan transaksi
     * luar yang dipakai `RefreshDatabase`.
     *
     * @param  callable(): mixed  $aksi
     */
    private function assertDitolak(callable $aksi, string $kategori): void
    {
        try {
            DB::transaction($aksi);
        } catch (QueryException $e) {
            $this->assertKodeKesalahan($e, $kategori);

            return;
        }

        $this->fail("Database seharusnya menolak operasi berkategori '{$kategori}'.");
    }

    private function assertKodeKesalahan(QueryException $e, string $kategori): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $kode = (int) ($e->errorInfo[1] ?? 0);

            $harapan = match ($kategori) {
                'check' => 3819,
                'fk_tidak_ada' => 1452,
                'fk_terpakai' => 1451,
                'unik' => 1062,
                'not_null' => 1048,
                default => throw new InvalidArgumentException("Kategori tidak dikenal: {$kategori}"),
            };

            $this->assertSame(
                $harapan,
                $kode,
                "Kode error MySQL tidak sesuai. Pesan: {$e->getMessage()}"
            );

            return;
        }

        $sqlstate = (string) $e->getCode();

        $harapan = match ($kategori) {
            'check' => ['23514'],
            'fk_tidak_ada', 'fk_terpakai' => ['23503'],
            'unik' => ['23505'],
            'not_null' => ['23502'],
            default => throw new InvalidArgumentException("Kategori tidak dikenal: {$kategori}"),
        };

        $this->assertContains(
            $sqlstate,
            $harapan,
            "SQLSTATE PostgreSQL tidak sesuai. Pesan: {$e->getMessage()}"
        );
    }
}
