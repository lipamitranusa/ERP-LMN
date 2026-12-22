<?php

namespace Tests;

use PDO;
use RuntimeException;

/**
 * Kunci eksekusi test terhadap database uji terisolasi.
 *
 * Fungsinya dua:
 *
 * 1. Menolak menjalankan test di luar konfigurasi database uji yang
 *    disetujui — supaya `migrate:fresh` dari `RefreshDatabase` tidak pernah
 *    menyasar database dev atau produksi.
 * 2. Mencegah dua proses test berjalan bersamaan: hanya satu proses yang
 *    boleh memegang database uji pada satu waktu.
 *
 * Jalur MySQL tetap seperti semula. Jalur PostgreSQL ditambahkan untuk
 * regresi fungsional Batch B.1 dan memakai advisory lock PostgreSQL dengan
 * padanan yang setara.
 */
final class DatabaseRunLock
{
    public const DATABASE = 'erp_akreditasi_faskes_test';

    /** Database uji PostgreSQL yang disetujui untuk regresi fungsional. */
    public const DATABASE_PGSQL = 'erp_akreditasi_faskes_batch_b1_pgsql_test';

    private static ?PDO $owner = null;

    public static function acquire(): void
    {
        if (self::$owner !== null) {
            return;
        }

        $connection = getenv('DB_CONNECTION');

        if ($connection === 'pgsql') {
            self::acquirePgsql();

            return;
        }

        if ($connection !== 'mysql') {
            throw new RuntimeException('Refusing test run on an unapproved database connection.');
        }

        if (getenv('APP_ENV') !== 'testing'
            || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '3306'
            || getenv('DB_DATABASE') !== self::DATABASE || getenv('DB_URL') || getenv('DB_SOCKET')) {
            throw new RuntimeException('Refusing test run outside the isolated MySQL configuration.');
        }

        $cache = getenv('APP_CONFIG_CACHE') ?: dirname(__DIR__).'/bootstrap/cache/config.php';
        if (is_file($cache)) {
            throw new RuntimeException('Clear the configuration cache before running tests.');
        }

        $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname='.self::DATABASE,
            getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== self::DATABASE) {
            throw new RuntimeException('Unexpected test database.');
        }
        if ((int) $pdo->query("SELECT GET_LOCK('erp_akreditasi_faskes_test.phpunit', 0)")->fetchColumn() !== 1) {
            throw new RuntimeException('Another test process owns the isolated database lock.');
        }

        // The server releases the session lock when this process exits, including a forced exit.
        self::$owner = $pdo;
    }

    /**
     * Jalur PostgreSQL.-basisnya identik dengan jalur MySQL: hanya database
     * uji terisolasi yang boleh dipakai, dan advisory lock mencegah dua
     * proses test berjalan bersamaan pada database yang sama.
     */
    private static function acquirePgsql(): void
    {
        if (getenv('APP_ENV') !== 'testing'
            || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '5432'
            || getenv('DB_DATABASE') !== self::DATABASE_PGSQL || getenv('DB_URL') || getenv('DB_SOCKET')) {
            throw new RuntimeException('Refusing test run outside the isolated PostgreSQL configuration.');
        }

        $cache = getenv('APP_CONFIG_CACHE') ?: dirname(__DIR__).'/bootstrap/cache/config.php';
        if (is_file($cache)) {
            throw new RuntimeException('Clear the configuration cache before running tests.');
        }

        $pdo = new PDO('pgsql:host=127.0.0.1;port=5432;dbname='.self::DATABASE_PGSQL,
            getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        if ($pdo->query('SELECT current_database()')->fetchColumn() !== self::DATABASE_PGSQL) {
            throw new RuntimeException('Unexpected test database.');
        }

        // Advisory lock session-level: dilepas otomatis saat koneksi ditutup,
        // termasuk saat proses dihentikan paksa.
        $terkunci = $pdo->query(
            "SELECT pg_try_advisory_lock(hashtext('erp_akreditasi_faskes_batch_b1_pgsql_test.phpunit'))"
        )->fetchColumn();

        if ((int) $terkunci !== 1) {
            throw new RuntimeException('Another test process owns the isolated database lock.');
        }

        self::$owner = $pdo;
    }
}
