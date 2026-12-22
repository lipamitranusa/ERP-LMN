<?php

namespace Tests\Fixtures;

use App\Models\AkunPengguna;
use App\Models\Faskes;
use App\Models\HistoriAntrianPenugasan;
use App\Models\JenisFaskes;
use App\Models\KonfigurasiPajak;
use App\Models\KonfigurasiPenugasan;
use App\Models\Lembaga;
use App\Models\Role;
use App\Models\TenagaAhli;
use App\Services\Rekomendasi\DefaultReksaService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Fixture alur kerja yang dipakai suite yang menguji modul penugasan,
 * pendaftaran, verifikasi, dan kontrak pembayaran.
 *
 * Prinsipnya:
 *   - Tenant harus eksplisit. Setiap model yang dibuat test harus punya
 *     lemma yang valid, dan session harus menunjuk lemma itu — kalau tidak,
 *     global scope `BelongsToLembaga` menyembunyikan data yang baru dibuat.
 *   - Fixture harus deterministik dan tidak bergantung pada urutan insert.
 *   - Test tidak boleh menyentuh penyimpanan production.
 */
trait WorkflowFixtures
{
    protected function seedWorkflowFixtures(): void
    {
        $this->seed(DatabaseSeeder::class);

        $contacts = AkunPengguna::whereHas('role', fn ($query) => $query->where('nama_role', 'Faskes'))->get();
        foreach ($contacts as $contact) {
            $lembaga = Lembaga::findOrFail($contact->lembaga_id);
            if ($contact->faskes_id === null) {
                $jenis = JenisFaskes::where('kode', str_contains($contact->email, 'puskesmas') ? 'PUSKESMAS' : 'KLINIK')->firstOrFail();
                $faskes = Faskes::firstOrCreate(
                    ['email' => $contact->email, 'lembaga_id' => $lembaga->id],
                    [
                        'nama' => str_replace('Kontak ', '', $contact->nama),
                        'jenis_faskes_id' => $jenis->id,
                        'alamat' => 'Jl. Fixture Pengujian',
                        'telepon' => '081200000000',
                        'status' => 'aktif',
                    ],
                );
                $contact->forceFill(['faskes_id' => $faskes->id])->save();
            }
            $this->assertSame($lembaga->id, $contact->faskes()->firstOrFail()->lembaga_id);
            $contact->lembagas()->syncWithoutDetaching([$lembaga->id]);
        }

        session(['lembaga_id' => $this->workflowLembaga()->id]);

        $this->ensureKonfigurasiPajakForActiveLembaga();

        // AttachmentService menulis ke disk 'r2'. Tanpa fake, test akan
        // menulis file ke bucket production. Disk fake membuat penulisan
        // berlangsung di direktori sementara milik test.
        Storage::fake('r2');
    }

    protected function workflowLembaga(): Lembaga
    {
        $contact = AkunPengguna::where('email', 'klinik-sejahtera@faskes.local')->firstOrFail();

        return Lembaga::findOrFail($contact->lembaga_id);
    }

    /**
     * Keluarkan seluruh tenaga ahli hasil seeder dari antrean penugasan.
     *
     * Daftar nominal seeding (NS-0001, SRV-0002, ...) pernah usang —
     * tenaga ahli baru yang ditambahkan seeder ikut masuk antrean dan
     * mengalahkan kandidat milik test. Menandai semua TA seeder secara
     * menyeluruh membuat test menjadi satu-satunya sumber kandidat.
     *
     * Dipanggil dari setUp, SEBELUM test membuat TA sendiri: seluruh TA
     * yang ada saat pemanggilan ini adalah milik seeder.
     *
     * Suite yang menguji antrean penugasan memanggilnya secara eksplisit
     * di setUp — urutan pemanggilan itu penting.
     */
    protected function excludeSeededTenagaAhliFromQueue(): void
    {
        $seededIds = TenagaAhli::withoutGlobalScope('lembaga')->pluck('id');

        TenagaAhli::withoutGlobalScope('lembaga')
            ->whereIn('peran', ['surveior', 'kedua'])
            ->where('status_penugasan_saat_ini', '!=', 'sedang_bertugas')
            ->update(['status_penugasan_saat_ini' => 'sedang_bertugas']);

        HistoriAntrianPenugasan::withoutGlobalScope('lembaga')
            ->whereIn('tenaga_ahli_id', $seededIds)
            ->update(['nomor_urut' => 999]);
    }

    /**
     * Buat akun reksa (default rekomendator) milik lemma aktif beserta
     * tenaga ahlinya, lalu daftarkan sebagai default reksa lemma itu.
     *
     * Persetujuan rekomendasi hanya menerima default reksa lemma aktif,
     * jadi fixture harus mendaftarkannya lewat KonfigurasiPenugasan —
     * bukan sekadar erwartasi role Rekomendator.
     */
    protected function makeDefaultReksa(): AkunPengguna
    {
        $lembagaId = session('lembaga_id');
        $role = Role::where('nama_role', 'Rekomendator')->firstOrFail();

        $tenagaAhli = TenagaAhli::create([
            'id' => (string) Str::uuid(),
            'nomor_induk_surveior' => 'NIS-REKSA-'.Str::upper(Str::random(6)),
            'nama' => 'Reksa Test',
            'peran' => TenagaAhli::PERAN_REKOMENDATOR,
            'status_aktif' => 'Aktif',
            'status_penugasan_saat_ini' => 'tidak_bertugas',
        ]);

        $akun = AkunPengguna::create([
            'id' => (string) Str::uuid(),
            'email' => 'reksa-test-'.Str::lower(Str::random(8)).'@test.local',
            'username' => 'reksa-test-'.Str::lower(Str::random(6)),
            'password_hash' => Hash::make('password'),
            'role_id' => $role->id,
            'nama' => 'Reksa Test',
            'tenaga_ahli_id' => $tenagaAhli->id,
            'faskes_id' => null,
            'status_akun' => 'Aktif',
        ]);
        $akun->lembagas()->syncWithoutDetaching([$lembagaId]);

        KonfigurasiPenugasan::set(
            DefaultReksaService::KUNCI,
            $akun->id,
            $lembagaId,
            'Default reksa untuk pengujian',
        );

        return $akun;
    }

    /**
     * Tarif pajak pada seeder menempel pada lemma LAMDAKU, sedangkan akun
     * demo pada lemma LIPA MITRA NUSA. Tanpa tarif pada lemma aktif,
     * endpoint konfigurasi pajak aktif mengembalikan null.
     *
     * Disalin ke lemma aktif (bukan ke seed) supaya data demo tetap utuh.
     */
    protected function ensureKonfigurasiPajakForActiveLembaga(): void
    {
        $lembagaId = session('lembaga_id');
        if ($lembagaId === null) {
            return;
        }

        $existing = KonfigurasiPajak::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->pluck('jenis_pajak')
            ->all();

        foreach (['ppn', 'pph21'] as $jenis) {
            if (in_array($jenis, $existing, true)) {
                continue;
            }

            $source = KonfigurasiPajak::withoutGlobalScope('lembaga')
                ->where('jenis_pajak', $jenis)
                ->orderByDesc('berlaku_sejak')
                ->first();

            if ($source === null) {
                continue;
            }

            $clone = $source->replicate();
            $clone->id = (string) Str::uuid();
            $clone->lembaga_id = $lembagaId;
            $clone->save();
        }
    }
}
