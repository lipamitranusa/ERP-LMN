<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\Laporan;
use App\Models\LaporanVerifikasi;
use App\Models\Lembaga;
use App\Models\PembayaranHonor;
use App\Models\Penugasan;
use App\Models\SiklusAkreditasi;
use App\Models\TenagaAhli;
use App\Services\Keuangan\ApHonorService;
use App\Services\Keuangan\LedgerService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TmpDiagTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_diag(): void
    {
        $user = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();
        $lembaga = Lembaga::findOrFail($user->lembaga_id);
        session(['lembaga_id' => $lembaga->id]);
        $faskes = AkunPengguna::whereNotNull('faskes_id')->first()?->faskes;

        $siklus = SiklusAkreditasi::create([
            'id' => (string) Str::uuid(),
            'faskes_id' => $faskes->id,
            'lembaga_id' => $lembaga->id,
            'tanggal_pengajuan' => now()->toDateString(),
            'status' => 'aktif',
            'status_kelengkapan' => 'lengkap',
        ]);

        $surveior = TenagaAhli::create([
            'id' => (string) Str::uuid(),
            'nomor_induk_surveior' => 'NIS-AP-'.strtoupper(Str::random(5)),
            'nama' => 'Surveior AP Honor',
            'peran' => 'surveior',
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
        ]);

        $penugasan = Penugasan::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tenaga_ahli_id' => $surveior->id,
            'jenis' => Penugasan::JENIS_SURVEI,
            'status' => Penugasan::STATUS_SEDANG_BERTUGAS,
        ]);

        $laporan = Laporan::create([
            'id' => (string) Str::uuid(),
            'penugasan_id' => $penugasan->id,
            'tipe' => 'verifikasi',
            'submitted_at' => now(),
        ]);

        LaporanVerifikasi::create([
            'id' => (string) Str::uuid(),
            'laporan_id' => $laporan->id,
            'verifikasi_penugasan_id' => $penugasan->id,
            'status_final' => LaporanVerifikasi::STATUS_FINAL,
            'status_rekomendasi' => LaporanVerifikasi::STATUS_REKOMENDASI_DISETUJUI,
        ]);

        $entry = app(LedgerService::class)->catatHonorSurveior($penugasan, 2_500_000.0);

        $result = app(ApHonorService::class)->createPayment(
            ledgerEntryIds: [$entry->id],
            paymentMeta: ['tanggal_pembayaran' => now()->toDateString(), 'metode' => PembayaranHonor::METODE_TRANSFER],
            userId: $user->id,
        );
        $this->assertTrue($result['success'], $result['error'] ?? 'Gagal membuat pembayaran.');
        $pembayaran = $result['pembayaran'];

        $res = $this->actingAs($user, 'sanctum')
            ->getJson('/api/keuangan/ap-honor/payments')
            ->assertOk();

        $row = collect($res->json('data'))->firstWhere('id', $pembayaran->id);
        $this->assertNotNull($row);
        $this->assertSame(PembayaranHonor::STATUS_DRAFT, $row['status']);
        $this->assertDatabaseHas('pembayaran_honor_detail', [
            'pembayaran_honor_id' => $pembayaran->id,
            'ledger_entry_id' => $entry->id,
        ]);
    }
}
