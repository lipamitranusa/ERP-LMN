<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KonfigurasiPenugasan;
use App\Models\Lembaga;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KonfigurasiPenugasanController extends Controller
{
    private function activeLembaga(Request $request): string
    {
        $id = $request->user()->activeLembagaId();
        abort_if($id === null || $request->query('lembaga_id', $id) !== $id
            || $request->header('X-Lembaga-Id', $id) !== $id, 403, 'Lembaga tidak tersedia.');

        return $id;
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => array_values(KonfigurasiPenugasan::periodSettings($this->activeLembaga($request)))]);
    }

    public function update(Request $request): JsonResponse
    {
        $id = $this->activeLembaga($request);
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        abort_if(! $body || array_diff(array_keys($body), KonfigurasiPenugasan::PERIOD_KEYS), 422, 'Kunci konfigurasi tidak valid.');
        $data = validator($body, [
            'batas_periode_aktif' => 'sometimes|required|boolean',
            'batas_periode_nilai' => 'sometimes|required|integer|min:1|max:20',
        ])->validate();

        $settings = DB::transaction(function () use ($id, $data) {
            Lembaga::whereKey($id)->lockForUpdate()->firstOrFail();
            $current = KonfigurasiPenugasan::periodSettings($id);
            foreach ($data as $key => $value) {
                KonfigurasiPenugasan::set($key, (string) (int) $value, $id, $current[$key]->deskripsi);
            }

            return array_values(KonfigurasiPenugasan::periodSettings($id));
        });

        return response()->json(['data' => $settings, 'message' => 'Pengaturan berhasil diperbarui.']);
    }
}
