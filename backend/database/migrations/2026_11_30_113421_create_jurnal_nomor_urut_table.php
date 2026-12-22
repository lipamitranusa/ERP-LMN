<?php

use App\Services\Keuangan\JurnalRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch B — Stage B11-A (expand).
 *
 * Tabel counter persisten untuk urutan nomor jurnal.
 *
 * Partisi sekuens: (lembaga_id, prefix, tahun, bulan).
 * - `lembaga_id` char(36) mengikuti primary key `lembaga.id` (uuid).
 * - Uniqueness komposit dipakai sebagai kunci konflik untuk alokasi
 *   atomik (upsert), bukan hanya sebagai constraint.
 * - Foreign key memakai RESTRICT: menghapus tenant yang sudah punya
 *   riwayat sekuens tidak boleh menghapus bukti penerbitan nomor.
 * - Counter tidak pernah diturunkan; reset periode diwujudkan lewat
 *   partisi baru (tahun/bulan), bukan lewat penurunan nilai.
 */
return new class extends Migration
{
    /**
     * Prefix yang sah pada saat migrasi ini dibuat.
     *
     * @var list<string>
     */
    private const PREFIX_SAH = ['JU', 'BKM', 'BKK', 'KKM', 'KKK', 'JU-PM', 'JU-PK'];

    public function up(): void
    {
        if (! Schema::hasTable('jurnal_nomor_urut')) {
            Schema::create('jurnal_nomor_urut', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('lembaga_id');
                $table->string('prefix', 16);
                $table->unsignedSmallInteger('tahun');
                $table->unsignedTinyInteger('bulan');
                $table->unsignedBigInteger('nomor_urut')->default(0);
                $table->timestamps();

                $table->unique(
                    ['lembaga_id', 'prefix', 'tahun', 'bulan'],
                    'jurnal_nomor_urut_partisi_unique'
                );

                $table->foreign('lembaga_id')
                    ->references('id')
                    ->on('lembaga')
                    ->restrictOnDelete();
            });
        }

        $this->pasangConstraintNilai();
    }

    public function down(): void
    {
        // Preflight SEBELUM DDL apa pun: history sekuens adalah bukti
        // penerbitan nomor dan tidak boleh dibuang diam-diam.
        if (! class_exists(JurnalRollbackGuard::class)) {
            throw new RuntimeException(
                'Rollback ditolak: App\Services\Keuangan\JurnalRollbackGuard tidak tersedia, '
                .'prasyarat rollback tidak dapat diverifikasi.'
            );
        }

        JurnalRollbackGuard::assertRollbackAman();

        // Riwayat sekuens adalah bukti penerbitan nomor. Rollback yang
        // membuangnya tidak boleh berjalan diam-diam.
        if (Schema::hasTable('jurnal_nomor_urut')) {
            $jumlah = DB::table('jurnal_nomor_urut')->count();

            if ($jumlah > 0) {
                throw new RuntimeException(
                    "Rollback ditolak: tabel counter berisi {$jumlah} baris riwayat sekuens. "
                    .'Riwayat penerbitan nomor tidak boleh dibuang.'
                );
            }
        }

        $this->lepasConstraintNilai();

        Schema::dropIfExists('jurnal_nomor_urut');
    }

    /**
     * CHECK constraint untuk nilai counter (Laravel 13 tidak punya
     * Blueprint::check(), sehingga DDL ditulis per driver).
     */
    private function pasangConstraintNilai(): void
    {
        $prefixList = implode(', ', array_map(
            fn (string $prefix): string => "'".str_replace("'", "''", $prefix)."'",
            self::PREFIX_SAH
        ));

        $constraints = [
            'jurnal_nomor_urut_bulan_check' => 'CHECK (bulan BETWEEN 1 AND 12)',
            'jurnal_nomor_urut_tahun_check' => 'CHECK (tahun BETWEEN 1900 AND 9999)',
            'jurnal_nomor_urut_nilai_check' => 'CHECK (nomor_urut >= 0)',
            'jurnal_nomor_urut_prefix_check' => "CHECK (prefix IN ({$prefixList}))",
        ];

        $ada = $this->daftarConstraint();

        foreach ($constraints as $name => $definisi) {
            if (in_array($name, $ada, true)) {
                continue;
            }

            DB::statement("ALTER TABLE jurnal_nomor_urut ADD CONSTRAINT {$name} {$definisi}");
        }
    }

    /**
     * @return list<string>
     */
    private function daftarConstraint(): array
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            $rows = DB::select(
                'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                ['jurnal_nomor_urut']
            );

            return collect($rows)->map(fn ($row) => $row->CONSTRAINT_NAME)->values()->all();
        }

        if ($driver === 'pgsql') {
            $rows = DB::select(
                "SELECT con.conname AS name FROM pg_constraint con
                 JOIN pg_class rel ON rel.oid = con.conrelid
                 WHERE rel.relname = 'jurnal_nomor_urut'"
            );

            return collect($rows)->map(fn ($row) => $row->name)->values()->all();
        }

        return [];
    }

    private function lepasConstraintNilai(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver !== 'mysql' && $driver !== 'pgsql') {
            return;
        }

        foreach ([
            'jurnal_nomor_urut_prefix_check',
            'jurnal_nomor_urut_nilai_check',
            'jurnal_nomor_urut_tahun_check',
            'jurnal_nomor_urut_bulan_check',
        ] as $constraint) {
            try {
                DB::statement("ALTER TABLE jurnal_nomor_urut DROP CONSTRAINT {$constraint}");
            } catch (Throwable) {
                // Constraint mungkin tidak ada pada driver tertentu.
            }
        }
    }
};
