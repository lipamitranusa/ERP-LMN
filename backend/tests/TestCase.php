<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        DatabaseRunLock::acquire();
        $app = parent::createApplication();
        $config = $app['config'];
        $default = (string) $config->get('database.default');
        $koneksi = $config->get("database.connections.{$default}");

        if (! $app->environment('testing') || $app->configurationIsCached() || ! is_array($koneksi)) {
            throw new \RuntimeException('Unsafe resolved test database configuration.');
        }

        if ($default === 'mysql') {
            $this->tetapkanKoneksi('mysql', $koneksi, '3306', DatabaseRunLock::DATABASE);
            $config->set('database.connections', ['mysql' => $koneksi]);

            if ($app['db']->connection()->selectOne('SELECT DATABASE() AS name')->name !== DatabaseRunLock::DATABASE) {
                throw new \RuntimeException('Unexpected connected database.');
            }
        } elseif ($default === 'pgsql') {
            // Jalur PostgreSQL hanya dipakai untuk regresi fungsional
            // Batch B.1 dan tetap dibatasi pada database uji terisolasi.
            $this->tetapkanKoneksi('pgsql', $koneksi, '5432', DatabaseRunLock::DATABASE_PGSQL);
            $config->set('database.connections', ['pgsql' => $koneksi]);

            if ($app['db']->connection()->selectOne('SELECT current_database() AS name')->name !== DatabaseRunLock::DATABASE_PGSQL) {
                throw new \RuntimeException('Unexpected connected database.');
            }
        } else {
            throw new \RuntimeException('Unsafe resolved test database configuration.');
        }

        $config->set('queue.default', 'sync');
        $config->set('queue.connections', ['sync' => ['driver' => 'sync']]);
        $config->set('mail.default', 'array');
        $config->set('mail.mailers', ['array' => ['transport' => 'array']]);
        $config->set('filesystems.default', 'local');
        foreach (['r2', 's3'] as $disk) {
            $config->set("filesystems.disks.{$disk}", ['driver' => 'local', 'root' => storage_path("framework/testing/disks/{$disk}")]);
            Storage::fake($disk);
        }
        Mail::fake();
        Http::preventStrayRequests();

        return $app;
    }

    /**
     * Pastikan konfigurasi koneksi hanya menunjuk ke database uji yang
     * disetujui.
     *
     * @param  array<string, mixed>  $koneksi
     */
    private function tetapkanKoneksi(
        string $driver,
        array $koneksi,
        string $port,
        string $database,
    ): void {
        if ($koneksi['driver'] !== $driver
            || $koneksi['host'] !== '127.0.0.1'
            || (string) $koneksi['port'] !== $port
            || $koneksi['database'] !== $database
            || ! empty($koneksi['url']) || ! empty($koneksi['unix_socket'])
            || isset($koneksi['read']) || isset($koneksi['write'])) {
            throw new \RuntimeException('Unsafe resolved test database configuration.');
        }
    }
}
