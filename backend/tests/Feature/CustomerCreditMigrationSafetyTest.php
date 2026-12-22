<?php

namespace Tests\Feature;

use App\Exceptions\CustomerCreditRollbackException;
use App\Services\Keuangan\CustomerCreditRollbackGuard;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\CustomerCreditFixtures;
use Tests\TestCase;

/**
 * Batch C.1B-M — keamanan migrasi dan rollback M-7 / M-12.
 *
 * Pengujian ini **tidak** memakai `RefreshDatabase`: ia memanipulasi
 * skema secara nyata (rollback, pembuatan ulang, pemulihan dari
 * kegagalan sebagian). Karena itu kelas ini tidak dibungkus transaksi
 * dan harus mengembalikan skema ke kondisi utuh sendiri.
 *
 * Yang dibuktikan:
 *
 * - Pembuatan skema dari nol berhasil dan tercatat di tabel `migrations`.
 * - Rollback bersih membongkar M-7 dan M-12 sekaligus, tanpa menyentuh
 *   data keuangan yang sudah ada.
 * - Rollback **ditolak sebelum DDL apa pun** bila sudah ada bukti
 *   keuangan: mutasi, reservasi, saldo pelanggan, atau pemetaan COA.
 * - Penolakan rollback tidak mengubah skema maupun data — dibuktikan lewat
 *   sidik jari skema sebelum dan sesudah.
 * - `up()` dapat dijalankan ulang tanpa menggandakan constraint, dan
 *   dapat melanjutkan setelah kegagalan sebagian.
 */
class CustomerCreditMigrationSafetyTest extends TestCase
{
    use CustomerCreditFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        // Pastikan M-7 dan M-12 terpasang sebelum pengujian.
        Artisan::call('migrate', ['--force' => true]);
        $this->bersihkanBarisDibuat();
    }

    protected function tearDown(): void
    {
        $this->bersihkanBarisDibuat();

        // Pulihkan skema apa pun yang sempat dibongkar.
        Artisan::call('migrate', ['--force' => true]);

        parent::tearDown();
    }

    // ─── Pembuatan skema ──────────────────────────────────────────────────

    public function test_m7_dan_m12_tercatat_di_tabel_migrations(): void
    {
        $tercatat = DB::table('migrations')
            ->whereIn('migration', [
                CustomerCreditRollbackGuard::MIGRASI_M7,
                CustomerCreditRollbackGuard::MIGRASI_M12,
            ])
            ->pluck('migration')
            ->all();

        sort($tercatat);

        $this->assertSame([
            CustomerCreditRollbackGuard::MIGRASI_M7,
            CustomerCreditRollbackGuard::MIGRASI_M12,
        ], $tercatat);
    }

    public function test_skema_lengkap_terpasang_setelah_migrasi(): void
    {
        $this->assertTrue(Schema::hasTable('customer_credit'));
        $this->assertTrue(Schema::hasTable('customer_credit_mutation'));
        $this->assertTrue(Schema::hasTable('customer_credit_reservation'));
        $this->assertTrue(Schema::hasColumn('lembaga', CustomerCreditRollbackGuard::KOLOM_PEMETAAN));
    }

    // ─── Rollback bersih ──────────────────────────────────────────────────

    public function test_rollback_bersih_membongkar_tabel_dan_kolom_pemetaan(): void
    {
        $jurnal = $this->buatJurnal();

        $jurnalSebelum = (int) DB::table('jurnal_umum')->count();
        $counterSebelum = $this->sidikJariCounter();

        $kode = $this->rollbackCustomerCredit();

        $this->assertSame(0, $kode);
        $this->assertFalse(Schema::hasTable('customer_credit'));
        $this->assertFalse(Schema::hasTable('customer_credit_mutation'));
        $this->assertFalse(Schema::hasTable('customer_credit_reservation'));
        $this->assertFalse(Schema::hasColumn('lembaga', CustomerCreditRollbackGuard::KOLOM_PEMETAAN));

        // Data keuangan yang sudah ada tidak boleh ikut hilang.
        $this->assertSame($jurnalSebelum, (int) DB::table('jurnal_umum')->count());
        $this->assertTrue(DB::table('jurnal_umum')->where('id', $jurnal)->exists());
        $this->assertSame($counterSebelum, $this->sidikJariCounter());
    }

    public function test_rollback_bersih_menghapus_catatan_migrasi(): void
    {
        $this->rollbackCustomerCredit();

        $sisa = DB::table('migrations')
            ->whereIn('migration', [
                CustomerCreditRollbackGuard::MIGRASI_M7,
                CustomerCreditRollbackGuard::MIGRASI_M12,
            ])
            ->count();

        $this->assertSame(0, $sisa);
    }

    // ─── Rollback ditolak ─────────────────────────────────────────────────

    public function test_rollback_ditolak_bila_sudah_ada_mutasi(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));
        $this->mutasi($lembaga, $header, $jurnal);

        $this->assertRollbackDitolak();

        $this->assertTrue(Schema::hasTable('customer_credit_mutation'));
        $this->assertSame(1, DB::table('customer_credit_mutation')->count());
    }

    public function test_rollback_ditolak_bila_sudah_ada_reservasi(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $this->reservasi($lembaga, $header);

        $this->assertRollbackDitolak();

        $this->assertTrue(Schema::hasTable('customer_credit_reservation'));
        $this->assertSame(1, DB::table('customer_credit_reservation')->count());
    }

    public function test_rollback_ditolak_bila_sudah_ada_saldo_pelanggan(): void
    {
        $lembaga = $this->tenant();
        $this->headerCustomerCredit($lembaga, null, '10.00');

        $this->assertRollbackDitolak();

        $this->assertTrue(Schema::hasTable('customer_credit'));
        $this->assertSame(1, DB::table('customer_credit')->count());
    }

    public function test_rollback_ditolak_bila_sudah_ada_pemetaan_coa(): void
    {
        $lembaga = $this->tenant();
        $coa = $this->coa($lembaga);

        DB::table('lembaga')->where('id', $lembaga)->update([
            CustomerCreditRollbackGuard::KOLOM_PEMETAAN => $coa,
        ]);

        $this->assertRollbackDitolak();

        $this->assertTrue(Schema::hasColumn('lembaga', CustomerCreditRollbackGuard::KOLOM_PEMETAAN));
        $this->assertSame(
            $coa,
            DB::table('lembaga')->where('id', $lembaga)->value(CustomerCreditRollbackGuard::KOLOM_PEMETAAN)
        );
    }

    public function test_penolakan_rollback_tidak_mengubah_skema_maupun_data(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));
        $this->mutasi($lembaga, $header, $jurnal);

        $skemaSebelum = $this->sidikJariSkema();
        $dataSebelum = [
            'mutasi' => DB::table('customer_credit_mutation')->count(),
            'jurnal' => DB::table('jurnal_umum')->count(),
            'coa' => DB::table('coa')->count(),
            'lembaga' => DB::table('lembaga')->count(),
        ];

        $this->assertRollbackDitolak();

        $this->assertSame($skemaSebelum, $this->sidikJariSkema(), 'Skema berubah meski rollback ditolak.');
        $this->assertSame($dataSebelum['mutasi'], DB::table('customer_credit_mutation')->count());
        $this->assertSame($dataSebelum['jurnal'], DB::table('jurnal_umum')->count());
        $this->assertSame($dataSebelum['coa'], DB::table('coa')->count());
        $this->assertSame($dataSebelum['lembaga'], DB::table('lembaga')->count());
    }

    public function test_penjaga_menolak_rollback_langsung_saat_ada_bukti_keuangan(): void
    {
        $lembaga = $this->tenant();
        $header = $this->headerCustomerCredit($lembaga);
        $jurnal = $this->jurnal($lembaga, $this->coa($lembaga));
        $this->mutasi($lembaga, $header, $jurnal);

        try {
            CustomerCreditRollbackGuard::assertRollbackAman();
        } catch (CustomerCreditRollbackException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
            $this->assertStringContainsString('mutasi', $e->getMessage());

            return;
        }

        $this->fail('Penjaga seharusnya menolak rollback.');
    }

    public function test_penjaga_meloloskan_rollback_bila_belum_ada_bukti_keuangan(): void
    {
        CustomerCreditRollbackGuard::assertRollbackAman();

        $this->assertSame([], CustomerCreditRollbackGuard::periksa()['blokir']);
    }

    // ─── Ketahanan migrasi ────────────────────────────────────────────────

    public function test_migrasi_dijalankan_ulang_tidak_menggandakan_constraint(): void
    {
        Artisan::call('migrate', ['--force' => true]);
        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame(3, $this->jumlahForeignKey('customer_credit_mutation'));
        $this->assertSame(3, $this->jumlahForeignKey('customer_credit_reservation'));
        $this->assertSame(1, $this->jumlahForeignKey('customer_credit'));
        $this->assertSame(1, $this->jumlahForeignKey('lembaga'));
    }

    public function test_migrasi_dapat_melanjutkan_setelah_kegagalan_sebagian(): void
    {
        // Simulasikan DDL MySQL yang gagal di tengah: tabel mutasi hilang,
        // sementara tabel header sudah ada. Catatan migrasi juga dihapus
        // supaya M-7 dijalankan ulang.
        Schema::drop('customer_credit_mutation');

        DB::table('migrations')->where('migration', CustomerCreditRollbackGuard::MIGRASI_M7)->delete();

        Artisan::call('migrate', ['--force' => true]);

        $this->assertTrue(Schema::hasTable('customer_credit_mutation'));
        $this->assertSame(3, $this->jumlahForeignKey('customer_credit_mutation'));
        $this->assertSame(1, $this->jumlahForeignKey('customer_credit'));
        $this->assertSame(
            1,
            DB::table('migrations')->where('migration', CustomerCreditRollbackGuard::MIGRASI_M7)->count()
        );
    }

    public function test_data_keuangan_yang_lama_tetap_utuh_setelah_migrasi_ulang(): void
    {
        $jurnal = $this->buatJurnal();

        $jurnalSebelum = (int) DB::table('jurnal_umum')->count();
        $detailSebelum = (int) DB::table('jurnal_umum_detail')->count();

        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame($jurnalSebelum, (int) DB::table('jurnal_umum')->count());
        $this->assertSame($detailSebelum, (int) DB::table('jurnal_umum_detail')->count());
        $this->assertTrue(DB::table('jurnal_umum')->where('id', $jurnal)->exists());
    }

    public function test_counter_nomor_jurnal_tidak_berubah_akibat_migrasi_customer_credit(): void
    {
        $sebelum = $this->sidikJariCounter();

        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame($sebelum, $this->sidikJariCounter());
    }

    // ─── Helper ───────────────────────────────────────────────────────────

    /**
     * Jalankan rollback **hanya** untuk M-12 dan M-7.
     *
     * `migrate:rollback --step=N` memilih N migrasi terakhir yang
     * terpasang, bukan dua migrasi terakhir yang bermuatan. Sejak M-15 dan
     * M-16 ditambahkan, `--step=2` membongkar kedua migrasi itu —
     * bukan M-7 dan M-12 yang jadi sasaran test ini.
     *
     * Solusinya: batasi `paths` pada berkas M-12 dan M-7, lalu hitung
     * `step` sehingga rentang rollback mencakup M-12 sampai M-7.
     * Migrasi lain yang berada di rentang itu dilewati oleh Laravel
     * ("Migration not found") sehingga tidak ikut ter-`down`.
     */
    private function rollbackCustomerCredit(): int
    {
        $pathM12 = 'database/migrations/'.CustomerCreditRollbackGuard::MIGRASI_M12.'.php';
        $pathM7 = 'database/migrations/'.CustomerCreditRollbackGuard::MIGRASI_M7.'.php';

        return Artisan::call('migrate:rollback', [
            '--path' => [$pathM12, $pathM7],
            '--step' => $this->langkahRollbackCustomerCredit(),
            '--force' => true,
        ]);
    }

    /**
     * Jumlah migrasi yang harus dilepas agar M-7 ikut ter-rollback.
     *
     * Urutan rollback Laravel: batch menurun, id menurun. Jadi M-7 adalah
     * elemen ke-(posisi + 1) dari depan. Migrasi yang lebih baru (M-12,
     * M-15, M-16, ...) ikut masuk rentang, tapi tidak akan dieksekusi
     * karena berkas-nya tidak ada di `paths`.
     */
    private function langkahRollbackCustomerCredit(): int
    {
        $urut = DB::table('migrations')
            ->orderBy('batch', 'desc')
            ->orderBy('id', 'desc')
            ->pluck('migration')
            ->all();

        $posisi = array_search(CustomerCreditRollbackGuard::MIGRASI_M7, $urut, true);

        return $posisi === false ? count($urut) : $posisi + 1;
    }

    /**
     * Jalankan rollback M-12 dan M-7 dan buktikan bahwa rollback
     * ditolak, tanpa mengubah apa pun.
     */
    private function assertRollbackDitolak(): void
    {
        try {
            $this->rollbackCustomerCredit();
        } catch (CustomerCreditRollbackException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());

            return;
        }

        $this->fail('Rollback seharusnya ditolak karena sudah ada bukti keuangan.');
    }

    /**
     * Buat satu jurnal beserta detailnya.
     */
    private function buatJurnal(): string
    {
        $lembaga = $this->tenant();
        $coa = $this->coa($lembaga, '2108', 'Kewajiban Kredit Pelanggan', 'kewajiban_lancar', 'kredit');

        return $this->jurnal($lembaga, $coa);
    }

    /**
     * Sidik jari skema: seluruh tabel beserta kolomnya.
     *
     * @return array<string, list<string>>
     */
    private function sidikJariSkema(): array
    {
        $sidik = [];

        foreach (DB::select($this->sqlDaftarTabel()) as $baris) {
            $tabel = (string) $baris->nama;

            $kolom = DB::select(
                'SELECT column_name AS nama FROM information_schema.columns
                 WHERE table_schema = '.$this->sqlSkema().' AND table_name = ? ORDER BY column_name',
                [$tabel]
            );

            $sidik[$tabel] = array_map(fn ($k): string => (string) $k->nama, $kolom);
        }

        ksort($sidik);

        return $sidik;
    }

    /**
     * Sidik jari counter penomoran jurnal.
     *
     * @return array{baris: int, terpakai: int, maks: int}
     */
    private function sidikJariCounter(): array
    {
        if (! Schema::hasTable('jurnal_nomor_urut')) {
            return ['baris' => 0, 'terpakai' => 0, 'maks' => 0];
        }

        return [
            'baris' => (int) DB::table('jurnal_nomor_urut')->count(),
            'terpakai' => (int) DB::table('jurnal_nomor_urut')->where('nomor_urut', '>', 0)->count(),
            'maks' => (int) (DB::table('jurnal_nomor_urut')->max('nomor_urut') ?? 0),
        ];
    }

    private function jumlahForeignKey(string $tabel): int
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            return (int) DB::selectOne(
                'SELECT COUNT(*) AS jml FROM information_schema.TABLE_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = \'FOREIGN KEY\'',
                [$tabel]
            )->jml;
        }

        return (int) DB::selectOne(
            'SELECT COUNT(*) AS jml FROM pg_constraint
             WHERE contype = \'f\' AND conrelid = ?::regclass',
            [$tabel]
        )->jml;
    }

    private function sqlDaftarTabel(): string
    {
        return 'SELECT table_name AS nama FROM information_schema.tables
                WHERE table_schema = '.$this->sqlSkema().' ORDER BY table_name';
    }

    private function sqlSkema(): string
    {
        return DB::connection()->getDriverName() === 'mysql' ? 'DATABASE()' : 'current_schema()';
    }
}
