<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\HutangPajakService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\AccountingFixtures;
use Tests\Fixtures\AktorUji;
use Tests\Fixtures\TaxRemittanceFixtures;
use Tests\TestCase;

/**
 * Batch C.3A — otorisasi, isolasi tenant, dan idempotensi pada permukaan pajak.
 *
 * Tiga lapis yang diuji di sini:
 *
 *   1. **Otorisasi.** Endpoint rekonsiliasi pajak berada di balik privilege
 *      `Ledger/Keuangan,Lihat`. Pengguna tanpa privilege itu harus ditolak,
 *      bukan sekadar disembunyikan lewat UI.
 *   2. **Isolasi tenant.** Kewajiban milik lembaga lain tidak boleh terlihat
 *      maupun bisa dibukukan dari tenant lain.
 *   3. **Idempotensi.** Pemanggilan berulang atas operasi yang sama tidak
 *      boleh menghasilkan efek ganda.
 */
class TaxAuthorizationAndIsolationTest extends TestCase
{
    use AccountingFixtures;
    use RefreshDatabase;
    use TaxRemittanceFixtures;

    private const TANGGAL = '2026-03-10';

    private const USER_ID = AktorUji::ID;

    public function test_endpoint_rekonsiliasi_menolak_pengguna_tanpa_privilege_ledger(): void
    {
        $this->seed(DatabaseSeeder::class);

        // Peran "Admin Lembaga" tidak memegang privilege Ledger/Keuangan
        // (hanya Administrator dan Direktur/Keuangan yang memegang).
        $tanpaPrivilege = AkunPengguna::where('email', 'admin@lembaga.local')->firstOrFail();

        $this->actingAs($tanpaPrivilege, 'sanctum')
            ->getJson('/api/keuangan/hutang-pajak/rekonsiliasi')
            ->assertForbidden();
    }

    public function test_endpoint_rekonsiliasi_menampilkan_hanya_data_lembaga_aktif(): void
    {
        $this->seed(DatabaseSeeder::class);

        $keuangan = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();
        $lembagaA = $keuangan->lembaga_id;

        // Milik lembaga lain: pengakuan penuh dengan jurnal dan subledger.
        $lembagaB = $this->makeLembaga('Lembaga B');
        $this->makeStandardCoa();
        $siklusB = $this->makeSiklus($this->makeFaskes('RS B'), $lembagaB->id);
        $entryB = $this->makeHonorEntry($siklusB, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 3_000_000, 90_000);
        app(AccrualJournalService::class)->recordBebanHonor($entryB, self::USER_ID);

        // Kembali ke tenant peminta.
        session(['lembaga_id' => $lembagaA]);

        $respons = $this->actingAs($keuangan, 'sanctum')
            ->getJson('/api/keuangan/hutang-pajak/rekonsiliasi')
            ->assertOk();

        $data = $respons->json('data');

        $this->assertSame($lembagaA, $data['lembaga_id']);
        $this->assertSame(
            0,
            (int) $data['gl']['jumlah_jurnal'],
            'Rekonsiliasi tenant peminta tidak boleh memuat jurnal lembaga lain.'
        );
        $this->assertSame(
            0,
            (int) $data['subledger']['jumlah_kewajiban'],
            'Rekonsiliasi tenant peminta tidak boleh memuat kewajiban lembaga lain.'
        );
    }

    public function test_setor_pajak_lintas_lembaga_ditolak_tanpa_jurnal(): void
    {
        $this->seed(DatabaseSeeder::class);

        $keuangan = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();
        $lembagaA = $keuangan->lembaga_id;

        // Kewajiban lengkap (sudah dipotong) milik lembaga lain.
        $lembagaB = $this->makeLembaga('Lembaga B');
        $this->makeStandardCoa();
        $siklusB = $this->makeSiklus($this->makeFaskes('RS B'), $lembagaB->id);
        $entryB = $this->makeHonorEntry($siklusB, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        app(AccrualJournalService::class)->recordBebanHonor($entryB, self::USER_ID);

        $pembayaran = $this->buatPembayaranHonor($siklusB, [$entryB], 50_000);

        $hutangB = DB::table('hutang_pajak')
            ->where('pembayaran_honor_id', $pembayaran->id)
            ->first();

        $this->assertNotNull($hutangB, 'Kewajiban lembaga B harus terbentuk lewat siklus pembayaran.');

        // Kembali ke tenant peminta lalu mencoba menyetor kewajiban B.
        session(['lembaga_id' => $lembagaA]);

        $this->actingAs($keuangan, 'sanctum')
            ->postJson('/api/keuangan/settlement/bank-keluar-pajak', ['hutang_pajak_id' => $hutangB->id])
            ->assertStatus(404);

        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', 'settlement_ap_pajak')
                ->count(),
            'Kewajiban milik lembaga lain tidak boleh menghasilkan jurnal settlement.'
        );
    }

    public function test_setor_pajak_berulang_tidak_membuat_jurnal_kedua(): void
    {
        $this->seed(DatabaseSeeder::class);

        $keuangan = AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail();
        session(['lembaga_id' => $keuangan->lembaga_id]);

        // `hutang_pajak.dibuat_oleh` punya FK ke `akun_pengguna`, jadi id
        // aktor yang dipakai harus menunjuk akun yang benar-benar ada.
        $this->makeAkunPengguna();

        $siklus = $this->makeSiklus($this->makeFaskes('RS A'));
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, 1_000_000, 50_000);
        app(AccrualJournalService::class)->recordBebanHonor($entry, self::USER_ID);

        $pembayaran = $this->buatPembayaranHonor($siklus, [$entry], 50_000);

        $hutang = DB::table('hutang_pajak')
            ->where('pembayaran_honor_id', $pembayaran->id)
            ->first();

        // Tandai lunas: setor PPh hanya sah setelah pajak benar-benar keluar.
        $this->verifikasiBuktiSetor($hutang, $keuangan->id);

        $hasil = app(HutangPajakService::class)->markAsPaid($hutang->id, $keuangan->id);
        $this->assertTrue($hasil['success'], $hasil['error'] ?? 'Penandaan lunas gagal.');

        $pertama = $this->actingAs($keuangan, 'sanctum')
            ->postJson('/api/keuangan/settlement/bank-keluar-pajak', ['hutang_pajak_id' => $hutang->id])
            ->assertOk();

        $kedua = $this->actingAs($keuangan, 'sanctum')
            ->postJson('/api/keuangan/settlement/bank-keluar-pajak', ['hutang_pajak_id' => $hutang->id])
            ->assertOk();

        $this->assertSame(1, (int) $pertama->json('data.created_count'));
        $this->assertSame(0, (int) $kedua->json('data.created_count'));
        $this->assertSame(1, (int) $kedua->json('data.skipped_count'));

        $this->assertSame(
            1,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', 'settlement_ap_pajak')
                ->where('ref_id', $hutang->id)
                ->count(),
            'Setor berulang tidak boleh membuat jurnal kedua.'
        );
    }

    // ─── Pembantu ───────────────────────────────────────────────────────────

    /**
     * Pembayaran honor berisi satu line item, sudah disetujui.
     */
    private function buatPembayaranHonor($siklus, array $entries, float $potonganPph = 50_000)
    {
        $pembayaran = PembayaranHonor::create([
            'id' => (string) Str::uuid(),
            'nomor_pembayaran' => 'BYR/UJI/'.strtoupper(Str::random(6)),
            'tanggal_pembayaran' => self::TANGGAL,
            'total_nominal' => 950_000,
            'metode' => PembayaranHonor::METODE_TRANSFER,
            'status' => PembayaranHonor::STATUS_DISETUJUI,
            // `dibuat_oleh` punya FK ke `akun_pengguna`; biarkan null agar
            // fixture tidak bergantung pada akun yang belum dibuat.
            'dibuat_oleh' => null,
        ]);

        foreach ($entries as $entry) {
            PembayaranHonorDetail::create([
                'id' => (string) Str::uuid(),
                'pembayaran_honor_id' => $pembayaran->id,
                'ledger_entry_id' => $entry->id,
                'nominal_dibayar' => 950_000,
            ]);
        }

        app(HutangPajakService::class)->createFromPembayaran($pembayaran, self::USER_ID);

        return $pembayaran;
    }
}
