<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PeriodeAkuntansi;
use App\Services\Keuangan\PeriodeAkuntansiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * MasterPeriodeAkuntansiController — master periode akuntansi per lembaga.
 *
 * Privilege: "Master Data" — aksi "Lihat" untuk membaca,
 * "Tambah"/"Ubah" untuk mendaftarkan periode, "Hapus" untuk menghapus.
 *
 * Catatan: status "tertutup" tidak bisa diubah lewat endpoint ini.
 * Penutupan periode tetap lewat alur Tutup Buku (`PeriodeTutupController`),
 * supaya jejak auditnya utuh.
 */
class MasterPeriodeAkuntansiController extends Controller
{
    public function __construct(private PeriodeAkuntansiService $svc) {}

    /**
     * Daftar periode satu tahun untuk lemma aktif.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'lembaga_id' => ['nullable', 'uuid'],
        ]);

        $lembagaId = $this->lembagaId($request);
        $tahun = (int) ($validated['tahun'] ?? now()->year);

        return response()->json(['data' => $this->svc->daftar($lembagaId, $tahun)]);
    }

    /**
     * Daftarkan satu periode.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validasi($request);

        $rec = $this->svc->simpan(
            $this->lembagaId($request),
            $validated,
            $request->user()?->id,
        );

        return response()->json([
            'message' => 'Periode berhasil didaftarkan.',
            'data' => $rec,
        ], 201);
    }

    /**
     * Daftarkan satu periode yang sudah ada (perbarui).
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $this->validasi($request, false);

        $rec = PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('id', $id)
            ->where('lembaga_id', $this->lembagaId($request))
            ->firstOrFail();

        $rec->fill([
            'tanggal_mulai' => $validated['tanggal_mulai'] ?? $rec->tanggal_mulai,
            'tanggal_selesai' => $validated['tanggal_selesai'] ?? $rec->tanggal_selesai,
            'status' => $validated['status'] ?? $rec->status,
            'catatan' => array_key_exists('catatan', $validated) ? $validated['catatan'] : $rec->catatan,
        ])->save();

        return response()->json([
            'message' => 'Periode berhasil diperbarui.',
            'data' => $rec,
        ]);
    }

    /**
     * Hapus satu periode dari master.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $rec = PeriodeAkuntansi::withoutGlobalScope('lembaga')
            ->where('id', $id)
            ->where('lembaga_id', $this->lembagaId($request))
            ->firstOrFail();

        $this->svc->hapus($this->lembagaId($request), $rec);

        return response()->json(['message' => 'Periode berhasil dihapus dari master.']);
    }

    /**
     * Daftarkan seluruh periode dalam satu tahun sekaligus.
     */
    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'min:2000', 'max:2100'],
            'bulan_awal' => ['nullable', 'integer', 'min:1', 'max:12'],
            'bulan_akhir' => ['nullable', 'integer', 'min:1', 'max:12'],
            'perbarui' => ['nullable', 'boolean'],
        ]);

        $bulanAwal = (int) ($validated['bulan_awal'] ?? 1);
        $bulanAkhir = (int) ($validated['bulan_akhir'] ?? 12);

        if ($bulanAwal > $bulanAkhir) {
            return response()->json([
                'message' => 'Bulan awal tidak boleh lebih besar dari bulan akhir.',
            ], 422);
        }

        $hasil = $this->svc->daftarPeriode(
            $this->lembagaId($request),
            (int) $validated['tahun'],
            $bulanAwal,
            $bulanAkhir,
            $request->user()?->id,
            (bool) ($validated['perbarui'] ?? false),
        );

        return response()->json([
            'message' => count($hasil).' periode didaftarkan.',
            'data' => $hasil,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validasi(Request $request, bool $requireTahunBulan = true): array
    {
        $rules = [
            'tahun' => [$requireTahunBulan ? 'required' : 'sometimes', 'integer', 'min:2000', 'max:2100'],
            'bulan' => [$requireTahunBulan ? 'required' : 'sometimes', 'integer', 'min:1', 'max:12'],
            'tanggal_mulai' => ['nullable', 'date_format:Y-m-d'],
            'tanggal_selesai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:tanggal_mulai'],
            'status' => ['nullable', Rule::in([PeriodeAkuntansi::STATUS_TERDAFTAR, PeriodeAkuntansi::STATUS_NONAKTIF])],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ];

        return $request->validate($rules);
    }

    /**
     * Lemma aktif untuk request ini.
     *
     * Parameter `lembaga_id` di-override agar superadmin bisa memilih
     * lemma lewat dropdown.
     */
    private function lembagaId(Request $request): string
    {
        return (string) ($request->input('lembaga_id') ?: session('lembaga_id'));
    }
}
