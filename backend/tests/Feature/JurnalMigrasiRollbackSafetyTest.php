<?php

namespace Tests\Feature;

use App\Exceptions\JurnalNomorException;
use App\Exceptions\JurnalRollbackException;
use App\Services\Keuangan\JurnalMigrationStage;
use App\Services\Keuangan\JurnalNomorService;
use App\Services\Keuangan\JurnalRollbackGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

/**
 * Batch B.1 — B1-01 dan B1-02.
 *
 * Test ini memanipulasi skema, sehingga **tidak** memakai `RefreshDatabase`
 * dan **tidak** menyentuh database uji utama. Semua DDL dijalankan pada
 * database uji terpisah (disposable) yang dibuat otomatis oleh test ini:
 *
 * - `erp_akreditasi_faskes_batch_b1_harness_mysql`
 * - `erp_akreditasi_faskes_batch_b1_harness_pgsql`
 *
 * Nama database dapat ditimpa lewat env `B1_HARNESS_DATABASE`, dan
 * engine dapat dipilih lewat env `B1_HARNESS_DRIVER`. Dengan begitu test
 * yang sama dapat dijalankan pada MySQL maupun PostgreSQL.
 *
 * Yang diuji:
 *
 * B1-01 — urutan eksekusi tahap migrasi, penolakan urutan salah, kode
 *         tenant hanya boleh ditetapkan setelah kolomnya ada, dan kode
 *         baru tidak boleh menerbitkan jurnal pada skema belum lengkap.
 *
 * B1-02 — enam skenario rollback, termasuk pembuktian bahwa rollback
 *         yang ditolak **tidak mengubah skema, indeks, pelacakan migrasi,
 *         nilai counter, maupun data jurnal**.
 */
class JurnalMigrasiRollbackSafetyTest extends TestCase
{
    private const KONEKSI = 'b1_harness';

    private string $defaultAwal;

    /**
     * Database uji terpisah hanya perlu dibuat dan dimigrasi sekali.
     */
    private static bool $sudahDiSiapkan = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->defaultAwal = (string) config('database.default');
        $this->siapkanHarness();
        $this->bersihkanData();
    }

    protected function tearDown(): void
    {
        config(['database.default' => $this->defaultAwal]);
        DB::purge(self::KONEKSI);

        parent::tearDown();
    }

    // ─── Harness ──────────────────────────────────────────────────────────

    private function siapkanHarness(): void
    {
        $awal = config('database.connections.'.$this->defaultAwal);
        $driver = (string) (getenv('B1_HARNESS_DRIVER') ?: $awal['driver']);
        $nama = (string) (getenv('B1_HARNESS_DATABASE') ?: 'erp_akreditasi_faskes_batch_b1_harness_'.$driver);

        if (! preg_match('/^[a-z0-9_]+$/', $nama)) {
            throw new \RuntimeException('Nama database harness tidak valid.');
        }

        $this->buatDatabase($driver, $awal, $nama);

        config([
            'database.connections.'.self::KONEKSI => array_merge($awal, [
                'driver' => $driver,
                'database' => $nama,
                'name' => self::KONEKSI,
            ]),
            'database.default' => self::KONEKSI,
        ]);

        DB::purge(self::KONEKSI);

        if (! self::$sudahDiSiapkan) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            self::$sudahDiSiapkan = true;
        }
    }

    /**
     * @param  array<string, mixed>  $awal
     */
    private function buatDatabase(string $driver, array $awal, string $nama): void
    {
        if ($driver === 'mysql') {
            $pdo = new PDO(
                'mysql:host='.$awal['host'].';port='.$awal['port'],
                $awal['username'],
                $awal['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$nama}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

            return;
        }

        $pdo = new PDO(
            'pgsql:host='.$awal['host'].';port='.$awal['port'].';dbname=postgres',
            $awal['username'],
            $awal['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $cek = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $cek->execute([$nama]);

        if (! $cek->fetch()) {
            $pdo->exec('CREATE DATABASE "'.$nama.'"');
        }
    }

    /**
     * Kosongkan data uji tanpa menyentuh skema.
     *
     * Setiap test dimulai dari kondisi data yang bersih supaya rollback
     * pada tahap prasyarat selalu punya dasar yang sama: tidak ada bukti
     * penerbitan yang tersisa dari test sebelumnya.
     */
    private function bersihkanData(): void
    {
        if (Schema::hasTable('jurnal_umum_detail')) {
            $this->truncate('jurnal_umum_detail');
        }

        if (Schema::hasTable('jurnal_umum')) {
            $this->truncate('jurnal_umum');
        }

        if (Schema::hasTable('jurnal_nomor_urut')) {
            // Baris counter dilindungi trigger agar tidak bisa dihapus —
            // jadi harus dikosongkan lewat TRUNCATE, yang tidak
            // memicu trigger baris.
            $this->truncate('jurnal_nomor_urut');
        }

        if (Schema::hasTable('audit_trail')) {
            DB::table('audit_trail')->delete();
        }

        if (Schema::hasTable('lembaga')) {
            // Hanya tenant yang dibuat harness ini yang dihapus. Data
            // referensi lain (mis. master biaya per jenis faskes) milik
            // tenant bawaan migrasi dan tidak boleh ikut terhapus.
            DB::table('lembaga')->where('nama', 'like', 'Harness %')->delete();
        }
    }

    private function truncate(string $tabel): void
    {
        if ($this->driver() === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS = 0');
            DB::statement('TRUNCATE TABLE `'.$tabel.'`');
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');

            return;
        }

        DB::statement('TRUNCATE TABLE "'.$tabel.'" CASCADE');
    }

    // ─── Helper migrasi ───────────────────────────────────────────────────

    /**
     * Pasang seluruh tahap penomoran (melewati tahap yang sudah terpasang).
     */
    private function pasangSemuaTahap(): void
    {
        foreach (JurnalMigrationStage::urutan() as $tahap) {
            if ($this->terpasang(JurnalMigrationStage::namaMigrasi($tahap))) {
                continue;
            }

            JurnalMigrationStage::jalankan($tahap);
        }
    }

    /**
     * Kembalikan database uji ke kondisi sebelum migrasi penomoran.
     *
     * Memakai perintah rollback sungguhan supaya jalur yang diuji adalah
     * jalur yang dipakai operator.
     */
    private function pasangUlangKePrasyarat(): void
    {
        $this->pasangSemuaTahap();

        Artisan::call('migrate:rollback', ['--step' => $this->langkahRollbackStage(), '--force' => true]);
    }

    /**
     * Banyak baris `migrations` yang harus dibatalkan agar seluruh tahap
     * penomoran jurnal ikut ter-bongkar.
     *
     * `migrate:rollback --step=N` menghitung N **baris terakhir** pada
     * tabel `migrations` (urutan batch lalu nama), bukan N tahap penomoran.
     * Karena itu nilainya harus dihitung, bukan ditulis tetap: migrasi yang
     * lebih baru dari tahap penomoran ikut bergeser posisi dan membuat
     * hitungan tetap melewatkan tahap yang seharusnya dibongkar.
     */
    private function langkahRollbackStage(): int
    {
        $namaStage = array_map(
            static fn (string $tahap): string => JurnalMigrationStage::namaMigrasi($tahap),
            JurnalMigrationStage::urutan()
        );

        // Urutan ini harus sama dengan `MigrationRepository::getMigrations()`.
        $baris = DB::table('migrations')
            ->orderBy('batch', 'desc')
            ->orderBy('migration', 'desc')
            ->get();

        $terakhir = -1;

        foreach ($baris as $posisi => $satu) {
            if (in_array((string) $satu->migration, $namaStage, true)) {
                $terakhir = $posisi;
            }
        }

        if ($terakhir < 0) {
            throw new \RuntimeException('Tidak ada tahap penomoran jurnal yang tercatat di tabel migrations.');
        }

        return $terakhir + 1;
    }

    private function terpasang(string $namaMigrasi): bool
    {
        return DB::table('migrations')->where('migration', $namaMigrasi)->exists();
    }

    private function buatTenant(string $kode = 'AAA'): string
    {
        $id = (string) Str::uuid();

        DB::table('lembaga')->insert([
            'id' => $id,
            'nama' => 'Harness '.$kode,
            'kode_penomoran_jurnal' => $kode,
        ]);

        return $id;
    }

    private function buatJurnal(string $lembagaId, string $nomor): void
    {
        DB::table('jurnal_umum')->insert([
            'id' => (string) Str::uuid(),
            'nomor' => $nomor,
            'tanggal' => '2026-03-10',
            'keterangan' => 'Jurnal harness',
            'total_debit' => 1000,
            'total_kredit' => 1000,
            'dibuat_oleh' => null,
            'lembaga_id' => $lembagaId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Jalankan perintah rollback dan tangkap penolakan.
     *
     * @param  array<string, mixed>  $parameter
     */
    private function rollbackDitolak(array $parameter): ?JurnalRollbackException
    {
        try {
            Artisan::call('migrate:rollback', $parameter);
        } catch (JurnalRollbackException $e) {
            return $e;
        }

        return null;
    }

    // ─── Sidik jari ───────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function sidikJari(): array
    {
        $skema = $this->sidikSkema();
        $indeks = $this->sidikIndeks();

        $migrasi = DB::table('migrations')->orderBy('migration')->get()
            ->map(fn ($row) => (string) $row->migration.':'.$row->batch)->all();

        $counter = Schema::hasTable('jurnal_nomor_urut')
            ? DB::table('jurnal_nomor_urut')->orderBy('id')->get()
                ->map(fn ($row) => implode('|', (array) $row))->all()
            : [];

        $jurnal = DB::table('jurnal_umum')->orderBy('id')->get()
            ->map(fn ($row) => md5(implode('|', (array) $row)))->all();

        return [
            'skema' => md5(json_encode($skema)),
            'indeks' => md5(json_encode($indeks)),
            'migrasi' => md5(json_encode($migrasi)),
            'counter' => md5(json_encode($counter)),
            'jurnal' => md5(json_encode($jurnal)),
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function sidikSkema(): array
    {
        $skemaSkema = $this->driver() === 'mysql' ? 'DATABASE()' : 'current_schema()';

        $tabel = DB::select(
            'SELECT table_name AS name FROM information_schema.tables
             WHERE table_schema = '.$skemaSkema.' ORDER BY table_name'
        );

        $hasil = [];

        foreach ($tabel as $t) {
            $nama = (string) ($t->name ?? $t->TABLE_NAME);
            $kolom = DB::select(
                'SELECT column_name AS name, data_type AS type FROM information_schema.columns
                 WHERE table_name = ? AND table_schema = '.$skemaSkema.' ORDER BY column_name',
                [$nama]
            );
            $hasil[$nama] = collect($kolom)
                ->map(fn ($k) => (string) ($k->name ?? $k->COLUMN_NAME).':'.(string) ($k->type ?? $k->DATA_TYPE))
                ->all();
        }

        return $hasil;
    }

    /**
     * @return list<string>
     */
    private function sidikIndeks(): array
    {
        if ($this->driver() === 'mysql') {
            $rows = DB::select(
                'SELECT TABLE_NAME AS t, INDEX_NAME AS i FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, INDEX_NAME'
            );

            return collect($rows)->map(fn ($r) => $r->t.'.'.$r->i)->all();
        }

        $rows = DB::select(
            'SELECT tablename AS t, indexname AS i FROM pg_indexes
             WHERE schemaname = current_schema() ORDER BY tablename, indexname'
        );

        return collect($rows)->map(fn ($r) => $r->t.'.'.$r->i)->all();
    }

    private function driver(): string
    {
        return (string) DB::connection()->getDriverName();
    }

    private function indexGlobalNomorAda(): bool
    {
        if ($this->driver() === 'mysql') {
            return count(DB::select('SHOW INDEX FROM jurnal_umum WHERE Key_name = ?', ['jurnal_umum_nomor_unique'])) > 0;
        }

        $row = DB::selectOne(
            'SELECT count(*) as jml FROM pg_indexes WHERE tablename = ? AND indexname = ?',
            ['jurnal_umum', 'jurnal_umum_nomor_unique']
        );

        return (int) ($row->jml ?? 0) > 0;
    }

    /**
     * @param  array<string, mixed>  $sidik
     */
    private function assertSidikJariSama(array $sidik, string $pesan): void
    {
        $sesudah = $this->sidikJari();

        $this->assertSame($sidik['skema'], $sesudah['skema'], $pesan.' — skema berubah.');
        $this->assertSame($sidik['indeks'], $sesudah['indeks'], $pesan.' — indeks berubah.');
        $this->assertSame($sidik['migrasi'], $sesudah['migrasi'], $pesan.' — pelacakan migrasi berubah.');
        $this->assertSame($sidik['counter'], $sesudah['counter'], $pesan.' — counter berubah.');
        $this->assertSame($sidik['jurnal'], $sesudah['jurnal'], $pesan.' — data jurnal berubah.');
    }

    // ─── B1-01: urutan eksekusi tahap ─────────────────────────────────────

    public function test_tahap_baru_tidak_boleh_dijalankan_sebelum_prasyaratnya(): void
    {
        $this->pasangUlangKePrasyarat();

        $this->assertFalse(Schema::hasColumn('lembaga', 'kode_penomoran_jurnal'), 'Kondisi awal: kolom kode belum ada.');
        $this->assertFalse(Schema::hasTable('jurnal_nomor_urut'), 'Kondisi awal: tabel counter belum ada.');

        // Melompat ke tahap `unique` harus ditolak karena prasyaratnya belum ada.
        $periksa = JurnalMigrationStage::periksa('unique');

        $this->assertFalse($periksa['siap']);
        $this->assertNotEmpty($periksa['alasan']);

        $kode = Artisan::call('jurnal:migrate:stage', ['action' => 'run', 'tahap' => 'unique']);
        $this->assertSame(1, $kode, 'Perintah operator harus menolak tahap tanpa prasyarat.');

        $this->assertFalse(Schema::hasTable('jurnal_nomor_urut'), 'Tabel counter tidak boleh ikut dibuat.');
    }

    public function test_urutan_tahap_menjalankan_schema_akhir_yang_benar(): void
    {
        $this->pasangUlangKePrasyarat();
        $this->pasangSemuaTahap();

        $this->assertTrue(Schema::hasColumn('lembaga', 'kode_penomoran_jurnal'));
        $this->assertTrue(Schema::hasTable('jurnal_nomor_urut'));
        $this->assertTrue(JurnalMigrationStage::indexAda('jurnal_umum', 'jurnal_umum_lembaga_id_nomor_unique'));
        $this->assertFalse(
            $this->indexGlobalNomorAda(),
            'Unique global pada kolom nomor harus dilepas di tahap contract.'
        );

        foreach (JurnalMigrationStage::urutan() as $tahap) {
            $this->assertTrue(
                $this->terpasang(JurnalMigrationStage::namaMigrasi($tahap)),
                "Migrasi tahap {$tahap} harus tercatat di tabel migrations."
            );
        }
    }

    public function test_penetapan_kode_tenant_gagal_bersih_saat_kolom_belum_ada(): void
    {
        $this->pasangUlangKePrasyarat();

        $this->assertFalse(Schema::hasColumn('lembaga', 'kode_penomoran_jurnal'));

        $idTenant = (string) Str::uuid();
        DB::table('lembaga')->insert(['id' => $idTenant, 'nama' => 'Harness Tanpa Kolom Kode']);

        $kode = Artisan::call('jurnal:kode', ['action' => 'assign', 'lembaga' => $idTenant, 'kode' => 'ZZZ']);

        $this->assertSame(1, $kode, 'Penetapan kode harus gagal dengan pesan yang jelas, bukan galat database.');
        $this->assertFalse(Schema::hasColumn('lembaga', 'kode_penomoran_jurnal'));
        $this->assertTrue(
            DB::table('lembaga')->where('id', $idTenant)->exists(),
            'Penetapan kode yang gagal tidak boleh mengubah data tenant.'
        );
    }

    public function test_kode_baru_tidak_boleh_terbitkan_jurnal_pada_skema_belum_lengkap(): void
    {
        $this->pasangUlangKePrasyarat();

        // Belum ada kolom kode maupun tabel counter.
        $this->expectException(JurnalNomorException::class);

        app(JurnalNomorService::class)->generate(
            (string) Str::uuid(),
            'JU',
            Carbon::parse('2026-03-10')
        );
    }

    public function test_kode_baru_tidak_boleh_terbitkan_jurnal_saat_tabel_counter_belum_ada(): void
    {
        $this->pasangUlangKePrasyarat();

        // Hanya tahap kode_tenant yang terpasang: kolom ada, counter belum.
        JurnalMigrationStage::jalankan('kode_tenant');

        $tenantId = $this->buatTenant('BBB');

        $this->expectException(JurnalNomorException::class);
        $this->expectExceptionMessage('jurnal_nomor_urut');

        app(JurnalNomorService::class)->generate($tenantId, 'JU', Carbon::parse('2026-03-10'));
    }

    public function test_perintah_verifikasi_menolak_aktivasi_saat_belum_lengkap(): void
    {
        $this->pasangUlangKePrasyarat();

        $kode = Artisan::call('jurnal:migrate:stage', ['action' => 'verify']);

        $this->assertSame(1, $kode, 'Verifikasi harus gagal selama tahap belum terpasang.');

        $this->pasangSemuaTahap();

        $kode = Artisan::call('jurnal:migrate:stage', ['action' => 'verify']);
        $this->assertSame(0, $kode, 'Verifikasi harus berhasil setelah semua tahap terpasang.');
    }

    // ─── B1-02: skenario rollback ──────────────────────────────────────────

    public function test_skenario_1_rollback_sebelum_penerbitan_diizinkan(): void
    {
        $this->pasangUlangKePrasyarat();
        $this->pasangSemuaTahap();

        $kode = Artisan::call('migrate:rollback', ['--step' => $this->langkahRollbackStage(), '--force' => true]);

        $this->assertSame(0, $kode, 'Rollback sebelum penerbitan harus diizinkan.');
        $this->assertFalse(Schema::hasColumn('lembaga', 'kode_penomoran_jurnal'));
        $this->assertFalse(Schema::hasTable('jurnal_nomor_urut'));
        $this->assertTrue($this->indexGlobalNomorAda(), 'Unique global harus dipulihkan.');
    }

    public function test_skenario_2_rollback_setelah_nomor_baru_terbit_ditolak_tanpa_perubahan(): void
    {
        $this->pasangUlangKePrasyarat();
        $this->pasangSemuaTahap();

        $tenant = $this->buatTenant('AAA');
        $this->buatJurnal($tenant, 'JU/AAA/2026/03/0001');

        $sebelum = $this->sidikJari();

        $galat = $this->rollbackDitolak(['--step' => $this->langkahRollbackStage(), '--force' => true]);

        $this->assertNotNull($galat, 'Rollback harus ditolak.');
        $this->assertStringContainsString('Rollback ditolak sebelum perubahan skema', $galat->getMessage());

        $this->assertSidikJariSama($sebelum, 'Rollback yang ditolak');
    }

    public function test_skenario_3_rollback_setelah_counter_terpakai_ditolak(): void
    {
        $this->pasangUlangKePrasyarat();
        $this->pasangSemuaTahap();

        $tenant = $this->buatTenant('CCC');

        DB::table('jurnal_nomor_urut')->insert([
            'id' => (string) Str::uuid(),
            'lembaga_id' => $tenant,
            'prefix' => 'JU',
            'tahun' => 2026,
            'bulan' => 3,
            'nomor_urut' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sebelum = $this->sidikJari();

        $galat = $this->rollbackDitolak(['--step' => $this->langkahRollbackStage(), '--force' => true]);

        $this->assertNotNull($galat, 'Rollback harus ditolak.');
        $this->assertSidikJariSama($sebelum, 'Rollback yang ditolak');
    }

    public function test_skenario_4_rollback_setelah_kode_tenant_ditetapkan_ditolak(): void
    {
        $this->pasangUlangKePrasyarat();
        $this->pasangSemuaTahap();

        $this->buatTenant('DDD');

        $sebelum = $this->sidikJari();

        $galat = $this->rollbackDitolak(['--step' => $this->langkahRollbackStage(), '--force' => true]);

        $this->assertNotNull($galat, 'Rollback harus ditolak karena kode tenant sudah ditetapkan.');
        $this->assertSidikJariSama($sebelum, 'Rollback yang ditolak');
    }

    public function test_skenario_5_rollback_dengan_nomor_bentrok_lintas_tenant_ditolak(): void
    {
        $this->pasangUlangKePrasyarat();
        $this->pasangSemuaTahap();

        $tenantA = $this->buatTenant('EE1');
        $tenantB = $this->buatTenant('EE2');

        // Nomor format lama (3 pemisah) — tidak memicu blokir "nomor baru",
        // tetapi bentrok lintas tenant membuat unique global tidak dapat
        // dipulihkan.
        $this->buatJurnal($tenantA, 'JU/2026/03/0001');
        $this->buatJurnal($tenantB, 'JU/2026/03/0001');

        $sebelum = $this->sidikJari();

        $galat = $this->rollbackDitolak(['--step' => $this->langkahRollbackStage(), '--force' => true]);

        $this->assertNotNull($galat, 'Rollback harus ditolak karena ada nomor bentrok.');
        $this->assertSidikJariSama($sebelum, 'Rollback yang ditolak');
    }

    public function test_skenario_6_perintah_rollback_biasa_tidak_membongkar_skema_sebagian(): void
    {
        $this->pasangUlangKePrasyarat();
        $this->pasangSemuaTahap();

        $tenant = $this->buatTenant('FFF');
        $this->buatJurnal($tenant, 'JU/FFF/2026/03/0001');

        $sebelum = $this->sidikJari();

        // `migrate:reset` = rollback seluruh batch + migrate ulang.
        $galat = null;

        try {
            Artisan::call('migrate:reset', ['--force' => true]);
        } catch (JurnalRollbackException $e) {
            $galat = $e;
        }

        $this->assertNotNull($galat, 'Perintah rollback biasa harus ditolak.');
        $this->assertSidikJariSama($sebelum, 'Rollback yang ditolak');

        // Tidak ada satu pun tahap penomoran yang hilang.
        foreach (JurnalMigrationStage::urutan() as $tahap) {
            $this->assertTrue(
                $this->terpasang(JurnalMigrationStage::namaMigrasi($tahap)),
                "Tahap {$tahap} harus tetap terpasang setelah rollback ditolak."
            );
        }
    }

    public function test_perintah_rollback_check_menampilkan_bukti_penerbitan(): void
    {
        $this->pasangUlangKePrasyarat();
        $this->pasangSemuaTahap();

        $tenant = $this->buatTenant('GGG');
        $this->buatJurnal($tenant, 'JU/GGG/2026/03/0001');

        $kode = Artisan::call('jurnal:migrate:stage', ['action' => 'rollback-check']);

        $this->assertSame(1, $kode, 'Rollback-check harus melaporkan bahwa rollback tidak aman.');
        $this->assertFalse(JurnalRollbackGuard::ringkas()['aman']);
    }

    public function test_tahap_contract_menolak_tenant_yang_belum_punya_kode(): void
    {
        $this->pasangUlangKePrasyarat();
        $this->pasangSemuaTahap();

        // Lepaskan kembali tahap contract supaya tenant tanpa kode diuji.
        Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]);

        $tenantId = (string) Str::uuid();
        DB::table('lembaga')->insert(['id' => $tenantId, 'nama' => 'Harness Tanpa Kode', 'kode_penomoran_jurnal' => null]);
        $this->buatJurnal($tenantId, 'JU/2026/03/0007');

        $periksa = JurnalMigrationStage::periksa('contract');

        $this->assertFalse($periksa['siap'], 'Tahap contract harus ditolak selama ada tenant tanpa kode.');
        $this->assertNotEmpty($periksa['tenant_tanpa_kode']);
    }
}
