<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\Coa;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Endpoint settings settlement.
 *
 * Regresi: `akunKasBank()` mengembalikan Support Collection, bukan query
 * builder. Memanggil `orderBy()` pada hasilnya melempar
 * "Method Illuminate\Database\Eloquent\Collection::orderBy does not exist"
 * dan endpoint balas 500.
 */
class SettlementSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function actingAsKeuangan(): static
    {
        return $this->actingAs(AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail(), 'sanctum');
    }

    public function test_settings_settlement_tidak_500_dan_mengembalikan_opsi_kas_bank(): void
    {
        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/settlement/settings')
            ->assertOk();

        $res->assertJsonStructure([
            'data' => [
                'lembaga_id',
                'bank_options',
            ],
        ]);

        $options = $res->json('data.bank_options');
        $this->assertIsArray($options);

        $kode = array_column($options, 'kode');
        $kodeUrut = $kode;
        sort($kodeUrut, SORT_STRING);
        $this->assertSame($kodeUrut, $kode, 'Opsi kas/bank harus urut berdasarkan kode.');
    }

    public function test_settings_settlement_memicu_500_pada_akun_kas_bank_yang_ada(): void
    {
        $user = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();

        $jumlahAwal = Coa::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $user->lembaga_id)
            ->where('jenis', 'kas')
            ->count();

        $this->actingAsKeuangan()
            ->getJson('/api/keuangan/settlement/settings')
            ->assertOk();

        $this->assertSame(
            $jumlahAwal,
            Coa::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $user->lembaga_id)
                ->where('jenis', 'kas')
                ->count(),
            'Endpoint tidak boleh mengubah master COA.'
        );
    }
}
