<?php

namespace Tests\Concurrency;

use App\Services\Keuangan\CustomerCreditHakAkses;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Harness konkurensi multi-proses.
 *
 * Dipakai bersama oleh test konkurensi C.2A (`CustomerCreditConcurrencyTest`)
 * dan C.2B (`RefundSettlementConcurrencyTest`). Isinya murni *permukaan
 * Mekanika*: menjalankan worker PHP terpisah, menyinkronkan mereka dengan
 * barrier, memverifikasi identitas database tiap worker, dan membersihkan
 * fixture yang sudah di-commit.
 *
 * Yang **tidak** ada di sini: logika bisnis apa pun. Assertion tentang
 * apa yang boleh terjadi tetap milik masing-masing test.
 *
 * ## Aturan yang dijaga harness
 *
 *   1. **Identitas database diverifikasi di dalam worker**, sebelum tindakan
 *      apa pun. Kalau nama database yang terhubung berbeda dari yang
 *      diharapkan, worker berhenti tanpa menyentuh data. Ini yang mencegah
 *      pengujian konkurensi tanpa sengaja berjalan di database pengembangan
 *      atau produksi.
 *   2. **Barrier.** Semua worker menunggu file barrier yang sama. File itu
 *      dibuat setelah semua worker siap, sehingga aksi mereka benar-benar
 *      berebut, bukan berjalan bergantian.
 *   3. **Tidak ada kredensial di artefak.** Yang ditulis ke disk hanya pesan
 *      galat, nama skenario, dan identitas database.
 *   4. **Test induk tetap serial.** Hanya worker-nya yang sengaja konkuren.
 */
trait ConcurrencyTestHarness
{
    /** Batas waktu menunggu worker, dalam milidetik. */
    protected int $timeoutKonkurensiMs = 90000;

    protected string $direktoriKerja = '';

    protected string $barrier = '';

    /**
     * Prefix env untuk direktori bukti.
     *
     * `C2A_EVIDENCE_DIR` / `C2A_EVIDENCE_LABEL` untuk C.2A, dan
     * `C2B_EVIDENCE_DIR` / `C2B_EVIDENCE_LABEL` untuk C.2B.
     */
    protected function evidencePrefix(): string
    {
        return 'C2A';
    }

    // ═══════════════════════════════════════════════════════════════════
    // Persiapan & pembersihan
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Siapkan direktori kerja dan barrier.
     */
    protected function siapkanHarnessKonkurensi(): void
    {
        $this->pastikanSkemaAda();

        $this->direktoriKerja = storage_path('framework/testing/konkurensi-'.Str::random(10));
        File::ensureDirectoryExists($this->direktoriKerja);
        $this->barrier = $this->direktoriKerja.'/barrier';
    }

    /**
     * Hapus fixture dan berkas kerja.
     */
    protected function bubbleHarnessKonkurensi(): void
    {
        $this->bersihkanFixture();
        $this->hapusBerkasKerja();
    }

    /**
     * Skema harus ada karena fixture di-commit dan dibaca proses lain.
     */
    protected function pastikanSkemaAda(): void
    {
        if (! Schema::hasTable('customer_credit_reservation')) {
            \Artisan::call('migrate', ['--force' => true]);
        }
    }

    /**
     * Jalankan beberapa grup worker yang berlomba memakai satu barrier.
     *
     * Setiap grup boleh menunjuk worker sendiri lewat kunci `worker`
     * (path relatif dari `base_path()`). Tanpa kunci itu, worker bawaan
     * C.2A (`tests/Concurrency/worker_reservasi.php`) yang dipakai.
     *
     * @param  array<int, array{jumlah: int, payload: array<string, mixed>, worker?: string}>  $grup
     * @return array<int, array<string, mixed>>
     */
    protected function jalankan(array $grup): array
    {
        $proses = [];
        $berkas = [];
        $indeks = 0;

        foreach ($grup as $g) {
            $worker = (string) ($g['worker'] ?? 'tests/Concurrency/worker_reservasi.php');

            for ($i = 0; $i < $g['jumlah']; $i++) {
                $payload = $g['payload'];
                $payload['worker'] = 'worker-'.$indeks;
                $payload['barrier'] = $this->barrier;
                $payload['ready'] = $this->direktoriKerja.'/ready-'.$indeks;
                $payload['result'] = $this->direktoriKerja.'/result-'.$indeks.'.json';
                $payload['timeout_ms'] = $this->timeoutKonkurensiMs;

                $payloadFile = $this->direktoriKerja.'/payload-'.$indeks.'.json';
                File::put($payloadFile, json_encode($payload, JSON_PRETTY_PRINT));

                $berkas[$indeks] = [
                    'payload' => $payload,
                    'ready' => $payload['ready'],
                    'result' => $payload['result'],
                ];

                $process = new Process(
                    [PHP_BINARY, base_path($worker), $payloadFile],
                    base_path(),
                    ['APP_ENV' => 'testing'],
                );

                // Batas proses harus lebih longgar daripada anggaran
                // konkurensi milik harness. Bawaan Symfony adalah 60
                // detik, sedangkan anggaran barrier di sini 90 detik —
                // jadi worker yang masih hidup bisa dibunuh Symfony
                // sebelum sempat menulis hasil. Kelambatan biasa
                // mestinya dilaporkan sebagai kegagalan dengan diagnosa,
                // bukan sebagai ERROR tanpa keterangan.
                $process->setTimeout(($this->timeoutKonkurensiMs / 1000) + 120);

                $process->start();

                $proses[$indeks] = $process;
                $indeks++;
            }
        }

        // Tunggu semua worker siap, baru lepas barrier.
        try {
            $this->tungguSiap($berkas, count($proses), $proses);
        } catch (\Throwable $e) {
            // Jangan biarkan worker terlantar: tanpa dihentikan, mereka
            // tetap memegang koneksi database dan menunggu barrier yang
            // tidak akan pernah dibuat.
            foreach ($proses as $prosesWorker) {
                if ($prosesWorker->isRunning()) {
                    $prosesWorker->stop(5);
                }
            }

            throw $e;
        }

        File::put($this->barrier, 'go');

        $rincian = [];

        foreach ($proses as $i => $process) {
            $timedOut = false;

            try {
                $process->wait();
            } catch (ProcessTimedOutException $e) {
                // Worker yang menggantung tetap harus dilaporkan sebagai
                // kegagalan dengan bukti, bukan sebagai galat tanpa
                // keterangan. Diagnosa kunci database ikut diambil supaya
                // "macet" bisa dibedakan dari "lambat".
                $timedOut = true;
                $process->stop(5);
            }

            $hasil = File::exists($berkas[$i]['result'])
                ? json_decode((string) File::get($berkas[$i]['result']), true)
                : null;

            $rincian[$i] = [
                'skenario' => (string) $berkas[$i]['payload']['skenario'],
                'keluar' => $process->getExitCode(),
                'keluaran' => trim($process->getErrorOutput()."\n".$process->getOutput()),
                'hasil' => is_array($hasil) ? $hasil : null,
            ];

            if ($timedOut) {
                $rincian[$i]['hasil'] = [
                    'worker' => (string) $berkas[$i]['payload']['worker'],
                    'skenario' => (string) $berkas[$i]['payload']['skenario'],
                    'status' => 'timeout',
                    'pesan' => 'Worker tidak selesai dalam batas waktu proses.',
                    'diagnosa_kunci' => $this->diagnosaKunci(),
                ];
            }
        }

        // Setiap worker harus bisa membuktikan identitas database-nya.
        foreach ($rincian as $i => $baris) {
            $this->assertNotNull(
                $baris['hasil']['identitas_database'] ?? null,
                sprintf('Worker %s (%s) tidak melaporkan identitas database.', $i, $baris['skenario']),
            );

            $this->assertSame(
                $this->databaseHarapan(),
                $baris['hasil']['identitas_database']['database'] ?? null,
                sprintf('Worker %s (%s) terhubung ke database yang salah.', $i, $baris['skenario']),
            );

            $this->assertNotSame(
                'identitas_database_salah',
                (string) ($baris['hasil']['status'] ?? ''),
                sprintf('Worker %s berhenti karena identitas database salah.', $i),
            );
        }

        $this->simpanBuktiWorker($rincian);

        return $rincian;
    }

    /**
     * Simpan bukti worker (keluaran proses + identitas database) ke disk.
     *
     * Hanya aktif bila env direktori bukti diisi — test tetap bisa dijalankan
     * tanpa direktori bukti. Tidak ada kredensial yang ditulis: keluaran
     * worker hanya berisi pesan galat dan identitas database.
     *
     * @param  array<int, array<string, mixed>>  $rincian
     */
    protected function simpanBuktiWorker(array $rincian): void
    {
        $direktori = env($this->evidencePrefix().'_EVIDENCE_DIR');

        if (! is_string($direktori) || $direktori === '') {
            return;
        }

        if (! is_dir($direktori) && ! mkdir($direktori, 0o777, true) && ! is_dir($direktori)) {
            throw new \RuntimeException("Direktori bukti worker tidak dapat dibuat: {$direktori}");
        }

        $skenario = (string) ($rincian[0]['skenario'] ?? 'tanpa-skenario');
        $label = env($this->evidencePrefix().'_EVIDENCE_LABEL', 'mysql');
        $nama = sprintf(
            'worker-%s-%s-%s.json',
            $label,
            preg_replace('/[^a-z0-9]+/i', '-', $skenario),
            (string) (int) (microtime(true) * 1000)
        );

        $isi = [
            'label' => $label,
            'skenario' => $skenario,
            'waktu_utc' => gmdate('c'),
            'identitas_database_harapan' => $this->databaseHarapan(),
            'jumlah_worker' => count($rincian),
            'worker' => $rincian,
        ];

        File::put(
            rtrim($direktori, '/\\').DIRECTORY_SEPARATOR.$nama,
            (string) json_encode($isi, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Diagnosa
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Ambil jejak transaksi yang sedang menunggu kunci.
     *
     * Dipakai hanya ketika worker menggantung, supaya "macet" bisa
     * dibedakan dari "lambat". Read-only — tidak ada yang ditulis.
     *
     * @return array<string, mixed>
     */
    protected function diagnosaKunci(): array
    {
        try {
            $driver = DB::connection()->getDriverName();

            if ($driver === 'pgsql') {
                $baris = DB::select(
                    'SELECT pid, state, wait_event_type, wait_event, LEFT(query, 200) AS kueri
                     FROM pg_stat_activity
                     WHERE datname = current_database()
                     ORDER BY pid'
                );

                return ['driver' => $driver, 'aktivitas' => $baris];
            }

            $transaksi = DB::select(
                'SELECT trx_id, trx_state, trx_started, trx_wait_started, trx_rows_locked, trx_query
                 FROM information_schema.INNODB_TRX
                 ORDER BY trx_started'
            );

            $blokir = DB::select(
                'SELECT waiting_pid, blocking_pid, locked_table, locked_index, locked_type, waiting_query
                 FROM sys.innodb_lock_waits'
            );

            return ['driver' => $driver, 'transaksi' => $transaksi, 'blokir' => $blokir];
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    // ═══════════════════════════════════════════════════════════════════
    // Pembantu
    // ═══════════════════════════════════════════════════════════════════

    /**
     * @param  array<int, array<string, mixed>>  $hasil
     */
    protected function hitungSukses(array $hasil): int
    {
        $n = 0;

        foreach ($hasil as $baris) {
            if (($baris['hasil']['status'] ?? '') === 'sukses') {
                $n++;
            }
        }

        return $n;
    }

    /**
     * @param  array<int, array<string, mixed>>  $hasil
     * @return array{sukses: bool, pesan: string}
     */
    protected function cariHasil(array $hasil, string $skenario): array
    {
        foreach ($hasil as $baris) {
            if ($baris['skenario'] === $skenario) {
                return [
                    'sukses' => ($baris['hasil']['status'] ?? '') === 'sukses',
                    'pesan' => (string) ($baris['hasil']['pesan'] ?? ''),
                ];
            }
        }

        return ['sukses' => false, 'pesan' => 'skenario tidak dijalankan'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $hasil
     */
    protected function ringkas(array $hasil): string
    {
        $baris = [];

        foreach ($hasil as $i => $b) {
            $baris[] = sprintf(
                "\n  #%d[%s] status=%s exit=%s pesan=%s",
                $i,
                $b['skenario'],
                (string) ($b['hasil']['status'] ?? 'tidak ada hasil'),
                (string) $b['keluar'],
                (string) ($b['hasil']['pesan'] ?? ''),
            );
        }

        return implode('', $baris);
    }

    /**
     * @param  array<int, array{ready: string, result: string}>  $berkas
     * @param  array<int, Process>  $proses
     */
    protected function tungguSiap(array $berkas, int $jumlah, array $proses = []): void
    {
        $batas = microtime(true) + ($this->timeoutKonkurensiMs / 1000);

        while (true) {
            $siap = 0;

            foreach ($berkas as $b) {
                if (File::exists($b['ready'])) {
                    $siap++;
                }
            }

            if ($siap >= $jumlah) {
                return;
            }

            if (microtime(true) > $batas) {
                // Worker yang masih hidup harus dihentikan **sebelum**
                // keluaran dibaca. `getErrorOutput()` hanya terisi setelah
                // pipe proses dikuras (saat `wait()`/`stop()`), sehingga
                // selama proses masih berjalan keluarannya selalu kosong —
                // galat fatal di worker tidak pernah terlihat. Menghentikan
                // proses lebih dulu juga mencegah worker terlantar
                // memegang koneksi database setelah test gagal.
                foreach ($proses as $prosesWorker) {
                    if ($prosesWorker->isRunning()) {
                        $prosesWorker->stop(5);
                    }
                }

                // Keluaran worker ikut disertakan. Tanpa itu, kegagalan
                // "worker tidak siap" tidak bisa dibedakan dari worker yang
                // berhenti karena versi database atau konfigurasi koneksi.
                $keluaran = [];

                foreach ($proses as $i => $prosesWorker) {
                    $teks = trim($prosesWorker->getErrorOutput()."\n".$prosesWorker->getOutput());

                    if ($teks !== '') {
                        $keluaran[] = sprintf('worker-%d: %s', $i, $teks);
                    }
                }

                $this->fail(sprintf(
                    'Hanya %d dari %d worker yang siap.%s%s',
                    $siap,
                    $jumlah,
                    $keluaran === [] ? '' : "\n".implode("\n", $keluaran),
                    "\n".json_encode($this->diagnosaKunci(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                ));
            }

            usleep(50000);
        }
    }

    /**
     * Payload worker untuk skenario reservasi (C.2A).
     *
     * @param  array<string, mixed>  $tambahan
     * @return array<string, mixed>
     */
    protected function payload(
        string $skenario,
        string $reservationId,
        string $aktorId,
        array $tambahan = [],
    ): array {
        return array_merge([
            'skenario' => $skenario,
            'reservation_id' => $reservationId,
        ], $this->payloadSkenario($skenario, $aktorId, $tambahan));
    }

    /**
     * Payload worker untuk skenario apa pun.
     *
     * @param  array<string, mixed>  $tambahan
     * @return array<string, mixed>
     */
    protected function payloadSkenario(string $skenario, string $aktorId, array $tambahan = []): array
    {
        $koneksi = (array) config('database.connections.'.config('database.default'));

        return array_merge([
            'skenario' => $skenario,
            'lembaga_id' => (string) session('lembaga_id'),
            'actor_id' => $aktorId,
            'db' => [
                'driver' => (string) $koneksi['driver'],
                'host' => (string) $koneksi['host'],
                'port' => (string) $koneksi['port'],
                'database' => (string) $koneksi['database'],
                'username' => (string) $koneksi['username'],
                'password' => (string) ($koneksi['password'] ?? ''),
            ],
            'expected_database' => (string) $koneksi['database'],
        ], $tambahan);
    }

    protected function databaseHarapan(): string
    {
        $koneksi = (array) config('database.connections.'.config('database.default'));

        return (string) $koneksi['database'];
    }

    // ═══════════════════════════════════════════════════════════════════
    // Pembersihan fixture
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Hapus baris fixture yang sudah di-commit.
     *
     * Test konkurensi tidak memakai `RefreshDatabase`, jadi barisnya harus
     * dihapus sendiri supaya tidak bocor ke test lain.
     *
     * Pengecualian teknisnya (counter jurnal dilindungi trigger) ditangani
     * di `bersihkanFixture()`.
     */
    protected function bersihkanFixture(): void
    {
        $lembagaId = session('lembaga_id');

        if (! $lembagaId) {
            return;
        }

        $siklusIds = DB::table('siklus_akreditasi')->where('lembaga_id', $lembagaId)->pluck('id')->all();
        $invoiceIds = $siklusIds === []
            ? []
            : DB::table('invoice')->whereIn('siklus_id', $siklusIds)->pluck('id')->all();
        $akunIds = DB::table('akun_pengguna_lembaga')->where('lembaga_id', $lembagaId)->pluck('akun_pengguna_id')->all();
        $ledgerIds = $invoiceIds === []
            ? []
            : DB::table('ledger_entries')->whereIn('invoice_id', $invoiceIds)->pluck('id')->all();
        $jurnalIds = DB::table('jurnal_umum')->where('lembaga_id', $lembagaId)->pluck('id')->all();

        // ── Anak invoice dan anak ledger_entries ───────────────────────
        if ($invoiceIds !== []) {
            $this->hapusJikaAda('bukti_pembayaran', 'invoice_id', $invoiceIds);
            $this->hapusJikaAda('invoice_items', 'invoice_id', $invoiceIds);
            $this->hapusJikaAda('refund_requests', 'invoice_id', $invoiceIds);
        }

        if ($ledgerIds !== []) {
            $this->hapusJikaAda('pembayaran_honor_detail', 'ledger_entry_id', $ledgerIds);
            $this->hapusJikaAda('refund_requests', 'ledger_entry_id', $ledgerIds);
        }

        if ($invoiceIds !== []) {
            $this->hapusJikaAda('ledger_entries', 'invoice_id', $invoiceIds);
        }

        // ── Customer credit: mutasi merujuk jurnal & header ────────────
        $this->hapusBerdasarkanLembaga('customer_credit_mutation', $lembagaId);
        $this->hapusBerdasarkanLembaga('customer_credit_reservation', $lembagaId);

        // ── Jurnal umum: detail merujuk jurnal & coa ────────────────────
        if ($jurnalIds !== []) {
            $this->hapusJikaAda('jurnal_umum_detail', 'jurnal_umum_id', $jurnalIds);
        }

        $this->hapusBerdasarkanLembaga('jurnal_umum', $lembagaId);

        // ── Sisa tabel milik tenant ─────────────────────────────────────
        $this->hapusBerdasarkanLembaga('ledger_entries', $lembagaId);
        $this->hapusBerdasarkanLembaga('customer_credit', $lembagaId);
        $this->hapusBerdasarkanLembaga('audit_trail', $lembagaId);
        $this->hapusBerdasarkanLembaga('periode_tutup', $lembagaId);

        // Tabel lain yang membawa `lembaga_id`. Sebagian besar tidak punya
        // FK ke `lembaga`, jadi penghapusannya tidak diblokir — tapi baris
        // yang tertinggal akan menunjuk tenant yang sudah tidak ada, dan
        // itu bocor ke test lain.
        //
        // `jurnal_nomor_urut` sengaja TIDAK ada di daftar ini. Baris
        // counter dilindungi trigger `jurnal_nomor_urut_lindungi_hapus`
        // (BEFORE DELETE) di kedua engine: penghapusan ditolak dengan
        // "baris counter jurnal tidak boleh dihapus (bukti penerbitan
        // nomor)". Karena `jurnal_nomor_urut.lembaga_id` tidak nullable dan
        // FK-nya ke `lembaga` bersifat RESTRICT, konsekuensinya baris
        // tenant pun tidak boleh dihapus selama counter masih ada. Keduanya
        // ditangani terpisah di `hapusCounterDanTenant()`.
        foreach ([
            'kategori_jurnal',
            'konfigurasi_pajak',
            'konfigurasi_penugasan',
            'master_biaya_tenaga_ahli',
            'biaya_per_jenis_faskes',
            'jenis_faskes',
            'tenaga_ahli',
        ] as $tabel) {
            $this->hapusBerdasarkanLembaga($tabel, $lembagaId);
        }

        if ($invoiceIds !== []) {
            DB::table('invoice')->whereIn('id', $invoiceIds)->delete();
        }

        // Akun pengguna merujuk `faskes` dan `roles`, jadi harus dihapus
        // sebelum keduanya.
        if ($akunIds !== []) {
            DB::table('akun_pengguna_lembaga')->whereIn('akun_pengguna_id', $akunIds)->delete();
            DB::table('akun_pengguna')->whereIn('id', $akunIds)->delete();
        }

        $this->hapusBerdasarkanLembaga('pks', $lembagaId);
        $this->hapusBerdasarkanLembaga('siklus_akreditasi', $lembagaId);
        $this->hapusBerdasarkanLembaga('faskes', $lembagaId);

        // `lembaga` ↔ `coa` membentuk rujukan silang: `coa.lembaga_id` → `lembaga`
        // dan `lembaga.customer_credit_liability_coa_id` → `coa`. Keduanya
        // `RESTRICT`, jadi tidak ada urutan hapus yang memuaskan keduanya
        // sekaligus. Rujukan silangnya diputus lebih dulu dengan mengosongkan
        // kolom yang nullable itu; setelah itu `coa` boleh dihapus, lalu
        // `lembaga`.
        if (Schema::hasColumn('lembaga', 'customer_credit_liability_coa_id')) {
            DB::table('lembaga')
                ->where('id', $lembagaId)
                ->update(['customer_credit_liability_coa_id' => null]);
        }

        $this->hapusBerdasarkanLembaga('coa', $lembagaId);

        DB::table('role_privileges')->whereIn(
            'menu_action_id',
            DB::table('menu_actions')->where('modul', CustomerCreditHakAkses::MODUL)->pluck('id'),
        )->delete();

        DB::table('menu_actions')->where('modul', CustomerCreditHakAkses::MODUL)->delete();

        $roleIds = DB::table('roles')->whereIn('nama_role', CustomerCreditHakAkses::daftarPeran())->pluck('id');

        DB::table('role_privileges')->whereIn('role_id', $roleIds)->delete();

        // Peran customer credit **tidak** ter-scope tenant, jadi akun yang
        // memegang peran itu harus dihapus berdasarkan perannya — bukan
        // berdasarkan tenant. Akun yang tertinggal dari run sebelumnya
        // (mis. run yang gagal di tengah cleanup) akan memblokir penghapusan
        // `roles` lewat FK `akun_pengguna.role_id`.
        $akunPeranIds = DB::table('akun_pengguna')->whereIn('role_id', $roleIds)->pluck('id');

        if ($akunPeranIds->isNotEmpty()) {
            DB::table('akun_pengguna_lembaga')->whereIn('akun_pengguna_id', $akunPeranIds)->delete();
            DB::table('akun_pengguna')->whereIn('id', $akunPeranIds)->delete();
        }

        DB::table('roles')->whereIn('id', $roleIds)->delete();

        $this->hapusCounterDanTenant($lembagaId);
    }

    /**
     * Hapus baris counter jurnal milik tenant, lalu baris tenantnya.
     *
     * Baris `jurnal_nomor_urut` dilindungi trigger `BEFORE DELETE`
     * (`jurnal_nomor_urut_lindungi_hapus`) di kedua engine: penghapusan
     * ditolak dengan "baris counter jurnal tidak boleh dihapus (bukti
     * penerbitan nomor)". Karena `jurnal_nomor_urut.lembaga_id` tidak nullable
     * dengan FK `RESTRICT` ke `lembaga`, selama counter milik tenant itu ada,
     * baris tenantnya juga tidak boleh dihapus.
     *
     * Melepaskan trigger untuk sesaat lalu memasangnya kembali adalah satu-
     *-satunya cara mengembalikan database uji ke keadaan bersih: sisa counter
     * untuk tenant uji akan **terbaca** oleh audit sekuens jurnal dan ikut
     * menghitung partisi, sehingga test lain ikut gagal.
     *
     * Trigger dipasang kembali di dalam `finally`, sehingga tetap terpasang
     * walau penghapusan gagal di tengah jalan. Bila prosesnya sendiri mati
     * di antara keduanya, `migrate:fresh` pada run berikutnya memasang ulang
     * trigger dari migrasi aslinya — jadi kondisi itu tidak permanen.
     */
    protected function hapusCounterDanTenant(string $lembagaId): void
    {
        $driver = DB::connection()->getDriverName();

        $adaCounter = Schema::hasTable('jurnal_nomor_urut')
            && DB::table('jurnal_nomor_urut')->where('lembaga_id', $lembagaId)->exists();

        if (! $adaCounter) {
            DB::table('lembaga')->where('id', $lembagaId)->delete();

            return;
        }

        $this->lepasPenjagaHapusCounter($driver);

        try {
            DB::table('jurnal_nomor_urut')->where('lembaga_id', $lembagaId)->delete();
            DB::table('lembaga')->where('id', $lembagaId)->delete();
        } finally {
            $this->pasangPenjagaHapusCounter($driver);
        }
    }

    /**
     * Lepas trigger penjaga penghapusan counter.
     *
     * SQL-nya mirrors migrasi
     * `2026_12_01_090000_protect_jurnal_nomor_urut_monotonic`.
     */
    protected function lepasPenjagaHapusCounter(string $driver): void
    {
        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_lindungi_hapus');

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_lindungi_hapus ON jurnal_nomor_urut');

            return;
        }

        throw new \RuntimeException("Driver database tidak didukung untuk trigger counter: {$driver}.");
    }

    /**
     * Pasang kembali trigger penjaga penghapusan counter.
     */
    protected function pasangPenjagaHapusCounter(string $driver): void
    {
        if ($driver === 'mysql') {
            DB::unprepared(
                "CREATE TRIGGER jurnal_nomor_urut_lindungi_hapus
                BEFORE DELETE ON jurnal_nomor_urut
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'baris counter jurnal tidak boleh dihapus (bukti penerbitan nomor)';
                END"
            );

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared(
                "CREATE OR REPLACE FUNCTION jurnal_nomor_urut_lindungi_hapus() RETURNS trigger
                LANGUAGE plpgsql AS \$\$
                BEGIN
                    RAISE EXCEPTION 'baris counter jurnal tidak boleh dihapus (bukti penerbitan nomor)'
                        USING ERRCODE = 'check_violation';
                END;
                \$\$"
            );
            DB::unprepared(
                'CREATE TRIGGER jurnal_nomor_urut_lindungi_hapus
                BEFORE DELETE ON jurnal_nomor_urut
                FOR EACH ROW EXECUTE FUNCTION jurnal_nomor_urut_lindungi_hapus()'
            );

            return;
        }

        throw new \RuntimeException("Driver database tidak didukung untuk trigger counter: {$driver}.");
    }

    /**
     * Hapus baris sebuah tabel yang punya kolom `lembaga_id`.
     */
    protected function hapusBerdasarkanLembaga(string $tabel, string $lembagaId): void
    {
        if (Schema::hasTable($tabel) && Schema::hasColumn($tabel, 'lembaga_id')) {
            DB::table($tabel)->where('lembaga_id', $lembagaId)->delete();
        }
    }

    /**
     * Hapus baris sebuah tabel berdasarkan nilai kolom kunci fluff yang
     * dirujuk baris lain.
     *
     * @param  array<int, string>  $nilai
     */
    protected function hapusJikaAda(string $tabel, string $kolom, array $nilai): void
    {
        if (! Schema::hasTable($tabel) || ! Schema::hasColumn($tabel, $kolom)) {
            return;
        }

        DB::table($tabel)->whereIn($kolom, $nilai)->delete();
    }

    protected function hapusBerkasKerja(): void
    {
        if ($this->direktoriKerja !== '' && File::isDirectory($this->direktoriKerja)) {
            File::deleteDirectory($this->direktoriKerja);
        }
    }
}
