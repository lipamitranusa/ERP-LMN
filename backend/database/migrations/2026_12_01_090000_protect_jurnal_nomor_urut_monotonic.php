<?php

use App\Services\Keuangan\JurnalRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch B.1 — Proteksi monotonic counter & immutabilitas nomor jurnal.
 *
 * Migrasi Batch B membuat counter `jurnal_nomor_urut` dan nomor jurnal
 * `jurnal_umum.nomor`. Aplikasi dijamin tidak pernah menurunkan counter
 * dan tidak pernah mengubah nomor yang sudah terbit, tetapi jaminan itu
 * hanya berlaku untuk jalur kode aplikasi. Write langsung lewat SQL
 * (psql, mysql client, sekuel BI, atau kredensial yang bocor) tetap bisa:
 *
 * - menurunkan `nomor_urut` sehingga nomor yang sudah terbit-issue
 *   diulang kembali;
 * - menghapus baris counter sehingga partisi yang sudah dipakai kembali
 *   mulai dari 1;
 * - mengubah `jurnal_umum.nomor` sehingga nomor terbit berubah.
 *
 * Ketiganya melanggar §3.7 (nomor yang sudah terbit-issue tidak boleh
 * dipakai ulang) dan §3.8 (counter tidak boleh pernah turun).
 *
 * Migrasi ini menutup celah tersebut di level database dengan trigger:
 *
 * - BEFORE UPDATE pada `jurnal_nomor_urut`: `nomor_urut` tidak boleh turun.
 * - BEFORE DELETE pada `jurnal_nomor_urut`: baris counter tidak boleh dihapus.
 * - BEFORE UPDATE pada `jurnal_umum`: `nomor` tidak boleh berubah.
 *
 * Delete pada `jurnal_umum` tetap diizinkan — penghapusan jurnal adalah
 * operasi bisnis yang sah, dan nomor yang sudah terbit-issue tetap
 * terlindungi karena counter tidak pernah turun.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('jurnal_nomor_urut')) {
            throw new RuntimeException(
                'Migrasi dihentikan: tabel jurnal_nomor_urut belum ada. Jalankan migrasi penomoran lebih dulu.'
            );
        }

        $this->pasangPenjagaCounter();
        $this->pasangPenjagaNomorJurnal();
    }

    public function down(): void
    {
        // Melepas trigger adalah membongkar proteksi monotonic. Bila
        // sudah ada bukti penerbitan, melepas trigger membuat counter
        // bisa diturunkan lagi tanpa satu pun jejak — karena itu
        // pemeriksaan prasyarat harus jalan lebih dulu, sebelum DDL.
        if (class_exists(JurnalRollbackGuard::class)) {
            JurnalRollbackGuard::assertRollbackAman();
        }

        $this->lepasPenjagaNomorJurnal();
        $this->lepasPenjagaCounter();
    }

    private function pasangPenjagaCounter(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_monoton');
            DB::unprepared(
                "CREATE TRIGGER jurnal_nomor_urut_monoton
                BEFORE UPDATE ON jurnal_nomor_urut
                FOR EACH ROW
                BEGIN
                    IF NEW.nomor_urut < OLD.nomor_urut THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'jurnal_nomor_urut.nomor_urut tidak boleh diturunkan';
                    END IF;
                END"
            );

            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_lindungi_hapus');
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
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_monoton ON jurnal_nomor_urut');
            DB::unprepared(
                "CREATE OR REPLACE FUNCTION jurnal_nomor_urut_monoton() RETURNS trigger
                LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF NEW.nomor_urut < OLD.nomor_urut THEN
                        RAISE EXCEPTION 'jurnal_nomor_urut.nomor_urut tidak boleh diturunkan'
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END;
                \$\$"
            );
            DB::unprepared(
                'CREATE TRIGGER jurnal_nomor_urut_monoton
                BEFORE UPDATE ON jurnal_nomor_urut
                FOR EACH ROW EXECUTE FUNCTION jurnal_nomor_urut_monoton()'
            );

            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_lindungi_hapus ON jurnal_nomor_urut');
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

        throw new RuntimeException("Driver database tidak didukung untuk trigger counter: {$driver}.");
    }

    private function lepasPenjagaCounter(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_monoton');
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_lindungi_hapus');

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_monoton ON jurnal_nomor_urut');
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_nomor_urut_lindungi_hapus ON jurnal_nomor_urut');
            DB::unprepared('DROP FUNCTION IF EXISTS jurnal_nomor_urut_monoton()');
            DB::unprepared('DROP FUNCTION IF EXISTS jurnal_nomor_urut_lindungi_hapus()');
        }
    }

    private function pasangPenjagaNomorJurnal(): void
    {
        if (! Schema::hasTable('jurnal_umum') || ! Schema::hasColumn('jurnal_umum', 'nomor')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_umum_nomor_immutable');
            DB::unprepared(
                "CREATE TRIGGER jurnal_umum_nomor_immutable
                BEFORE UPDATE ON jurnal_umum
                FOR EACH ROW
                BEGIN
                    IF NOT (NEW.nomor <=> OLD.nomor) THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'jurnal_umum.nomor yang sudah terbit tidak boleh diubah';
                    END IF;
                END"
            );

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_umum_nomor_immutable ON jurnal_umum');
            DB::unprepared(
                "CREATE OR REPLACE FUNCTION jurnal_umum_nomor_immutable() RETURNS trigger
                LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF NEW.nomor IS DISTINCT FROM OLD.nomor THEN
                        RAISE EXCEPTION 'jurnal_umum.nomor yang sudah terbit tidak boleh diubah'
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END;
                \$\$"
            );
            DB::unprepared(
                'CREATE TRIGGER jurnal_umum_nomor_immutable
                BEFORE UPDATE ON jurnal_umum
                FOR EACH ROW EXECUTE FUNCTION jurnal_umum_nomor_immutable()'
            );

            return;
        }

        throw new RuntimeException("Driver database tidak didukung untuk trigger nomor jurnal: {$driver}.");
    }

    private function lepasPenjagaNomorJurnal(): void
    {
        if (! Schema::hasTable('jurnal_umum')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_umum_nomor_immutable');

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS jurnal_umum_nomor_immutable ON jurnal_umum');
            DB::unprepared('DROP FUNCTION IF EXISTS jurnal_umum_nomor_immutable()');
        }
    }
};
