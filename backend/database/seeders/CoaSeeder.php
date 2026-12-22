<?php

namespace Database\Seeders;

use App\Services\Keuangan\MasterAkuntansiService;
use App\Services\Keuangan\MasterCoaDaftar;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeder master akun (chart of accounts).
 *
 * Master yang di-seed adalah **Daftar Kode Akun LMN**
 * (`QA/Daftar-Kode-Akun.xlsx`, sheet `MASTER_AKUN`) — 59 akun aktif &
 * disetujui. Seeder ini menggantikan master lama (kode 1101-6102).
 *
 * Id akun dibuat deterministik (UUID v5 dari `lembaga_id` + kode) supaya
 * replikasi ke lemma lain dan penggantian master di DB yang sudah ada
 * menghasilkan id yang sama — tidak ada akun kembar.
 */
class CoaSeeder extends Seeder
{
    /** Lemma sumber master (lemma lain direplikasi oleh `ReplikasiMasterAkuntansiSeeder`). */
    public const LEMBAGA_SUMBER = '00000000-0000-0000-0000-000000000001';

    public function run(): void
    {
        $master = app(MasterAkuntansiService::class);
        $lembagaId = self::LEMBAGA_SUMBER;

        foreach (MasterCoaDaftar::akun() as $akun) {
            $id = $master->idDeterministik('coa', $lembagaId, $akun['kode']);

            $payload = [
                'kode' => $akun['kode'],
                'nama' => $akun['nama'],
                'jenis' => $akun['jenis'],
                'kelompok' => $akun['kelompok'],
                'kategori_id' => null,
                'is_aktif' => true,
                'urutan' => $akun['urutan'],
                'deskripsi' => null,
                'updated_at' => now(),
            ];

            $ada = DB::table('coa')->where('id', $id)->exists();

            if ($ada) {
                DB::table('coa')->where('id', $id)->update($payload);

                continue;
            }

            DB::table('coa')->insert($payload + [
                'id' => $id,
                'lembaga_id' => $lembagaId,
                'created_at' => now(),
            ]);
        }
    }
}
