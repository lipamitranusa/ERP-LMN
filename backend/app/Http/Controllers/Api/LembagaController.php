<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\JurnalKodePenomoranException;
use App\Http\Controllers\Controller;
use App\Models\Lembaga;
use App\Rules\IndonesianNpwp;
use App\Services\AttachmentService;
use App\Services\AuditService;
use App\Services\Keuangan\MasterAkuntansiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * CRUD for Master Data Lembaga Akreditasi.
 * Privilege: Master Data / [Lihat|Tambah|Ubah|Hapus]
 */
class LembagaController extends Controller
{
    public function __construct(
        private AuditService $audit,
        private AttachmentService $attachments,
        private MasterAkuntansiService $masterAkuntansi,
    ) {}

    /**
     * GET /api/lembaga-opsi
     * Daftar lembaga yang boleh dipilih user aktif — dipakai untuk switcher
     * lembaga di header.
     *
     * Tidak memakai privilege "Master Data,Lihat" supaya role seperti
     * Rekomendator (hanya punya privilege Rekomendasi) tetap bisa melihat
     * nama lembaga aktifnya.
     */
    public function opsi(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Tidak terautentikasi.'], 401);
        }

        $bolehSemua = $user->hasPrivilege('Master Data', 'Lihat');

        if ($bolehSemua) {
            $items = Lembaga::orderBy('nama')->get(['id', 'nama', 'nama_pt', 'logo_path']);
        } else {
            $ids = $user->lembagas()->pluck('lembaga.id')->all();
            if ($user->lembaga_id && ! in_array($user->lembaga_id, $ids, true)) {
                $ids[] = $user->lembaga_id;
            }

            $items = Lembaga::whereIn('id', $ids)
                ->orderBy('nama')
                ->get(['id', 'nama', 'nama_pt', 'logo_path']);
        }

        return response()->json(['data' => $items]);
    }

    /**
     * GET /api/master/lembaga
     * List all lembaga (admin).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Lembaga::query();

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('q')) {
            $q = $request->string('q');
            $query->where(fn ($sq) => $sq
                ->where('nama', 'like', "%{$q}%")
                ->orWhere('nama_pt', 'like', "%{$q}%")
                ->orWhere('kota', 'like', "%{$q}%")
                ->orWhere('email', 'like', "%{$q}%")
            );
        }

        $perPage = min((int) $request->integer('per_page', 15), 50);
        $items = $query->orderBy('nama')->paginate($perPage);

        return response()->json($items);
    }

    /**
     * GET /api/master/lembaga/{lembaga}
     */
    public function show(Lembaga $lembaga): JsonResponse
    {
        return response()->json(['data' => $lembaga]);
    }

    /**
     * POST /api/master/lembaga
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateLembaga($request, isUpdate: false);

        // Kode penomoran jurnal: pakai input operator bila diberikan,
        // selain itu diturunkan dari identifier tenant (UUID immutable).
        // Kode hanya boleh diisi satu kali.
        $kode = null;

        if (! empty($data['kode_penomoran_jurnal'])) {
            try {
                $kode = Lembaga::normalisasiKodePenomoranJurnal((string) $data['kode_penomoran_jurnal']);
            } catch (JurnalKodePenomoranException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            if (Lembaga::query()->where('kode_penomoran_jurnal', $kode)->exists()) {
                return response()->json(['message' => 'Kode penomoran jurnal sudah dipakai tenant lain.'], 422);
            }
        }

        $lembaga = new Lembaga;
        $lembaga->forceFill([
            'id' => (string) Str::uuid(),
            ...$data,
            'status' => $data['status'] ?? 'aktif',
            'npwp_diverifikasi_at' => $data['npwp'] ? now() : null,
            'kode_penomoran_jurnal' => $kode,
        ]);
        $lembaga->save();

        if ($request->hasFile('logo')) {
            $lembaga->logo_path = $this->storeLogo($request->file('logo'), $lembaga->id);
            $lembaga->save();
        }

        // Master akuntansi (COA + kategori jurnal) ter-scope per lembaga —
        // salin dari lembaga sumber agar modul akuntansi langsung usable.
        $this->masterAkuntansi->replicate($lembaga->id);

        $this->audit->log('lembaga.create', 'lembaga', $lembaga->id, [
            'nama' => $lembaga->nama,
        ]);

        return response()->json(['data' => $lembaga], 201);
    }

    /**
     * PUT /api/master/lembaga/{lembaga}
     */
    public function update(Request $request, Lembaga $lembaga): JsonResponse
    {
        $data = $this->validateLembaga($request, isUpdate: true);

        $before = $lembaga->replicate();
        // Bump verifikasi timestamp bila NPWP berubah
        if (array_key_exists('npwp', $data) && $data['npwp'] !== $lembaga->npwp) {
            $data['npwp_diverifikasi_at'] = $data['npwp'] ? now() : null;
        }
        $lembaga->update($data);

        if ($request->hasFile('logo')) {
            $oldLogo = $lembaga->logo_path;
            $lembaga->logo_path = $this->storeLogo($request->file('logo'), $lembaga->id);
            $lembaga->save();
            if ($oldLogo) {
                $this->deleteLogo($oldLogo);
            }
        } elseif ($request->boolean('hapus_logo') && $lembaga->logo_path) {
            $this->deleteLogo($lembaga->logo_path);
            $lembaga->logo_path = null;
            $lembaga->save();
        }

        $this->audit->log('lembaga.update', 'lembaga', $lembaga->id, [
            'before' => $before->toArray(),
            'after' => $lembaga->toArray(),
        ]);

        return response()->json(['data' => $lembaga->fresh()]);
    }

    /**
     * DELETE /api/master/lembaga/{lembaga}
     */
    public function destroy(Lembaga $lembaga): JsonResponse
    {
        // Check if lembaga is in use
        if ($lembaga->siklusAkreditasi()->exists()) {
            return response()->json([
                'message' => 'Lembaga tidak dapat dihapus karena sudah terkait dengan siklus akreditasi.',
            ], 422);
        }

        $id = $lembaga->id;
        $nama = $lembaga->nama;
        $lembaga->delete();

        $this->audit->log('lembaga.delete', 'lembaga', $id, [
            'nama' => $nama,
        ]);

        return response()->json(['message' => 'Lembaga berhasil dihapus.']);
    }

    /**
     * Validasi payload untuk create/update.
     */
    private function validateLembaga(Request $request, bool $isUpdate): array
    {
        $data = $request->validate([
            'nama' => 'required|string|max:255',
            'nama_pt' => 'nullable|string|max:255',
            'alamat' => 'nullable|string|max:500',
            'kota' => 'nullable|string|max:100',
            'telepon' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:100',
            'website' => 'nullable|string|max:200',
            'nama_cp' => 'nullable|string|max:150',
            'telepon_cp' => 'nullable|string|max:30',
            'deskripsi' => 'nullable|string|max:5000',
            'status' => ($isUpdate ? 'required' : 'nullable').'|in:aktif,nonaktif',
            'nama_pejabat' => 'nullable|string|max:150',
            'jabatan_pejabat' => 'nullable|string|max:150',
            // FR-5.8: NPWP pemotong pajak
            'npwp' => ['nullable', 'string', 'max:30', new IndonesianNpwp],
            'kode_kpp' => 'nullable|string|max:10',
            'alamat_pajak' => 'nullable|string|max:500',
            'kota_pajak' => 'nullable|string|max:100',
            'nama_pejabat_pajak' => 'nullable|string|max:150',
            'jabatan_pejabat_pajak' => 'nullable|string|max:100',
            'no_rekening' => 'nullable|string|max:50',
            'nama_bank' => 'nullable|string|max:100',
            'atas_nama_rekening' => 'nullable|string|max:100',
            'logo' => 'nullable|image|mimes:png,jpg,jpeg,svg|max:2048',
            // Kode penomoran jurnal hanya boleh diisi saat tenant dibuat
            // dan immutable setelah itu — jalur update menolak field ini.
            'kode_penomoran_jurnal' => $isUpdate
                ? 'prohibited'
                : 'nullable|string|max:12',
        ]);

        foreach (['website', 'no_rekening', 'nama_bank', 'atas_nama_rekening'] as $field) {
            if (array_key_exists($field, $data) && trim((string) $data[$field]) === '') {
                $data[$field] = null;
            }
        }

        if (array_key_exists('website', $data) && $data['website'] !== null) {
            $website = trim((string) $data['website']);
            if (in_array(strtolower($website), ['https://', 'http://'], true)) {
                $data['website'] = null;
            } elseif (! preg_match('/^https?:\\/\\//i', $website)) {
                $website = 'https://'.$website;
                $data['website'] = $website;
            } else {
                $data['website'] = $website;
            }
        }

        return $data;
    }

    public function getLogo(string $lembaga): Response
    {
        $lembagaModel = Lembaga::find($lembaga);
        if (! $lembagaModel) {
            abort(404, 'Lembaga tidak ditemukan.');
        }
        if (! $lembagaModel->logo_path) {
            abort(404, 'Logo path kosong.');
        }

        $disk = Storage::disk('r2');

        if (! $disk->exists($lembagaModel->logo_path)) {
            \Log::channel('single')->warning('Logo not found in R2', [
                'path' => $lembagaModel->logo_path,
                'lembaga_id' => $lembaga,
            ]);
            abort(404, 'File logo tidak ditemukan di storage.');
        }

        try {
            $content = $disk->get($lembagaModel->logo_path);
            $mime = $disk->mimeType($lembagaModel->logo_path) ?? 'image/jpeg';

            return response($content, 200, [
                'Content-Type' => $mime,
                'Cache-Control' => 'public, max-age=86400',
            ]);
        } catch (\Throwable $e) {
            \Log::channel('single')->error('R2 logo fetch failed', [
                'path' => $lembagaModel->logo_path,
                'error' => $e->getMessage(),
            ]);
            abort(500, 'Gagal mengambil file logo: '.$e->getMessage());
        }
    }

    private function storeLogo(UploadedFile $file, string $lembagaId): string
    {
        // Use AttachmentService with module 'lembaga/logo' so path format stays
        // consistent: {module}/{yyyy}/{mm}/{uuid}_{filename}
        return $this->attachments->store($file, 'lembaga/logo');
    }

    /**
     * Hapus file logo dari R2.
     */
    private function deleteLogo(string $path): void
    {
        $this->attachments->delete($path);
    }
}
