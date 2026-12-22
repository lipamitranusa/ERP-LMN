<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint demo per modul (AC-10).
 *
 * Endpoint ini semula ditulis sebagai closure di `routes/api.php`. Bodinya
 * dipindahkan ke controller dengan URL, middleware, dan bentuk respons yang
 * tetap sama persis.
 *
 * Catatan: pemindahan ini BUKAN perbaikan blocker deploy. Diuji empiris —
 * `php artisan route:cache` tetap berhasil meski ada closure di
 * `routes/api.php` (Laravel 11+ mendukung caching closure). Jadi perubahannya
 * murni konsistensi kode, tanpa perubahan perilaku.
 */
class ModulDemoController extends Controller
{
    /**
     * GET /api/demo — sham check session + privilege middleware.
     */
    public function demo(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'OK',
            'user' => $request->user()?->only(['id', 'email', 'role_id']),
        ]);
    }

    /**
     * GET /api/faskes-list — Pendaftaran & Validasi Dokumen.
     */
    public function faskesList(): JsonResponse
    {
        return response()->json(['modul' => 'Pendaftaran & Validasi Dokumen', 'data' => []]);
    }

    /**
     * GET /api/invoice-list — Kontrak & Invoicing.
     */
    public function invoiceList(): JsonResponse
    {
        return response()->json(['modul' => 'Kontrak & Invoicing', 'data' => []]);
    }

    /**
     * GET /api/penugasan-list — Penugasan.
     */
    public function penugasanList(): JsonResponse
    {
        return response()->json(['modul' => 'Penugasan', 'data' => []]);
    }

    /**
     * GET /api/verifikasi-list — Verifikasi.
     */
    public function verifikasiList(): JsonResponse
    {
        return response()->json(['modul' => 'Verifikasi', 'data' => []]);
    }

    /**
     * GET /api/ledger-list — Ledger/Keuangan.
     */
    public function ledgerList(): JsonResponse
    {
        return response()->json(['modul' => 'Ledger/Keuangan', 'data' => []]);
    }

    /**
     * GET /api/dashboard — Dasbor Eksekutif.
     */
    public function dashboard(): JsonResponse
    {
        return response()->json(['modul' => 'Dasbor Eksekutif', 'data' => []]);
    }
}
