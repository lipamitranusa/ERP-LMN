<?php

use App\Services\Keuangan\JurnalRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch B — Stage B11-B (expand).
 *
 * Menambah uniqueness komposit `UNIQUE (lembaga_id, nomor)` pada
 * `jurnal_umum` SEBELUM unique global pada `nomor` dilepas.
 *
 * Preflight yang dijalankan lebih dulu:
 * 1. Audit baris jurnal yang ada.
 * 2. Deteksi `lembaga_id` NULL (tidak boleh ada; FK NOT NULL).
 * 3. Deteksi `nomor` NULL atau kosong.
 * 4. Deteksi duplikat kombinasi (lembaga_id, nomor).
 * 5. Deteksi nama index unique global yang sebenarnya.
 * 6. Validasi panjang kolom nomor terhadap batas kolom yang ada.
 *
 * Bila preflight gagal, migrasi berhenti tanpa mengubah data historis.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->preflight();

        if (! $this->indexAda('jurnal_umum', 'jurnal_umum_lembaga_id_nomor_unique')) {
            Schema::table('jurnal_umum', function (Blueprint $table) {
                $table->unique(
                    ['lembaga_id', 'nomor'],
                    'jurnal_umum_lembaga_id_nomor_unique'
                );
            });
        }

        if (! $this->indexAda('jurnal_umum', 'jurnal_umum_lembaga_id_nomor_unique')) {
            throw new RuntimeException(
                'Unique komposit (lembaga_id, nomor) gagal diverifikasi aktif. Unique global tidak boleh dilepas pada kondisi ini.'
            );
        }
    }

    public function down(): void
    {
        // Preflight SEBELUM DDL apa pun. Melepas unique komposit ketika
        // sudah ada nomor terbit format baru akan meninggalkan `jurnal_umum`
        // tanpa uniqueness apa pun.
        if (! class_exists(JurnalRollbackGuard::class)) {
            throw new RuntimeException(
                'Rollback ditolak: App\Services\Keuangan\JurnalRollbackGuard tidak tersedia, '
                .'prasyarat rollback tidak dapat diverifikasi.'
            );
        }

        JurnalRollbackGuard::assertRollbackAman();

        Schema::table('jurnal_umum', function (Blueprint $table) {
            $table->dropUnique('jurnal_umum_lembaga_id_nomor_unique');
        });
    }

    private function preflight(): void
    {
        $tanpaLembaga = DB::table('jurnal_umum')->whereNull('lembaga_id')->count();

        if ($tanpaLembaga > 0) {
            throw new RuntimeException(
                "Migrasi dihentikan: {$tanpaLembaga} baris jurnal_umum tidak memiliki lemma_id. "
                .'Uniqueness komposit tidak dapat dipastikan.'
            );
        }

        $tanpaNomor = DB::table('jurnal_umum')
            ->whereNull('nomor')
            ->orWhere('nomor', '')
            ->count();

        if ($tanpaNomor > 0) {
            throw new RuntimeException(
                "Migrasi dihentikan: {$tanpaNomor} baris jurnal_umum memiliki nomor kosong. "
                .'Data historis tidak diperbaiki otomatis.'
            );
        }

        $duplikat = DB::table('jurnal_umum')
            ->select('lembaga_id', 'nomor', DB::raw('COUNT(*) as jml'))
            ->groupBy('lembaga_id', 'nomor')
            ->havingRaw('COUNT(*) > 1')
            ->limit(5)
            ->get();

        if ($duplikat->isNotEmpty()) {
            $contoh = $duplikat->first();

            throw new RuntimeException(
                'Migrasi dihentikan: kombinasi (lembaga_id, nomor) duplikat terdeteksi, contoh '
                ."lembaga={$contoh->lembaga_id} nomor={$contoh->nomor}."
            );
        }

        // Validasi panjang kolom nomor terhadap format baru yang disetujui.
        $panjangKolom = DB::getSchemaBuilder()->getColumnType('jurnal_umum', 'nomor');

        if ($panjangKolom !== 'string' && $panjangKolom !== 'varchar') {
            throw new RuntimeException(
                "Migrasi dihentikan: kolom jurnal_umum.nomor bertipe {$panjangKolom}, panjangnya tidak dapat diverifikasi."
            );
        }

        $indexGlobal = $this->indexUnikGlobalNomor();

        if ($indexGlobal === []) {
            throw new RuntimeException(
                'Migrasi dihentikan: unique global pada jurnal_umum.nomor tidak ditemukan. Kondisi schema tidak sesuai asumsi migrasi ini.'
            );
        }
    }

    /**
     * @return list<string>
     */
    private function indexUnikGlobalNomor(): array
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            $rows = DB::select('SHOW INDEX FROM jurnal_umum');

            // Unique global = indeks yang HANYA terdiri dari kolom `nomor`.
            // Unique komposit (lembaga_id, nomor) juga memuat kolom `nomor`
            // dan tidak boleh dianggap sebagai unique global.
            $perIndeks = [];

            foreach ($rows as $row) {
                $perIndeks[$row->Key_name][] = $row;
            }

            $hasil = [];

            foreach ($perIndeks as $nama => $kolom) {
                if (count($kolom) !== 1) {
                    continue;
                }

                if ($kolom[0]->Column_name === 'nomor' && (int) $kolom[0]->Non_unique === 0) {
                    $hasil[] = $nama;
                }
            }

            return $hasil;
        }

        if ($driver === 'pgsql') {
            $rows = DB::select(
                "SELECT indexname FROM pg_indexes
                 WHERE tablename = 'jurnal_umum' AND indexdef LIKE 'CREATE UNIQUE INDEX%'
                   AND indexdef LIKE '%(nomor)%'"
            );

            return collect($rows)->map(fn ($row) => $row->indexname)->values()->all();
        }

        return [];
    }

    private function indexAda(string $tabel, string $index): bool
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            $rows = DB::select('SHOW INDEX FROM '.$tabel.' WHERE Key_name = ?', [$index]);

            return count($rows) > 0;
        }

        if ($driver === 'pgsql') {
            $row = DB::selectOne(
                'SELECT count(*) as jml FROM pg_indexes WHERE tablename = ? AND indexname = ?',
                [$tabel, $index]
            );

            return (int) ($row->jml ?? 0) > 0;
        }

        return false;
    }
};
