<?php

namespace Tests\Feature;

use App\Models\AkunPengguna;
use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\Lembaga;
use App\Models\Role;
use App\Models\SiklusAkreditasi;
use App\Models\TenagaAhli;
use App\Services\Keuangan\AccrualJournalService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Batch C.4 — endpoint pembatalan entitlement honor & rekonsiliasi GL↔honor.
 *
 * Yang diuji:
 *   1. Otorisasi: tanpa autentikasi (401) dan tanpa privilege (403).
 *   2. Isolasi tenant: entry lembaga lain tidak terlihat (404).
 *   3. Fail-closed: entitlement yang sudah dibayar ditolak (422).
 *   4. Jalur yang berhasil membalik akrual dan melaporkan jurnal pembalik.
 *   5. Rekonsiliasi bersifat read-only.
 */
class HonorAccountingApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        session([
            'lembaga_id' => AkunPengguna::where('email', 'keuangan@lembaga.local')
                ->firstOrFail()->lembaga_id,
        ]);
    }

    private function actingAsKeuangan(): static
    {
        return $this->actingAs(AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail(), 'sanctum');
    }

    private function keuanganId(): string
    {
        return AkunPengguna::where('email', 'keuangan@lembaga.local')->firstOrFail()->id;
    }

    /**
     * Entry honor milik lembaga aktif, lengkap dengan jurnal akrualnya.
     */
    private function buatEntryHonorDenganAkrual(Lembaga $lembaga, float $bruto = 1_000_000, float $pph = 0): LedgerEntry
    {
        $entry = $this->buatEntryHonor($lembaga, $bruto, $pph);

        app(AccrualJournalService::class)->recordBebanHonor($entry, $this->keuanganId());

        return $entry;
    }

    /**
     * Entry honor tanpa jurnal akrual — dipakai untuk kasus lintas tenant,
     * di mana endpoint harus menolak sebelum menyentuh akuntansi.
     */
    private function buatEntryHonor(Lembaga $lembaga, float $bruto = 1_000_000, float $pph = 0): LedgerEntry
    {
        $faskes = AkunPengguna::withoutGlobalScope('lembaga')->whereNotNull('faskes_id')->firstOrFail()->faskes;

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
            'nomor_induk_surveior' => 'NIS-API-'.strtoupper(Str::random(5)),
            'nama' => 'Surveior API Honor',
            'peran' => 'surveior',
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
            'lembaga_id' => $lembaga->id,
        ]);

        $entry = LedgerEntry::create([
            'id' => (string) Str::uuid(),
            'siklus_id' => $siklus->id,
            'tipe' => LedgerEntry::TIPE_AP_HONOR_SURVEIOR,
            'status_pembayaran' => LedgerEntry::STATUS_BELUM_DIBAYAR,
            'nominal_bruto' => $bruto,
            'potongan_ppn' => 0,
            'potongan_pph' => $pph,
            'nominal_neto' => $bruto - $pph,
            'detail' => ['penerima_nama' => 'Surveior API Honor'],
            'penerima_tenaga_ahli_id' => $surveior->id,
            'created_at' => now()->toDateString(),
        ]);

        return $entry;
    }

    // ─── Otorisasi ──────────────────────────────────────────────────────

    public function test_pembatalan_entitlement_menolak_tanpa_autentikasi(): void
    {
        $entry = $this->buatEntryHonorDenganAkrual(Lembaga::findOrFail(session('lembaga_id')));

        $this->postJson("/api/keuangan/ap-honor/entries/{$entry->id}/cancel-entitlement", [
            'alasan' => 'Tanpa autentikasi',
        ])->assertUnauthorized();
    }

    public function test_pembatalan_entitlement_menolak_aktor_tanpa_privilege(): void
    {
        $entry = $this->buatEntryHonorDenganAkrual(Lembaga::findOrFail(session('lembaga_id')));

        $tanpaHak = $this->buatAktorTanpaPrivilege();

        $this->actingAs($tanpaHak, 'sanctum')
            ->postJson("/api/keuangan/ap-honor/entries/{$entry->id}/cancel-entitlement", [
                'alasan' => 'Aktor tanpa privilege',
            ])
            ->assertForbidden();

        // Akrual tidak boleh tersentuh oleh request yang ditolak.
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->count()
        );
    }

    public function test_rekonsiliasi_menolak_tanpa_autentikasi(): void
    {
        $this->getJson('/api/keuangan/ap-honor/rekonsiliasi')->assertUnauthorized();
    }

    public function test_rekonsiliasi_menolak_aktor_tanpa_privilege(): void
    {
        $tanpaHak = $this->buatAktorTanpaPrivilege();

        $this->actingAs($tanpaHak, 'sanctum')
            ->getJson('/api/keuangan/ap-honor/rekonsiliasi')
            ->assertForbidden();
    }

    // ─── Isolasi tenant ────────────────────────────────────────────────

    public function test_pembatalan_entitlement_menolak_entry_lembaga_lain(): void
    {
        $lembagaAktif = Lembaga::findOrFail(session('lembaga_id'));

        // Entry milik lembaga lain.
        $lembagaLain = Lembaga::create([
            'id' => (string) Str::uuid(),
            'nama' => 'Lembaga Lain',
        ]);
        $entryLain = $this->buatEntryHonor($lembagaLain);

        // Aktor tetap milik lembaga aktif.
        session(['lembaga_id' => $lembagaAktif->id]);

        $this->actingAsKeuangan()
            ->postJson("/api/keuangan/ap-honor/entries/{$entryLain->id}/cancel-entitlement", [
                'alasan' => 'Entry milik lembaga lain',
            ])
            ->assertNotFound();

        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->count(),
            'Entry lembaga lain tidak boleh bisa dibatalkan dari tenant lain.'
        );

        $entryLain->refresh();
        $this->assertSame(
            LedgerEntry::STATUS_BELUM_DIBAYAR,
            $entryLain->status_pembayaran,
            'Entry lembaga lain tidak boleh berubah statusnya.'
        );
    }

    // ─── Fail-closed ───────────────────────────────────────────────────

    public function test_pembatalan_entitlement_menolak_entitlement_yang_sudah_dibayar(): void
    {
        $entry = $this->buatEntryHonorDenganAkrual(Lembaga::findOrFail(session('lembaga_id')));

        $entry->forceFill([
            'status_pembayaran' => LedgerEntry::STATUS_LUNAS,
            'tanggal_dibayar' => now()->toDateString(),
        ])->save();

        $this->actingAsKeuangan()
            ->postJson("/api/keuangan/ap-honor/entries/{$entry->id}/cancel-entitlement", [
                'alasan' => 'Sudah dibayar',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $pesan) => str_contains($pesan, 'sudah dibayar'));
    }

    public function test_pembatalan_entitlement_menolak_tanpa_alasan(): void
    {
        $entry = $this->buatEntryHonorDenganAkrual(Lembaga::findOrFail(session('lembaga_id')));

        $this->actingAsKeuangan()
            ->postJson("/api/keuangan/ap-honor/entries/{$entry->id}/cancel-entitlement", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('alasan');
    }

    // ─── Jalur berhasil ───────────────────────────────────────────────

    public function test_pembatalan_entitlement_berhasil_membalik_akrual(): void
    {
        $entry = $this->buatEntryHonorDenganAkrual(Lembaga::findOrFail(session('lembaga_id')));

        $res = $this->actingAsKeuangan()
            ->postJson("/api/keuangan/ap-honor/entries/{$entry->id}/cancel-entitlement", [
                'alasan' => 'Penerima tidak memenuhi syarat',
            ])
            ->assertOk();

        $this->assertSame(
            LedgerEntry::STATUS_DIBATALKAN,
            $res->json('data.status_pembayaran')
        );
        $this->assertNotNull($res->json('data.jurnal_pembalik'), 'Nomor jurnal pembalik harus dilaporkan.');

        $entry->refresh();
        $this->assertSame(LedgerEntry::STATUS_DIBATALKAN, $entry->status_pembayaran);

        // Beban honor kembali nol, utang honor kembali nol, bank tidak bergerak.
        $beban = Coa::where('kode', '5101')->firstOrFail();
        $utang = Coa::where('kode', '2107')->firstOrFail();

        $this->assertEqualsWithDelta(0.0, $this->glNetto($beban->id), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->glNetto($utang->id), 0.01);
    }

    // ─── Rekonsiliasi ──────────────────────────────────────────────────

    public function test_rekonsiliasi_read_only_tidak_mengubah_data(): void
    {
        $lembaga = Lembaga::findOrFail(session('lembaga_id'));
        $entry = $this->buatEntryHonorDenganAkrual($lembaga);

        $sebelum = [
            'jurnal' => JurnalUmum::withoutGlobalScope('lembaga')->count(),
            'detail' => DB::table('jurnal_umum_detail')->count(),
            'entry' => LedgerEntry::withoutGlobalScope('lembaga')->count(),
            'pajak' => DB::table('hutang_pajak')->count(),
        ];

        $res = $this->actingAsKeuangan()
            ->getJson('/api/keuangan/ap-honor/rekonsiliasi')
            ->assertOk();

        $data = $res->json('data');
        $this->assertSame($lembaga->id, $data['lembaga_id']);
        $this->assertArrayHasKey('ringkasan', $data);
        $this->assertArrayHasKey('temuan', $data);
        $this->assertNotEmpty($data['as_of']);

        $this->assertSame($sebelum['jurnal'], JurnalUmum::withoutGlobalScope('lembaga')->count());
        $this->assertSame($sebelum['detail'], DB::table('jurnal_umum_detail')->count());
        $this->assertSame($sebelum['entry'], LedgerEntry::withoutGlobalScope('lembaga')->count());
        $this->assertSame($sebelum['pajak'], DB::table('hutang_pajak')->count());

        // Entry honor yang sudahDiakrual harus konsisten: tidak ada temuan
        // "akrual tidak ada" untuk entry ini.
        $kode = collect($data['temuan'])->pluck('kode')->all();
        $this->assertNotContains('akrual_tidak_ada', $kode, 'Entry terakrual tidak boleh dilaporkan sebagai belum terakrual.');
        $this->assertNotNull($entry);
    }

    // ─── Helper ────────────────────────────────────────────────────────

    /**
     * Akun pengguna dengan peran tanpa privilege apa pun.
     */
    private function buatAktorTanpaPrivilege(): AkunPengguna
    {
        $peran = Role::create([
            'id' => (string) Str::uuid(),
            'nama_role' => 'Peran Tanpa Privilege C4',
        ]);

        return AkunPengguna::unguarded(fn (): AkunPengguna => AkunPengguna::create([
            'id' => (string) Str::uuid(),
            'email' => 'tanpa-hak-'.substr(Str::random(6), 0, 6).'@test.local',
            'username' => 'tanpa-hak-'.substr(Str::random(6), 0, 6),
            'password_hash' => bcrypt('password'),
            'role_id' => $peran->id,
            'nama' => 'Aktor Tanpa Privilege',
            'status_akun' => 'Aktif',
            'lembaga_id' => session('lembaga_id'),
        ]));
    }

    private function glNetto(string $coaId): float
    {
        $query = DB::table('jurnal_umum_detail')
            ->join('jurnal_umum', 'jurnal_umum.id', '=', 'jurnal_umum_detail.jurnal_umum_id')
            ->where('jurnal_umum_detail.coa_id', $coaId)
            ->where('jurnal_umum.lembaga_id', session('lembaga_id'));

        return (float) $query->sum('jurnal_umum_detail.debit') - (float) $query->sum('jurnal_umum_detail.kredit');
    }
}
