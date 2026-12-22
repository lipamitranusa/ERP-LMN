<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LaporanVerifikasi;
use App\Models\Penugasan;
use App\Models\VerifikasiItem;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * FR-4.2, FR-4.3, FR-4.4, FR-4.5, FR-4.6: Verifikasi Workspace.
 * Privilege: "Verifikasi"
 */
class VerifikasiWorkspaceController extends Controller
{
    /**
     * GET /api/verifikasi/workspace
     * Daftar workspace verifikasi milik tenaga ahli yang sedang login.
     *
     * Hanya penugasan verifikasi milik akun itu sendiri dan pada lembaga
     * aktif yang dikembalikan. Scope per-lembaga datang dari global scope
     * model; kepemilikan tenaga ahli disaring eksplisit di sini.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user?->tenaga_ahli_id) {
            return response()->json(['data' => []]);
        }

        $tenant = $user->activeLembagaId();
        abort_if($tenant === null, 404);

        $rows = LaporanVerifikasi::query()
            ->whereHas('verifikasiPenugasan', fn ($q) => $q->where('tenaga_ahli_id', $user->tenaga_ahli_id))
            ->with('verifikasiPenugasan.siklus')
            ->withCount('items')
            ->withCount(['items as items_terisi' => fn ($q) => $q->whereNotNull('nilai_final')])
            ->orderBy('created_at')
            ->get()
            ->map(fn (LaporanVerifikasi $lv) => [
                'id' => $lv->id,
                'status_final' => $lv->status_final,
                'status_rekomendasi' => $lv->status_rekomendasi,
                'siklus_id' => $lv->verifikasiPenugasan?->siklus_id,
                'siklus_status' => $lv->verifikasiPenugasan?->siklus?->status,
                'total_items' => (int) $lv->items_count,
                'items_terisi' => (int) $lv->items_terisi,
                'bisa_final' => $lv->isDraft() && (int) $lv->items_count === (int) $lv->items_terisi,
            ]);

        return response()->json(['data' => $rows]);
    }

    /**
     * GET /api/verifikasi/workspace/{laporanVerifikasi}
     * Ambil workspace verifikasi (FR-4.2: split-screen data).
     */
    public function show(Request $request, LaporanVerifikasi $laporanVerifikasi): JsonResponse
    {
        $this->pastikanMilikAkun($request, $laporanVerifikasi);

        $lv = $laporanVerifikasi->load(['items', 'laporan.penugasan.tenagaAhli']);

        return response()->json([
            'data' => $lv,
            'meta' => [
                'status_final' => $lv->status_final,
                'is_locked' => $lv->isFinal(),
                'all_items_filled' => $lv->allItemsFilled(),
            ],
        ]);
    }

    /**
     * PUT /api/verifikasi/items/{item}/nilai
     * FR-4.3: Set nilai sama (jika sesuai) atau ubah nilai + wajib isi komentar.
     * FR-4.4: Validasi wajib komentar jika nilai berubah.
     * Payload: { "nilai_final": "MK", "nilai_sesuai": true|false, "catatan": "..." }
     */
    public function updateNilai(Request $request, VerifikasiItem $item, AuditService $audit): JsonResponse
    {
        $lv = $item->laporanVerifikasi;

        $this->pastikanMilikAkun($request, $lv);

        if ($lv->isFinal()) {
            return response()->json(['message' => 'Verifikasi sudah final, tidak dapat diubah.'], 422);
        }

        $data = $request->validate([
            'nilai_final' => 'required|string|max:20',
            'nilai_sesuai' => 'sometimes|boolean',
            'catatan' => 'nullable|string|max:5000',
        ]);

        $nilaiChanged = $data['nilai_final'] !== $item->nilai_default;

        // FR-4.4: Wajib komentar jika nilai berubah (AC-3)
        if ($nilaiChanged && empty($data['catatan'])) {
            return response()->json([
                'message' => 'Kolom komentar WAJIB diisi jika nilai diubah.',
                'errors' => ['catatan' => ['Komentar diperlukan untuk perubahan nilai.']],
            ], 422);
        }

        $item->forceFill([
            'nilai_final' => $data['nilai_final'],
            'nilai_sesuai' => $data['nilai_sesuai'] ?? ($data['nilai_final'] === $item->nilai_default),
            'catatan' => $data['catatan'] ?? null,
            'filled_at' => $item->filled_at ?? now(),
        ])->save();

        $audit->record('verifikasi.nilai_ubah', null, $item, 'VerifikasiItem', $item->id);

        return response()->json([
            'data' => $item->fresh(),
            'message' => $nilaiChanged
                ? 'Nilai diperbarui.'
                : 'Nilai disamakan dengan default.',
        ]);
    }

    /**
     * PUT /api/verifikasi/items/{item}/nilai-sama
     * FR-4.3: Opsi "nilai sama" — langsung set nilai_final = nilai_default.
     * Tidak memerlukan komentar karena tidak ada perubahan.
     */
    public function nilaiSama(Request $request, VerifikasiItem $item, AuditService $audit): JsonResponse
    {
        $lv = $item->laporanVerifikasi;

        $this->pastikanMilikAkun($request, $lv);

        if ($lv->isFinal()) {
            return response()->json(['message' => 'Verifikasi sudah final, tidak dapat diubah.'], 422);
        }

        $item->forceFill([
            'nilai_final' => $item->nilai_default,
            'nilai_sesuai' => true,
            'catatan' => null,
            'filled_at' => $item->filled_at ?? now(),
        ])->save();

        $audit->record('verifikasi.nilai_sama', null, $item, 'VerifikasiItem', $item->id);

        return response()->json([
            'data' => $item->fresh(),
            'message' => 'Nilai disamakan dengan FA.',
        ]);
    }

    /**
     * POST /api/verifikasi/{laporanVerifikasi}/final
     * FR-4.5: Kunci hasil verifikasi permanen.
     * FR-4.6: Dialog konfirmasi (handled di frontend; endpoint ini mengasumsikan
     *         konfirmasi sudah dilakukan).
     * AC-4: Trigger notifikasi tagihan honor ke Keuangan.
     */
    public function finalize(Request $request, LaporanVerifikasi $laporanVerifikasi, AuditService $audit): JsonResponse
    {
        return DB::transaction(function () use ($request, $laporanVerifikasi, $audit) {
            $tenant = $request->user()->activeLembagaId();
            abort_if($tenant === null, 404);
            $lv = LaporanVerifikasi::whereKey($laporanVerifikasi->id)->lockForUpdate()->firstOrFail();

            if ($lv->isFinal()) {
                return response()->json(['message' => 'Verifikasi sudah final.'], 422);
            }

            $assignment = $lv->verifikasiPenugasan()->lockForUpdate()->first();
            $survey = $lv->laporan?->penugasan;
            $siklus = $assignment?->siklus()->where('lembaga_id', $tenant)->lockForUpdate()->first();
            abort_unless($siklus && $survey && $survey->siklus_id === $siklus->id
                && $assignment->tenagaAhli()->where('lembaga_id', $tenant)->exists(), 404);
            abort_unless($request->user()->tenaga_ahli_id === $assignment->tenaga_ahli_id, 403);
            abort_unless($lv->isDraft() && $assignment->jenis === Penugasan::JENIS_VERIFIKASI
                && in_array($assignment->status, [Penugasan::STATUS_MENUNGGU, Penugasan::STATUS_SEDANG_BERTUGAS], true)
                && ! in_array($siklus->status, ['selesai', 'terakreditasi', 'dibatalkan'], true), 422, 'Status verifikasi tidak valid.');

            // AC-3: Semua item harus terisi sebelum final
            $unfilled = $lv->items()->lockForUpdate()->get()->whereNull('nilai_final');
            if ($unfilled->isNotEmpty()) {
                return response()->json([
                    'message' => 'Semua item harus terisi sebelum final.',
                    'unfilled_count' => $unfilled->count(),
                ], 422);
            }

            $user = $request->user();

            // Lock permanent
            $lv->forceFill([
                'status_final' => LaporanVerifikasi::STATUS_FINAL,
                'finalized_at' => now(),
                'difinalisasi_oleh' => $user->id,
                'status_rekomendasi' => LaporanVerifikasi::STATUS_REKOMENDASI_MENUNGGU,
            ])->save();

            $audit->record('verifikasi.final', null, $lv, 'LaporanVerifikasi', $lv->id);

            // Update penugasan verifikasi & siklus → selesai (tahapan 7)
            $assignment->forceFill(['status' => Penugasan::STATUS_SELESAI])->save();

            $siklus->forceFill([
                'status' => 'selesai',
                'tahapan' => 7,
            ])->save();

            $audit->record('siklus.verifikasi_selesai', null, $siklus, 'SiklusAkreditasi', $siklus->id);

            // AP honor (surveior + verifikator + rekomendator) + NotifikasiTagihan
            // TIDAK dibuat di sini lagi — ditunda sampai rekomendator menyetujui.
            // Lihat LedgerService::triggerHonorSetelahRekomendasi.

            return response()->json([
                'data' => $lv->fresh(['items', 'verifikasiPenugasan.tenagaAhli']),
                'message' => 'Verifikasi difinalisasi. Menunggu rekomendasi rekomendator.',
            ]);
        });
    }

    /**
     * GET /api/verifikasi/{laporanVerifikasi}/preview-final
     * FR-4.6: Preview sebelum final — untuk dialog konfirmasi di frontend.
     */
    public function previewFinal(Request $request, LaporanVerifikasi $laporanVerifikasi): JsonResponse
    {
        $this->pastikanMilikAkun($request, $laporanVerifikasi);

        $lv = $laporanVerifikasi->load(['items', 'laporan.penugasan.tenagaAhli']);

        $unfilled = $lv->items->filter(fn ($i) => $i->nilai_final === null);
        $changedItems = $lv->items->filter(fn ($i) => $i->nilai_final !== null && $i->nilai_final !== $i->nilai_default);

        // Cerminan aturan finalisasi di finalize(): kalau finalisasi pasti
        // ditolak server, tombol di UI harus nonaktif — bukan baru muncul
        // setelah pengguna menekan tombol.
        $tenant = $request->user()?->activeLembagaId();
        $assignment = $lv->verifikasiPenugasan;
        $siklus = $assignment?->siklus()->withoutGlobalScope('lembaga')
            ->where('lembaga_id', $tenant)
            ->first();

        $alasan = null;
        if (! $lv->isDraft()) {
            $alasan = 'Verifikasi sudah final.';
        } elseif ($unfilled->isNotEmpty()) {
            $alasan = $unfilled->count().' item belum terisi.';
        } elseif ($siklus === null) {
            $alasan = 'Siklus verifikasi tidak ditemukan.';
        } elseif (in_array($siklus->status, ['selesai', 'terakreditasi', 'dibatalkan'], true)) {
            $alasan = 'Siklus sudah selesai; verifikasi tidak bisa difinalisasi.';
        } elseif (! in_array($assignment->status, [Penugasan::STATUS_MENUNGGU, Penugasan::STATUS_SEDANG_BERTUGAS], true)) {
            $alasan = 'Status penugasan verifikasi tidak valid.';
        }

        return response()->json([
            'can_final' => $alasan === null,
            'alasan_tidak_bisa_final' => $alasan,
            'siklus_status' => $siklus?->status,
            'unfilled_count' => $unfilled->count(),
            'changed_count' => $changedItems->count(),
            'changed_items' => $changedItems->values()->map(fn ($i) => [
                'kode_elemen' => $i->kode_elemen,
                'nama_elemen' => $i->nama_elemen,
                'nilai_default' => $i->nilai_default,
                'nilai_final' => $i->nilai_final,
                'catatan' => $i->catatan,
            ]),
            'total_items' => $lv->items->count(),
        ]);
    }

    /**
     * Workspace verifikasi milik tenaga ahli yang ditugaskan. Verifikator A
     * tidak boleh membuka, melihat pratinjau, atau mengubah item milik
     * verifikator B di lembaga yang sama (akses horizontal).
     *
     * Akun tanpa `tenaga_ahli_id` (Administrator, Admin Lembaga, Keuangan)
     * tetap boleh dengan hak privilege — perilaku lama tidak berubah.
     */
    private function pastikanMilikAkun(Request $request, LaporanVerifikasi $lv): void
    {
        $user = $request->user();

        if ($user === null || $user->tenaga_ahli_id === null) {
            return;
        }

        $pemilik = $lv->verifikasiPenugasan?->tenaga_ahli_id;

        abort_unless(
            $pemilik !== null && (string) $pemilik === (string) $user->tenaga_ahli_id,
            403,
            'Workspace verifikasi ini bukan milik akun Anda.'
        );
    }
}
