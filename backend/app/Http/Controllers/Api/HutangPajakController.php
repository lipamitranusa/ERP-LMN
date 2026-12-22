<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\TaxRemittanceEvidenceException;
use App\Http\Controllers\Controller;
use App\Services\AttachmentService;
use App\Services\Keuangan\HutangPajakService;
use App\Services\Keuangan\TaxReconciliationService;
use App\Services\Keuangan\TaxRemittanceEvidenceService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HutangPajakController — REST API untuk tracking hutang PPh 21
 * yang dipotong dari honor Surveior/Verifikator/Rekomendator.
 *
 * Privilege: "Ledger/Keuangan"
 *   - Lihat: list & detail hutang pajak
 *   - Ubah: tandai lunas + upload bukti setor
 */
class HutangPajakController extends Controller
{
    public function __construct(private HutangPajakService $service) {}

    /**
     * GET /api/keuangan/hutang-pajak/dashboard
     * KPI ringkasan.
     */
    public function dashboard(): JsonResponse
    {
        return response()->json(['data' => $this->service->dashboard()]);
    }

    /**
     * GET /api/keuangan/hutang-pajak
     * Daftar hutang pajak. Query: ?status=, ?tahun=&bulan=, ?q=
     */
    public function index(Request $request): JsonResponse
    {
        $filters = array_filter([
            'status' => $request->string('status')->toString() ?: null,
            'jenis_pajak' => $request->string('jenis_pajak')->toString() ?: null,
            'tahun' => $request->integer('tahun') ?: null,
            'bulan' => $request->integer('bulan') ?: null,
            'q' => $request->string('q')->toString() ?: null,
        ], fn ($v) => $v !== null && $v !== '');

        $data = $this->service->list($filters);
        $total = $data->sum('jumlah_pajak');

        return response()->json([
            'data' => [
                'entries' => $data,
                'ringkasan' => [
                    'total_pajak' => round($total, 2),
                    'jumlah' => $data->count(),
                ],
            ],
        ]);
    }

    /**
     * GET /api/keuangan/hutang-pajak/{id}
     * Detail satu hutang pajak + pembayaran honor terkait.
     */
    public function show(string $id): JsonResponse
    {
        $data = $this->service->get($id);
        if (! $data) {
            return response()->json(['message' => 'Hutang pajak tidak ditemukan.'], 404);
        }

        return response()->json(['data' => $data]);
    }

    /**
     * GET /api/keuangan/hutang-pajak/rekonsiliasi
     *
     * Rekonsiliasi read-only antara akun kewajiban PPh 21 di buku besar
     * dan subledger `hutang_pajak`. Query: ?sampai_tanggal=YYYY-MM-DD
     *
     * Dua sisi dihitung dari sumber yang berbeda; selisihnya diklasifikasi,
     * tidak diperbaiki. Endpoint ini tidak menulis apa pun.
     */
    public function rekonsiliasi(Request $request): JsonResponse
    {
        $lembagaId = session('lembaga_id');

        if (! $lembagaId) {
            return response()->json([
                'message' => 'Konteks lembaga aktif belum ditentukan.',
            ], 422);
        }

        $diminta = $request->string('sampai_tanggal')->toString();
        $sampai = $diminta !== ''
            ? Carbon::parse($diminta)->toDateString()
            : Carbon::now()->toDateString();

        $hasil = app(TaxReconciliationService::class)->rekonsiliasi(
            $lembagaId,
            Carbon::parse($sampai),
        );

        return response()->json(['data' => $hasil]);
    }

    /**
     * POST /api/keuangan/hutang-pajak/{id}/bukti-setor
     *
     * Verifikasi bukti setor pajak.
     *
     * Unggah berkas **bukan** verifikasi. Endpoint ini menerima metadata
     * setor (nominal, nomor referensi, tanggal setor aktual, jenis bukti)
     * dan mencatatnya sebagai bukti yang sudah diperiksa, atas nama
     * pengguna yang sedang login.
     *
     * Body: { nominal_setor, nomor_referensi, tanggal_setor, jenis_bukti, bukti_setor?: file }
     */
    public function verifikasiBukti(Request $request, string $id): JsonResponse
    {
        $userId = $request->user()?->id;
        if (! $userId) {
            return response()->json(['message' => 'Tidak terautentikasi.'], 401);
        }

        $hutang = $this->service->findForTenant($id);

        if (! $hutang) {
            return response()->json(['message' => 'Hutang pajak tidak ditemukan.'], 404);
        }

        $pathBukti = null;
        $berkas = $request->file('bukti_setor');

        if ($berkas) {
            $pathBukti = (new AttachmentService)->store($berkas, 'bukti_potong');
        }

        try {
            $bukti = app(TaxRemittanceEvidenceService::class)->verifikasi(
                $hutang,
                [
                    'nominal_setor' => $request->string('nominal_setor')->toString(),
                    'nomor_referensi' => $request->string('nomor_referensi')->toString(),
                    'tanggal_setor' => $request->string('tanggal_setor')->toString(),
                    'jenis_bukti' => $request->string('jenis_bukti')->toString(),
                    'path_bukti' => $pathBukti,
                ],
                $userId,
            );
        } catch (TaxRemittanceEvidenceException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $bukti->toArray()]);
    }

    /**
     * POST /api/keuangan/hutang-pajak/{id}/lunas
     * Tandai lunas + upload bukti setor PPh.
     * Body: { tanggal_dibayar?, bukti_setor?: file, catatan?: string }
     *
     * Syarat: bukti setor yang sudah diverifikasi harus ada. Unggah
     * berkas saja tidak cukup untuk menandai lunas.
     */
    public function markLunas(Request $request, string $id): JsonResponse
    {
        $userId = $request->user()?->id;
        if (! $userId) {
            return response()->json(['message' => 'Tidak terautentikasi.'], 401);
        }

        $tanggal = $request->filled('tanggal_dibayar')
            ? Carbon::parse($request->input('tanggal_dibayar'))
            : null;

        $buktiFile = $request->file('bukti_setor');

        $result = $this->service->markAsPaid(
            hutangId: $id,
            userId: $userId,
            tanggalDibayar: $tanggal,
            buktiSetorFile: $buktiFile,
            catatan: $request->string('catatan')->toString() ?: null,
        );

        if (! $result['success']) {
            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json(['data' => $this->service->get($result['hutang']->id)]);
    }
}
