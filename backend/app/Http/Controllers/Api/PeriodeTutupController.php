<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Keuangan\PenutupanTahunService;
use App\Services\Keuangan\PeriodeTutupService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PeriodeTutupController — tutup buku (closing period).
 *
 * Privilege: "Ledger/Keuangan" — aksi "Lihat" untuk membaca,
 * aksi "Setujui" untuk menutup dan membuka kembali periode.
 */
class PeriodeTutupController extends Controller
{
    public function __construct(
        private PeriodeTutupService $svc,
        private PenutupanTahunService $penutupan,
    ) {}

    /**
     * Daftar bulan dalam satu tahun beserta status penutupan.
     */
    public function index(Request $request): JsonResponse
    {
        $tahun = $request->integer('tahun') ?: now()->year;

        return response()->json(['data' => $this->svc->daftar($tahun)]);
    }

    /**
     * Status satu tanggal — dipakai form pencatatan untuk memberi tahu
     * lebih awal bila tanggal yang dipilih berada di periode tertutup.
     */
    public function status(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tanggal' => ['required', 'date_format:Y-m-d'],
        ]);

        return response()->json([
            'data' => $this->svc->statusPeriode(Carbon::parse($validated['tanggal'])),
        ]);
    }

    /**
     * Pemeriksaan kesiapan menutup satu periode.
     */
    public function cek(Request $request): JsonResponse
    {
        $tahun = $request->integer('tahun') ?: now()->year;
        $bulan = $request->integer('bulan');

        if ($bulan < 1 || $bulan > 12) {
            return response()->json(['message' => 'Bulan tidak valid.'], 422);
        }

        return response()->json(['data' => $this->svc->cek($tahun, $bulan)]);
    }

    /**
     * Pratinjau penutupan tahun buku — **read-only**.
     *
     * Menampilkan hasil yang akan dipindahkan, akun ekuitas tujuan, dan
     * blocker yang masih ada. Endpoint ini tidak menulis apa pun.
     *
     * Jalur pencatatan jurnal penutup **belum** diaktifkan lewat HTTP:
     * kalender tahun buku, pemetaan akun ekuitas, dan kewenangan
     * penutupan belum disetujui. Layanan domainnya tersedia dan
     * fail-closed (lihat `PenutupanTahunService`).
     */
    public function pratinjauTahun(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'min:2000', 'max:2100'],
            'periode_awal' => ['required', 'date_format:Y-m-d'],
            'periode_akhir' => ['required', 'date_format:Y-m-d'],
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'pemetaan_ekuitas' => ['nullable', 'array'],
            'pemetaan_ekuitas.*' => ['numeric', 'min:0'],
        ]);

        $pratinjau = $this->penutupan->pratinjau([
            'tahun' => (int) $validated['tahun'],
            'periode_awal' => $validated['periode_awal'],
            'periode_akhir' => $validated['periode_akhir'],
            'tanggal' => $validated['tanggal'],
            'pemetaan_ekuitas' => $validated['pemetaan_ekuitas'] ?? null,
            'userId' => $request->user()?->id,
        ]);

        return response()->json(['data' => $pratinjau]);
    }

    /**
     * Tutup satu periode.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'min:2000', 'max:2100'],
            'bulan' => ['required', 'integer', 'min:1', 'max:12'],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $this->svc->tutup(
            $validated['tahun'],
            $validated['bulan'],
            $request->user()?->id,
            $validated['catatan'] ?? null,
        );

        if (! $result['success']) {
            return response()->json([
                'message' => $result['error'],
                'data' => $result['cek'] ?? null,
            ], 422);
        }

        return response()->json([
            'message' => $result['message'],
            'data' => $result['periode'],
        ]);
    }

    /**
     * Buka kembali periode yang sudah ditutup.
     */
    public function reopen(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'min:2000', 'max:2100'],
            'bulan' => ['required', 'integer', 'min:1', 'max:12'],
            'alasan' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $result = $this->svc->bukaKembali(
            $validated['tahun'],
            $validated['bulan'],
            $request->user()?->id,
            $validated['alasan'],
        );

        if (! $result['success']) {
            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json([
            'message' => $result['message'],
            'data' => $result['periode'],
        ]);
    }
}
