<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditTrailController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Jejak audit dibatasi pada lembaga aktif. Tanpa filter ini, akun
        // berprivilege "Pengaturan Hak Akses,Lihat" pada satu lembaga bisa
        // membaca jejak audit lembaga lain — kebocoran lintas tenant.
        $lembagaId = session('lembaga_id') ?? $request->user()?->lembaga_id;

        $query = AuditTrail::query()->orderByDesc('created_at');

        if (! $lembagaId) {
            // Fail-closed: tanpa lemma yang bisa dibuktikan, tidak ada baris
            // yang boleh dikembalikan.
            $query->whereRaw('1 = 0');
        } else {
            $query->where('lembaga_id', $lembagaId);
        }

        if ($request->filled('aksi')) {
            $query->where('aksi', $request->string('aksi'));
        }
        if ($request->filled('target_type')) {
            $query->where('target_type', $request->string('target_type'));
        }
        if ($request->filled('target_id')) {
            $query->where('target_id', $request->string('target_id'));
        }

        $perPage = min((int) $request->integer('per_page', 50), 50);
        $items = $query->paginate($perPage);

        return response()->json($items);
    }
}
