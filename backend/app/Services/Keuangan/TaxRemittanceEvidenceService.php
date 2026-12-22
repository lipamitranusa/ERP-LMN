<?php

namespace App\Services\Keuangan;

use App\Exceptions\TaxRemittanceEvidenceException;
use App\Models\AkunPengguna;
use App\Models\AuditTrail;
use App\Models\HutangPajak;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Penyimpanan dan verifikasi bukti setor pajak.
 *
 * Bukti setor disimpan di `audit_trail` — bukan tabel baru. Alasannya:
 * batch ini tidak diizinkan membuat migrasi baru, dan jejak audit sudah
 * menyimpan aktor, tenant, waktu, dan payload JSON yang cukup untuk
 * merekonstruksi bukti.
 *
 * Konsep yang dipisahkan secara tegas:
 *
 *   1. **Belum terverifikasi** — ada dokumen/klaim setor, tapi belum
 *      diperiksa. Status kewajiban belum berubah.
 *   2. **Sudah terverifikasi, jurnal belum ada** — bukti sudah
 *      diterima, tetapi kredit bank belum diposting. Kewajiban sudah
 *      bisa ditandai lunas; jurnal settlement menyusul.
 *   3. **Selesai secara akuntansi** — bukti terverifikasi **dan**
 *      jurnal settlement sudah ter-commit.
 *
 * Unggah berkas **bukan** verifikasi: berkas hanya disimpan sebagai
 * lampiran bukti, sedangkan penerimaan bukti menentukan
 * `nomor_referensi`, `tanggal_setor` aktual, `nominal_setor`, dan
 * identitas verifikator.
 */
final class TaxRemittanceEvidenceService
{
    public const AKSI = 'hutang_pajak.bukti_setor.terverifikasi';

    /**
     * Verifikasi bukti setor untuk satu kewajiban.
     *
     * Fail-closed: kalau ada satu saja pemeriksaan yang gagal, tidak
     * ada yang ditulis dan exception dilempar.
     *
     * @param  array{nominal_setor?: string, nomor_referensi?: string, tanggal_setor?: string, jenis_bukti?: string, path_bukti?: ?string}  $payload
     *
     * @throws TaxRemittanceEvidenceException
     */
    public function verifikasi(HutangPajak $hutang, array $payload, string $verifierId): TaxRemittanceProof
    {
        $tenant = app(TaxProvenanceResolver::class)->resolve($hutang->id)['tenant_id'];

        if ($tenant === null) {
            throw TaxRemittanceEvidenceException::alasan(
                'tenant pemilik kewajiban tidak dapat dibuktikan; bukti tidak bisa diverifikasi.',
                $hutang->id,
            );
        }

        $this->assertVerifikatorBerwenang($verifierId, $hutang->id, (string) $tenant);

        // Verifikasi dilakukan dalam satu transaksi yang mengunci baris
        // kewajiban. Dua proses yang memverifikasi bukti untuk
        // kewajiban yang sama tidak boleh sama-sama membaca "belum ada
        // bukti" lalu sama-sama menulis bukti yang bertentangan.
        //
        // Urutan kunci: baris kewajiban -> baris jejak audit.
        return DB::transaction(function () use ($hutang, $payload, $verifierId, $tenant): TaxRemittanceProof {
            HutangPajak::withoutGlobalScope('lembaga')
                ->where('id', $hutang->id)
                ->lockForUpdate()
                ->first();

            $bukti = new TaxRemittanceProof(
                hutangId: $hutang->id,
                tenantId: $tenant,
                nominalSetor: (string) ($payload['nominal_setor'] ?? ''),
                nomorReferensi: (string) ($payload['nomor_referensi'] ?? ''),
                tanggalSetor: (string) ($payload['tanggal_setor'] ?? ''),
                jenisBukti: (string) ($payload['jenis_bukti'] ?? ''),
                verifierId: $verifierId,
                pathBukti: isset($payload['path_bukti']) ? (string) $payload['path_bukti'] : null,
                diverifikasiPada: Carbon::now()->toDateTimeString(),
            );

            if ($bukti->tenantId !== (string) $tenant) {
                throw TaxRemittanceEvidenceException::alasan(
                    'tenant pada bukti tidak sama dengan tenant pemilik kewajiban.',
                    $hutang->id,
                );
            }

            $this->assertNominalTidakMelebihiKewajiban($hutang, $bukti);
            $this->assertReferensiBelumDipakai($hutang, $bukti);

            $ada = $this->cariTerkunci($hutang);

            if ($ada !== null) {
                if ($ada->samaDengan($bukti)) {
                    // Retry idempotent: bukti yang sama dikembalikan apa
                    // adanya, tanpa menulis jejak kedua.
                    return $ada;
                }

                throw TaxRemittanceEvidenceException::alasan(
                    'kewajiban ini sudah punya bukti setor terverifikasi dengan data yang berbeda; '
                    .'bukti yang bertentangan tidak diterima.',
                    $hutang->id,
                );
            }

            $this->simpan($bukti);

            return $bukti;
        });
    }

    /**
     * Bukti terverifikasi terakhir untuk satu kewajiban, atau `null`.
     */
    public function cari(HutangPajak $hutang): ?TaxRemittanceProof
    {
        $row = AuditTrail::withoutGlobalScope('lembaga')
            ->where('aksi', self::AKSI)
            ->where('target_type', 'HutangPajak')
            ->where('target_id', $hutang->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if (! $row) {
            return null;
        }

        $payload = $row->data_sesudah;

        if (! is_array($payload)) {
            return null;
        }

        return TaxRemittanceProof::dariArray($payload);
    }

    /**
     * Bukti terverifikasi terakhir untuk satu kewajiban, dibaca dengan
     * kunci baris.
     *
     * Dipakai di dalam transaksi verifikasi supaya pembacaan melihat
     * data yang sudah ter-commit proses lain, bukan salinan lama.
     */
    private function cariTerkunci(HutangPajak $hutang): ?TaxRemittanceProof
    {
        $row = AuditTrail::withoutGlobalScope('lembaga')
            ->where('aksi', self::AKSI)
            ->where('target_type', 'HutangPajak')
            ->where('target_id', $hutang->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (! $row) {
            return null;
        }

        $payload = $row->data_sesudah;

        if (! is_array($payload)) {
            return null;
        }

        return TaxRemittanceProof::dariArray($payload);
    }

    /**
     * Apakah kewajiban sudah punya bukti setor terverifikasi.
     */
    public function sudahDiverifikasi(HutangPajak $hutang): bool
    {
        return $this->cari($hutang) !== null;
    }

    /**
     * Bukti terverifikasi untuk banyak kewajiban sekaligus.
     *
     * Dipakai oleh daftar hutang supaya tidak terjadi satu query per
     * baris.
     *
     * @param  array<int, string>  $hutangIds
     * @return array<string, TaxRemittanceProof>
     */
    public function cariBanyak(array $hutangIds): array
    {
        $hutangIds = array_values(array_filter($hutangIds, static fn ($id): bool => is_string($id) && $id !== ''));

        if ($hutangIds === []) {
            return [];
        }

        $rows = AuditTrail::withoutGlobalScope('lembaga')
            ->where('aksi', self::AKSI)
            ->where('target_type', 'HutangPajak')
            ->whereIn('target_id', $hutangIds)
            ->orderBy('created_at')
            ->get();

        $hasil = [];

        foreach ($rows as $row) {
            $payload = $row->data_sesudah;

            if (! is_array($payload)) {
                continue;
            }

            $bukti = TaxRemittanceProof::dariArray($payload);

            if ($bukti !== null) {
                $hasil[$bukti->hutangId] = $bukti;
            }
        }

        return $hasil;
    }

    // ─── Pemeriksaan ──────────────────────────────────────────────────────

    /**
     * Verifikator harus akun yang benar-benar ada, berstatus aktif, dan
     * milik tenant pemilik kewajiban.
     *
     * Identitas verifikator tidak boleh dikarang: kalau akunnya tidak
     * ada, bukti ditolak. Verifikator dari tenant lain juga ditolak —
     * bukti setor milik satu lemma tidak boleh dicatat atas nama akun
     * lemma yang berbeda.
     */
    private function assertVerifikatorBerwenang(string $verifierId, string $hutangId, string $tenantId): void
    {
        if (trim($verifierId) === '') {
            throw TaxRemittanceEvidenceException::alasan(
                'verifikator wajib diisi.',
                $hutangId,
            );
        }

        $akun = AkunPengguna::withoutGlobalScope('lembaga')
            ->where('id', $verifierId)
            ->first();

        if (! $akun) {
            throw TaxRemittanceEvidenceException::alasan(
                sprintf('akun verifikator "%s" tidak ditemukan.', $verifierId),
                $hutangId,
            );
        }

        if ($akun->status_akun !== 'Aktif') {
            throw TaxRemittanceEvidenceException::alasan(
                sprintf('akun verifikator "%s" tidak aktif.', $verifierId),
                $hutangId,
            );
        }

        if (! $this->akunMilikTenant($akun, $tenantId)) {
            throw TaxRemittanceEvidenceException::alasan(
                sprintf(
                    'akun verifikator "%s" bukan milik tenant pemilik kewajiban.',
                    $verifierId,
                ),
                $hutangId,
            );
        }
    }

    /**
     * Apakah akun terikat dengan lemma pemilik kewajiban.
     */
    private function akunMilikTenant(AkunPengguna $akun, string $tenantId): bool
    {
        if ((string) $akun->lembaga_id === $tenantId) {
            return true;
        }

        return $akun->lembagas()->where('lembaga.id', $tenantId)->exists();
    }

    /**
     * Nominal setor tidak boleh melebihi nilai kewajiban itu sendiri.
     */
    private function assertNominalTidakMelebihiKewajiban(HutangPajak $hutang, TaxRemittanceProof $bukti): void
    {
        $nilaiKewajiban = TaxAngka::uang((string) $hutang->jumlah_pajak, 'nilai kewajiban');

        if (bccomp($bukti->nominalSetor, $nilaiKewajiban, TaxAngka::SCALA_UANG) > 0) {
            throw TaxRemittanceEvidenceException::alasan(
                sprintf(
                    'nominal setor (%s) melebihi nilai kewajiban (%s).',
                    $bukti->nominalSetor,
                    $nilaiKewajiban,
                ),
                $hutang->id,
            );
        }
    }

    /**
     * Satu nomor referensi transaksi tidak boleh dipakai untuk dua
     * kewajiban yang berbeda.
     */
    private function assertReferensiBelumDipakai(HutangPajak $hutang, TaxRemittanceProof $bukti): void
    {
        $pemakai = AuditTrail::withoutGlobalScope('lembaga')
            ->where('aksi', self::AKSI)
            ->where('target_type', 'HutangPajak')
            ->where('target_id', '!=', $hutang->id)
            ->get()
            ->first(function (AuditTrail $row) use ($bukti): bool {
                $payload = $row->data_sesudah;

                return is_array($payload)
                    && ($payload['nomor_referensi'] ?? null) === $bukti->nomorReferensi;
            });

        if ($pemakai !== null) {
            throw TaxRemittanceEvidenceException::alasan(
                sprintf(
                    'nomor referensi "%s" sudah dipakai untuk kewajiban #%s.',
                    $bukti->nomorReferensi,
                    $pemakai->target_id,
                ),
                $hutang->id,
            );
        }
    }

    /**
     * Simpan bukti sebagai jejak audit.
     */
    private function simpan(TaxRemittanceProof $bukti): void
    {
        DB::transaction(function () use ($bukti): void {
            AuditTrail::create([
                'aktor_id' => $bukti->verifierId,
                'aksi' => self::AKSI,
                'target_type' => 'HutangPajak',
                'target_id' => $bukti->hutangId,
                'lembaga_id' => $bukti->tenantId,
                'data_sebelum' => null,
                'data_sesudah' => $bukti->toArray(),
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        });
    }
}
