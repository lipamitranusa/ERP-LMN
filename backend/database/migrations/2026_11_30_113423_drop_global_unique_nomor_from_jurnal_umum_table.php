<?php

use App\Services\Keuangan\JurnalRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch B — Stage B11-C (contract).
 *
 * Melepas unique global pada `jurnal_umum.nomor` SETELAH replacement
 * protection (unique komposit `lembaga_id, nomor`) terbukti aktif.
 *
 * Migrasi ini fail-closed: ia menolak jalan bila prasyarat aktivasi
 * belum terpenuhi, sehingga numbering lama tidak pernah bisa aktif
 * bersamaan dengan numbering baru pada environment yang belum dikonfigurasi.
 *
 * Prasyarat:
 * 1. Unique komposit (lembaga_id, nomor) sudah aktif.
 * 2. Tabel counter `jurnal_nomor_urut` sudah ada.
 * 3. Setiap tenant pemilik jurnal historis sudah punya kode penomoran.
 * 4. Seluruh nomor historis berada di namespace yang dikenali (legacy
 *    3 pemisah atau format baru 4 pemisah).
 *
 * Rollback (down) juga fail-closed: unique global hanya dikembalikan
 * bila tidak ada nomor yang bentrok lintas tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->indexAda('jurnal_umum', 'jurnal_umum_lembaga_id_nomor_unique')) {
            throw new RuntimeException(
                'Migrasi dihentikan: unique komposit (lembaga_id, nomor) belum aktif. Unique global belum boleh dilepas.'
            );
        }

        if (! Schema::hasTable('jurnal_nomor_urut')) {
            throw new RuntimeException(
                'Migrasi dihentikan: tabel counter jurnal_nomor_urut belum ada.'
            );
        }

        $tanpaKode = DB::table('lembaga')
            ->leftJoin('jurnal_umum', 'jurnal_umum.lembaga_id', '=', 'lembaga.id')
            ->whereNull('lembaga.kode_penomoran_jurnal')
            ->whereNotNull('jurnal_umum.id')
            ->distinct()
            ->pluck('lembaga.id');

        if ($tanpaKode->isNotEmpty()) {
            throw new RuntimeException(
                'Migrasi dihentikan: tenant pemilik jurnal historis belum punya kode penomoran jurnal ('
                .$tanpaKode->implode(', ').'). '
                .'Jalankan `php artisan jurnal:kode assign` untuk setiap tenant tersebut.'
            );
        }

        $indexGlobal = $this->indexUnikGlobalNomor();

        if ($indexGlobal === []) {
            // Unique global sudah tidak ada — migrasi idempoten.
            return;
        }

        $this->verifikasiNamespaceNomor();

        foreach ($indexGlobal as $index) {
            $this->dropIndexUnik($index);
        }
    }

    /**
     * Pastikan seluruh nomor historis berada di namespace yang dikenali:
     * format legacy (3 pemisah) atau format baru (4 pemisah). Nomor lain
     * harus didokumentasikan manual sebelum numbering baru diaktifkan.
     */
    private function verifikasiNamespaceNomor(): void
    {
        $aneh = DB::table('jurnal_umum')
            ->select('nomor')
            ->whereRaw("(LENGTH(nomor) - LENGTH(REPLACE(nomor, '/', ''))) NOT IN (3, 4)")
            ->limit(5)
            ->get();

        if ($aneh->isNotEmpty()) {
            throw new RuntimeException(
                'Migrasi dihentikan: ada nomor jurnal dengan format yang tidak dikenali, contoh '
                .$aneh->first()->nomor.'. Format legacy atau format baru wajib dipakai.'
            );
        }

        $formatBaru = '/^[A-Z0-9-]+\/[A-Z0-9_-]+\/[0-9]{4}\/[0-9]{2}\/[0-9]{4,}$/';

        $tidakCocok = DB::table('jurnal_umum')
            ->select('nomor')
            ->whereRaw("(LENGTH(nomor) - LENGTH(REPLACE(nomor, '/', ''))) = 4")
            ->limit(500)
            ->get()
            ->filter(fn ($row) => ! preg_match($formatBaru, (string) $row->nomor));

        if ($tidakCocok->isNotEmpty()) {
            throw new RuntimeException(
                'Migrasi dihentikan: ada nomor berformat 4 pemisah yang tidak sesuai format yang disetujui, contoh '
                .$tidakCocok->first()->nomor.'.'
            );
        }
    }

    public function down(): void
    {
        // Preflight SEBELUM DDL apa pun. Memulihkan unique global
        // sementara nomor format baru sudah terbit akan mengaktifkan
        // kembali generator lama pada skema yang tidak lagi mendukungnya.
        if (! class_exists(JurnalRollbackGuard::class)) {
            throw new RuntimeException(
                'Rollback ditolak: App\Services\Keuangan\JurnalRollbackGuard tidak tersedia, '
                .'prasyarat rollback tidak dapat diverifikasi.'
            );
        }

        JurnalRollbackGuard::assertRollbackAman();

        $duplikat = DB::table('jurnal_umum')
            ->select('nomor', DB::raw('COUNT(*) as jml'))
            ->groupBy('nomor')
            ->havingRaw('COUNT(*) > 1')
            ->limit(1)
            ->get();

        if ($duplikat->isNotEmpty()) {
            throw new RuntimeException(
                'Rollback ditolak: nomor jurnal bentrok lintas tenant sehingga unique global tidak dapat dipulihkan. '
                .'Riwayat sekuens dan keunikan jurnal harus dipertahankan.'
            );
        }

        if ($this->indexUnikGlobalNomor() !== []) {
            return;
        }

        Schema::table('jurnal_umum', function (Blueprint $table) {
            $table->unique('nomor', 'jurnal_umum_nomor_unique');
        });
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
            // dan tidak boleh ikut dilepas.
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

    private function dropIndexUnik(string $index): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE jurnal_umum DROP INDEX `{$index}`");

            return;
        }

        DB::statement("ALTER TABLE jurnal_umum DROP CONSTRAINT \"{$index}\"");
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
