<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\CustomerCreditFixtures;
use Tests\TestCase;

/**
 * Batch C.1B-M — pemetaan akun kendali customer credit (M-12).
 *
 * M-12 menambahkan satu kolom pemetaan pada `lembaga`:
 * `customer_credit_liability_coa_id` → `coa(id)` dengan `ON DELETE RESTRICT`.
 *
 * Yang dijamin di sini:
 *
 * - Pemetaan bersifat **eksplisit** — migrasi tidak pernah mengisi kolom
 *   ini sendiri, dan tidak ada fallback ke akun lain (mis. 2106 atau 2109).
 * - Satu tenant punya **tepat satu** akun kendali.
 * - COA yang sudah dipetakan tidak boleh dihapus.
 * - Kecocokan tenant antara pemetaan dan COA adalah **tanggung jawab
 *   aplikasi**, bukan foreign key — FK hanya memastikan `coa.id` ada.
 */
class CustomerCreditCoaMappingTest extends TestCase
{
    use CustomerCreditFixtures;
    use RefreshDatabase;

    public function test_kolom_pemetaan_ada_dan_kosong_untuk_semua_tenant(): void
    {
        $lembaga = $this->tenant();

        $this->assertNull(
            DB::table('lembaga')->where('id', $lembaga)->value('customer_credit_liability_coa_id'),
            'Migrasi tidak boleh memetakan akun kendali secara otomatis.'
        );
    }

    public function test_pemetaan_ke_coa_yang_ada_diterima(): void
    {
        $lembaga = $this->tenant();
        $coa = $this->coa($lembaga);

        DB::table('lembaga')->where('id', $lembaga)->update([
            'customer_credit_liability_coa_id' => $coa,
        ]);

        $this->assertSame(
            $coa,
            DB::table('lembaga')->where('id', $lembaga)->value('customer_credit_liability_coa_id')
        );
    }

    public function test_pemetaan_ke_coa_yang_tidak_ada_ditolak(): void
    {
        $lembaga = $this->tenant();

        $this->expectException(QueryException::class);

        DB::table('lembaga')->where('id', $lembaga)->update([
            'customer_credit_liability_coa_id' => (string) Str::uuid(),
        ]);
    }

    public function test_pemetaan_kosong_boleh_diisi_kembali(): void
    {
        $lembaga = $this->tenant();
        $coa = $this->coa($lembaga);

        DB::table('lembaga')->where('id', $lembaga)->update([
            'customer_credit_liability_coa_id' => $coa,
        ]);
        DB::table('lembaga')->where('id', $lembaga)->update([
            'customer_credit_liability_coa_id' => null,
        ]);

        $this->assertNull(
            DB::table('lembaga')->where('id', $lembaga)->value('customer_credit_liability_coa_id')
        );
    }

    public function test_satu_tenant_hanya_punya_satu_akun_kendali(): void
    {
        $lembaga = $this->tenant();
        $coaA = $this->coa($lembaga, '2108');
        $coaB = $this->coa($lembaga, '2109');

        DB::table('lembaga')->where('id', $lembaga)->update([
            'customer_credit_liability_coa_id' => $coaA,
        ]);

        // Memetakan ulang menggantikan pemetaan lama — bukan menambah
        // akun kendali kedua untuk tenant yang sama.
        DB::table('lembaga')->where('id', $lembaga)->update([
            'customer_credit_liability_coa_id' => $coaB,
        ]);

        $pemetaan = DB::table('lembaga')
            ->where('id', $lembaga)
            ->whereNotNull('customer_credit_liability_coa_id')
            ->pluck('customer_credit_liability_coa_id')
            ->all();

        $this->assertSame([$coaB], $pemetaan);
    }

    public function test_tiap_tenant_bisa_punya_akun_kendali_sendiri_dengan_kode_yang_sama(): void
    {
        // `coa` punya UNIQUE (lembaga_id, kode) — kode 2108 boleh dipakai
        // satu tenant per tenant, bukan satu tenant untuk seluruh sistem.
        $tenantA = $this->tenant('Tenant A');
        $tenantB = $this->tenant('Tenant B');

        $coaA = $this->coa($tenantA, '2108');
        $coaB = $this->coa($tenantB, '2108');

        DB::table('lembaga')->where('id', $tenantA)->update(['customer_credit_liability_coa_id' => $coaA]);
        DB::table('lembaga')->where('id', $tenantB)->update(['customer_credit_liability_coa_id' => $coaB]);

        $this->assertNotSame($coaA, $coaB);
        $this->assertSame(2, DB::table('coa')->where('kode', '2108')->count());
    }

    public function test_tenant_tanpa_pemetaan_tidak_diberi_fallback(): void
    {
        // Tenant yang belum memetakan akun kendali harus tetap kosong.
        // Tidak boleh ada akun lain yang diam-diam dipakai sebagai ganti.
        $tenantA = $this->tenant('Tenant A');
        $tenantB = $this->tenant('Tenant B');

        $coaA = $this->coa($tenantA, '2108');

        DB::table('lembaga')->where('id', $tenantA)->update(['customer_credit_liability_coa_id' => $coaA]);

        $this->assertNull(
            DB::table('lembaga')->where('id', $tenantB)->value('customer_credit_liability_coa_id'),
            'Tenant tanpa pemetaan tidak boleh mewarisi akun kendali tenant lain.'
        );
    }

    public function test_kode_2108_memiliki_profil_akun_kendali_yang_disetujui(): void
    {
        // Kandidat akun yang disetujui Product Owner:
        // kode 2108 / "Kewajiban Kredit Pelanggan" / kewajiban_lancar / kredit.
        // Fixture ini disposable — bukan COA operasional.
        $lembaga = $this->tenant();
        $coa = $this->coa($lembaga, '2108', 'Kewajiban Kredit Pelanggan', 'kewajiban_lancar', 'kredit');

        $baris = DB::table('coa')->where('id', $coa)->first();

        $this->assertSame('2108', $baris->kode);
        $this->assertSame('Kewajiban Kredit Pelanggan', $baris->nama);
        $this->assertSame('kewajiban_lancar', $baris->jenis);
        $this->assertSame('kredit', $baris->kelompok);
    }

    public function test_coa_yang_sudah_dipetakan_tidak_bisa_dihapus(): void
    {
        $lembaga = $this->tenant();
        $coa = $this->coa($lembaga);

        DB::table('lembaga')->where('id', $lembaga)->update(['customer_credit_liability_coa_id' => $coa]);

        $this->expectException(QueryException::class);

        DB::table('coa')->where('id', $coa)->delete();
    }

    public function test_coa_yang_belum_dipetakan_tetap_boleh_dihapus(): void
    {
        $lembaga = $this->tenant();
        $coa = $this->coa($lembaga);

        DB::table('coa')->where('id', $coa)->delete();

        $this->assertSame(0, DB::table('coa')->where('id', $coa)->count());
    }

    public function test_kecocokan_tenant_antara_pemetaan_dan_coa_bukan_jaminan_database(): void
    {
        // Karakterisasi batas: FK ke `coa` hanya memastikan `coa.id` ada.
        // Memetakan COA milik tenant lain **diterima** database — mesin
        // tidak bisa membandingkan `lembaga_id` milik dua tabel. Validasi
        // tenant adalah tanggung jawab aplikasi (C.1B).
        $tenantA = $this->tenant('Tenant A');
        $tenantB = $this->tenant('Tenant B');

        $coaTenantB = $this->coa($tenantB);

        DB::table('lembaga')->where('id', $tenantA)->update([
            'customer_credit_liability_coa_id' => $coaTenantB,
        ]);

        $this->assertSame(
            $coaTenantB,
            DB::table('lembaga')->where('id', $tenantA)->value('customer_credit_liability_coa_id')
        );
    }
}
