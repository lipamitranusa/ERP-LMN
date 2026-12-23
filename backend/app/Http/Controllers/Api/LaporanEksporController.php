<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Keuangan\LaporanEksporService;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * LaporanEksporController — unduh laporan keuangan sebagai PDF atau Excel.
 *
 * Privilege: "Ledger/Keuangan" — aksi "Lihat" (ekspor hanya membaca data,
 * tidak menulis jurnal apa pun).
 */
class LaporanEksporController extends Controller
{
    public function __construct(private LaporanEksporService $ekspor) {}

    /**
     * Unduh laporan dalam format PDF atau XLSX.
     */
    public function export(Request $request, string $jenis): mixed
    {
        $format = strtolower((string) $request->query('format', 'pdf'));

        if (! in_array($format, ['pdf', 'xlsx'], true)) {
            return response()->json(['message' => 'Format tidak dikenal. Gunakan pdf atau xlsx.'], 422);
        }

        if (! in_array($jenis, LaporanEksporService::JENIS, true)) {
            return response()->json(['message' => 'Laporan tidak dikenal.'], 404);
        }

        $filters = [
            'tahun' => $request->integer('tahun') ?: null,
            'bulan' => $request->integer('bulan') ?: null,
            'tanggal' => $request->query('tanggal') ?: null,
            'bulan_akhir_tahun_buku' => $request->query('bulan_akhir_tahun_buku') !== null
                ? $request->integer('bulan_akhir_tahun_buku')
                : null,
            'coa_id' => $request->query('coa_id') ?: null,
        ];

        try {
            $berkas = $format === 'xlsx'
                ? $this->ekspor->xlsx($jenis, $filters)
                : $this->ekspor->pdf($jenis, $filters);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response($berkas['content'], 200, [
            'Content-Type' => $berkas['mime'],
            'Content-Length' => (string) strlen($berkas['content']),
            'Content-Disposition' => 'attachment; filename="'.$berkas['filename'].'"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
