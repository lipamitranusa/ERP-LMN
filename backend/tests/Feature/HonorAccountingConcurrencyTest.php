<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalUmum;
use App\Models\LedgerEntry;
use App\Models\PembayaranHonor;
use App\Models\PembayaranHonorDetail;
use App\Models\TenagaAhli;
use App\Services\Keuangan\AccrualJournalService;
use App\Services\Keuangan\SettlementJournalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concurrency\ConcurrencyTestHarness;
use Tests\Fixtures\AccountingFixtures;
use Tests\TestCase;

/**
 * Batch C.4 — konkurensi multi-proses yang **sungguhan** pada jalur honor.
 *
 * ## Kenapa proses terpisah
 *
 * Pengujian konkurensi di dalam satu proses PHP tidak menguji apa pun: dua
 * permintaan dalam satu proses selalu diserialisasi, jadi perebutan kunci
 * baris tidak pernah terjadi. Test ini karena itu menjalankan **proses PHP
 * terpisah** (`tests/Concurrency/worker_honor.php`) yang berlomba pada baris
 * yang sama di database yang sama, dengan barrier yang dilepas bareng.
 *
 * ## Isolasi
 *
 * Test ini **tidak** memakai `RefreshDatabase`: fixture harus benar-benar
 * di-*commit* supaya proses lain bisa melihatnya. Baris fixture dihapus
 * sendiri pada `tearDown()`.
 *
 * ## Yang diuji
 *
 *   1. Dua pembatalan entitlement berebut → **tepat satu** jurnal pembalik.
 *   2. Persetujuan pembayaran berebut dengan pembatalan entitlement →
 *      pembatalan ditolak, akuntansi tetap utuh (safety proof).
 *   3. Dua pembatalan request pembayaran berebut → tidak ada jurnal
 *      pembalik settlement, state konsisten.
 *
 * @group batch-c4
 */
class HonorAccountingConcurrencyTest extends TestCase
{
    use AccountingFixtures;
    use ConcurrencyTestHarness;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanHarnessKonkurensi();
    }

    protected function tearDown(): void
    {
        $this->bersihkanFixture();
        $this->hapusBerkasKerja();

        parent::tearDown();
    }

    protected function evidencePrefix(): string
    {
        return 'C4';
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 1 — dua pembatalan entitlement berebut
    // ═══════════════════════════════════════════════════════════════════

    public function test_dua_pembatalan_entitlement_berebut_hanya_satu_jurnal_pembalik(): void
    {
        $entry = $this->siapkanHonor();

        $hasil = $this->jalankan([
            [
                'jumlah' => 2,
                'worker' => 'tests/Concurrency/worker_honor.php',
                'payload' => $this->payloadHonor('batal_entitlement', [
                    'ledger_entry_id' => $entry->id,
                ]),
            ],
        ]);

        // Tepat satu jurnal pembalik, berapa pun worker yang menang.
        $pembalik = JurnalUmum::withoutGlobalScope('lembaga')
            ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
            ->where('ref_id', $entry->id)
            ->get();

        $this->assertCount(
            1,
            $pembalik,
            sprintf('Harus ada tepat satu jurnal pembalik. Aktual: %d.%s', $pembalik->count(), $this->ringkas($hasil))
        );

        // Jurnal akrual asli tetap ada dan tidak berubah.
        $this->assertSame(
            1,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR)
                ->where('ref_id', $entry->id)
                ->count()
        );

        // Delta akun: beban 0, utang honor 0, bank tidak bergerak.
        $this->assertEqualsWithDelta(0.0, $this->glNetto($this->coa('5101')->id), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->glNetto($this->coa('2107')->id), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->glNetto($this->coa('1102')->id), 0.01);

        $entry->refresh();
        $this->assertSame(LedgerEntry::STATUS_DIBATALKAN, $entry->status_pembayaran);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 2 — persetujuan pembayaran berebut dengan pembatalan
    // ═══════════════════════════════════════════════════════════════════

    public function test_persetujuan_pembayaran_berebut_dengan_pembatalan_entitlement_tidak_menggagalkan_akuntansi(): void
    {
        $entry = $this->siapkanHonor();
        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);

        $hasil = $this->jalankan([
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_honor.php',
                'payload' => $this->payloadHonor('setujui_request', [
                    'pembayaran_id' => $pembayaran->id,
                ]),
            ],
            [
                'jumlah' => 1,
                'worker' => 'tests/Concurrency/worker_honor.php',
                'payload' => $this->payloadHonor('batal_entitlement', [
                    'ledger_entry_id' => $entry->id,
                ]),
            ],
        ]);

        // Pembatalan entitlement harus ditolak: entry ada di request
        // pembayaran, jadi akuntansi tidak boleh dibalik di tengah
        // perjalanan pembayaran.
        $batal = $this->cariHasil($hasil, 'batal_entitlement');
        $this->assertFalse($batal['sukses'], 'Pembatalan entitlement harus ditolak saat request pembayaran aktif.');
        // Pesan penolakan boleh menyebut request pembayaran yang masih
        // aktif, atau entry yang keburu terkunci sebagai lunas — keduanya
        // adalah fail-closed yang benar.
        $this->assertTrue(
            str_contains($batal['pesan'], 'request pembayaran aktif')
                || str_contains($batal['pesan'], 'tidak boleh dibatalkan'),
            'Penolakan pembatalan entitlement harus menjelaskan fail-closed-nya. Pesan: '.$batal['pesan']
        );

        // Tidak boleh ada jurnal pembalik untuk entitlement ini.
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->where('ref_id', $entry->id)
                ->count()
        );

        // Akrual asli tetap utuh: beban dan utang honor tidak berubah.
        $this->assertEqualsWithDelta(1_000_000.0, $this->glNetto($this->coa('5101')->id), 0.01);
        $this->assertEqualsWithDelta(-1_000_000.0, $this->glNetto($this->coa('2107')->id), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->glNetto($this->coa('1102')->id), 0.01);

        $entry->refresh();
        $this->assertNotSame(LedgerEntry::STATUS_DIBATALKAN, $entry->status_pembayaran);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Skenario 3 — dua pembatalan request pembayaran berebut
    // ═══════════════════════════════════════════════════════════════════

    public function test_dua_pembatalan_request_pembayaran_berebut_tidak_membuat_jurnal_pembalik(): void
    {
        $entry = $this->siapkanHonor();
        $pembayaran = $this->buatPembayaranHonor($entry, 950_000);

        $hasil = $this->jalankan([
            [
                'jumlah' => 2,
                'worker' => 'tests/Concurrency/worker_honor.php',
                'payload' => $this->payloadHonor('batal_request', [
                    'pembayaran_id' => $pembayaran->id,
                ]),
            ],
        ]);

        // Pembatalan request pembayaran tidak boleh membuat jurnal apa pun.
        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', SettlementJournalService::REF_AP_HONOR_REVERSAL)
                ->where('ref_id', $pembayaran->id)
                ->count(),
            'Pembatalan request pembayaran tidak boleh membuat jurnal pembalik settlement.'
        );

        $this->assertSame(
            0,
            JurnalUmum::withoutGlobalScope('lembaga')
                ->where('ref_type', AccrualJournalService::REF_BEBAN_HONOR_REVERSAL)
                ->where('ref_id', $entry->id)
                ->count(),
            'Pembatalan request pembayaran tidak boleh membalik akrual honor.'
        );

        // Akrual asli tetap utuh dan bank tidak bergerak.
        $this->assertEqualsWithDelta(1_000_000.0, $this->glNetto($this->coa('5101')->id), 0.01);
        $this->assertEqualsWithDelta(-1_000_000.0, $this->glNetto($this->coa('2107')->id), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->glNetto($this->coa('1102')->id), 0.01);

        $entry->refresh();
        $this->assertSame(LedgerEntry::STATUS_BELUM_DIBAYAR, $entry->status_pembayaran);

        $pembayaran->refresh();
        $this->assertSame(
            PembayaranHonor::STATUS_DIBATALKAN,
            $pembayaran->status,
            'Request pembayaran harus berstatus dibatalkan.'.$this->ringkas($hasil)
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Payload worker honor.
     *
     * @param  array<string, mixed>  $tambahan
     * @return array<string, mixed>
     */
    private function payloadHonor(string $skenario, array $tambahan = []): array
    {
        return $this->payloadSkenario($skenario, self::AKTOR_UJI, $tambahan);
    }

    /**
     * Entry honor + jurnal akrualnya, dengan penerima yang sah.
     */
    private function siapkanHonor(float $bruto = 1_000_000, float $pph = 0): LedgerEntry
    {
        $this->makeLembaga();
        $this->makeStandardCoa();

        $siklus = $this->makeSiklus($this->makeFaskes());
        $entry = $this->makeHonorEntry($siklus, LedgerEntry::TIPE_AP_HONOR_SURVEIOR, $bruto, $pph);

        $entry->forceFill([
            'penerima_tenaga_ahli_id' => TenagaAhli::create([
                'id' => (string) Str::uuid(),
                'nomor_induk_surveior' => 'NIS-C4-'.Str::upper(Str::random(5)),
                'nama' => 'Penerima Uji C4',
                'peran' => 'surveior',
                'status_aktif' => 'Aktif',
                'status_penugasan_saat_ini' => 'tidak_bertugas',
                'lembaga_id' => session('lembaga_id'),
            ])->id,
        ])->save();

        app(AccrualJournalService::class)->recordBebanHonor($entry, self::AKTOR_UJI);

        return $entry;
    }

    private function buatPembayaranHonor(LedgerEntry $entry, float $nominal): PembayaranHonor
    {
        $pembayaran = PembayaranHonor::create([
            'id' => (string) Str::uuid(),
            'nomor_pembayaran' => 'BYR/C4/'.Str::upper(Str::random(4)),
            'tanggal_pembayaran' => now()->toDateString(),
            'metode' => PembayaranHonor::METODE_TRANSFER,
            'total_nominal' => $nominal,
            'status' => PembayaranHonor::STATUS_DRAFT,
            'dibuat_oleh' => self::AKTOR_UJI,
        ]);

        PembayaranHonorDetail::create([
            'id' => (string) Str::uuid(),
            'pembayaran_honor_id' => $pembayaran->id,
            'ledger_entry_id' => $entry->id,
            'nominal_dibayar' => $nominal,
        ]);

        return $pembayaran;
    }

    private function coa(string $kode): Coa
    {
        return Coa::where('kode', $kode)->firstOrFail();
    }

    /**
     * Hapus fixture C.4 — test ini tidak memakai `RefreshDatabase`, jadi
     * barisnya harus dibersihkan sendiri supaya tidak bocor ke test lain.
     */
    protected function bersihkanFixture(): void
    {
        $lembagaId = (string) session('lembaga_id');

        if ($lembagaId === '') {
            return;
        }

        $siklusIds = DB::table('siklus_akreditasi')->where('lembaga_id', $lembagaId)->pluck('id');
        $entryIds = $siklusIds->isEmpty()
            ? collect()
            : DB::table('ledger_entries')->whereIn('siklus_id', $siklusIds)->pluck('id');

        if ($entryIds->isNotEmpty()) {
            $jurnalIds = DB::table('jurnal_umum')
                ->where('lembaga_id', $lembagaId)
                ->pluck('id');

            DB::table('jurnal_umum_detail')->whereIn('jurnal_umum_id', $jurnalIds)->delete();
            DB::table('jurnal_umum')->whereIn('id', $jurnalIds)->delete();

            // Request pembayaran yang menempel pada entry fixture ikut
            // dibersihkan — hanya header milik fixture ini, supaya tidak
            // menyentuh request milik test lain.
            $pembayaranIds = DB::table('pembayaran_honor_detail')
                ->whereIn('ledger_entry_id', $entryIds)
                ->pluck('pembayaran_honor_id')
                ->unique();

            DB::table('hutang_pajak')->whereIn('ledger_entry_id', $entryIds)->delete();
            DB::table('pembayaran_honor_detail')->whereIn('ledger_entry_id', $entryIds)->delete();
            DB::table('ledger_entries')->whereIn('id', $entryIds)->delete();

            if ($pembayaranIds->isNotEmpty()) {
                DB::table('pembayaran_honor')->whereIn('id', $pembayaranIds)->delete();
            }
        }
        DB::table('tenaga_ahli')->where('lembaga_id', $lembagaId)->delete();
        DB::table('audit_trail')->where('lembaga_id', $lembagaId)->delete();
        DB::table('siklus_akreditasi')->where('lembaga_id', $lembagaId)->delete();
        DB::table('faskes')->where('lembaga_id', $lembagaId)->delete();

        DB::table('akun_pengguna_lembaga')->where('lembaga_id', $lembagaId)->delete();
        DB::table('akun_pengguna')->where('lembaga_id', $lembagaId)->delete();

        DB::table('coa')->where('lembaga_id', $lembagaId)->delete();

        // Counter jurnal dilindungi trigger, jadi penghapusan tenant
        // dilakukan lewat helper harness yang manages trigger tersebut.
        $this->hapusCounterDanTenant($lembagaId);
    }
}
