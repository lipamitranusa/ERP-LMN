<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Keuangan\LaporanKeuanganService;
use App\Services\Keuangan\NeracaService;
use App\Services\Keuangan\RekonsiliasiLaporanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * LaporanKeuanganController — laporan keuangan: Neraca Saldo, Neraca,
 * Laba Rugi, Arus Kas, dan rekonsiliasi antar-laporan.
 *
 * Privilege: "Ledger/Keuangan" — aksi "Lihat" (semua laporan read-only).
 */
class LaporanKeuanganController extends Controller
{
    public function __construct(
        private LaporanKeuanganService $svc,
        private NeracaService $neraca,
        private RekonsiliasiLaporanService $rekonsiliasi,
    ) {}

    public function neracaSaldo(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->svc->neracaSaldo($this->filters($request))]);
    }

    /**
     * Neraca (posisi keuangan) per tanggal acuan.
     *
     * Read-only. Selisih dan status kelengkapan dikembalikan apa adanya —
     * tidak ada pembulatan atau akun penyeimbang yang memaksa laporan
     * terlihat seimbang.
     */
    public function neraca(Request $request): JsonResponse
    {
        try {
            $data = $this->neraca->neraca([
                'tanggal' => $request->query('tanggal'),
                'bulan_akhir_tahun_buku' => $request->query('bulan_akhir_tahun_buku') !== null
                    ? $request->integer('bulan_akhir_tahun_buku')
                    : null,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['data' => $data]);
    }

    public function labaRugi(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->svc->labaRugi($this->filters($request))]);
    }

    public function arusKas(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->svc->arusKas($this->filters($request))]);
    }

    /**
     * Rekonsiliasi antar-laporan — neraca saldo, neraca, laba rugi, dan
     * arus kas diperiksa satu sama lain.
     *
     * Read-only. Selisih dilaporkan apa adanya; tidak ada jurnal atau
     * pembulatan yang memaksa laporan terlihat cocok.
     */
    public function rekonsiliasi(Request $request): JsonResponse
    {
        try {
            $data = $this->rekonsiliasi->rekonsiliasi($this->filters($request));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['data' => $data]);
    }

    private function filters(Request $request): array
    {
        return array_filter([
            'tahun' => $request->integer('tahun') ?: null,
            'bulan' => $request->integer('bulan') ?: null,
        ], fn ($v) => $v !== null && $v !== '');
    }
}
