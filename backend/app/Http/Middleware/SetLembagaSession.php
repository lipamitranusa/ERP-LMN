<?php

namespace App\Http\Middleware;

use App\Models\AkunPengguna;
use App\Models\Faskes;
use App\Models\TenagaAhli;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Set session['lembaga_id'] dari authenticated user.
 *
 * Dijalankan SETELAH auth:sanctum middleware. Mengisi session dengan
 * lembaga_id user yang login, sehingga global scope BelongsToLembaga
 * bisa berfungsi di semua model scoped.
 *
 * Jika user tidak punya lembaga_id langsung (superadmin tanpa pilihan),
 * session tidak di-set — global scope akan skip filtering.
 */
class SetLembagaSession
{
    public function handle(Request $request, Closure $next): Response
    {
        // Load user tanpa global scope 'lembaga' agar user tidak hilang
        // dari query saat session['lembaga_id'] belum/tidak sesuai.
        // Baru kemudian set session agar scope berlaku untuk semua query berikutnya.
        /** @var AkunPengguna|null $user */
        $user = $request->user();

        if ($user) {
            // Ensure relasi ter-load tanpa global scope 'lembaga'.
            // Global scope mem-filter faskes/tenagaAhli berdasarkan session['lembaga_id'].
            // Jika session lembaga berbeda dari lembaga user (misal: user switch ke
            // lembaga lain), relasi akan null tanpa bypass ini.
            $user->setRelation('faskes',
                Faskes::withoutGlobalScope('lembaga')->find($user->faskes_id)
            );
            $user->setRelation('tenagaAhli',
                TenagaAhli::withoutGlobalScope('lembaga')->find($user->tenaga_ahli_id)
            );

            // Resolve lembaga_id sumber kebenaran untuk user ini:
            //   faskes → tenaga_ahli → user.lembaga_id
            // (Lihat AuthController::login untuk rationale.)
            $canonicalLembagaId = $user->faskes?->lembaga_id
                ?? $user->tenagaAhli?->lembaga_id
                ?? $user->lembaga_id;

            // Untuk user Faskes/Surveior/Verifikator (punya faskes/TA), session
            // SELALU di-force-sync ke lembaga master mereka setiap request. Ini
            // menjamin mereka tidak bisa nyangkut di session lembaga lama dan
            // konsisten melihat data di lembaga master-nya.
            //
            // Untuk Admin Lembaga/Superadmin (tanpa faskes/TA), session
            // dibiarkan apa adanya — mereka boleh switch lembaga via UI.
            $hasFixedLembaga = $user->faskes_id || $user->tenaga_ahli_id;

            if ($hasFixedLembaga && $canonicalLembagaId !== null) {
                $requested = $request->query('lembaga_id') ?? $request->header('X-Lembaga-Id');
                // Request dengan lemma yang berbeda di-ABAIKAN, bukan ditolak.
                // Frontend mengirim `?lembaga_id=` di setiap request, jadi localStorage
                // yang basi (mis. setelah ganti lembaga atau tabel master berubah)
                // akan membuat 403 di SELURUH endpoint — user tidak bisa pakai
                // aplikasi sama sekali. Memaksa session ke lemma kanonik_master
                // memberi perilaku yang sama dengan login (lihat AuthController::login)
                // tanpa risiko application lock-out.
                if (session('lembaga_id') !== $canonicalLembagaId) {
                    session(['lembaga_id' => $canonicalLembagaId]);
                }
            } else {
                // Admin Lembaga / Superadmin: sync dari request lembaga_id
                // (dikirim frontend via query param / X-Lembaga-Id) sebagai
                // self-heal. Fallback ke canonical jika session masih null.
                $requestedLembagaId = $request->query('lembaga_id') ?? $request->header('X-Lembaga-Id');

                // Helper: apakah user ini berhak memakai lemma tersebut.
                $isAllowed = function (mixed $id) use ($user): bool {
                    if (! is_string($id) || ! Str::isUuid($id)) {
                        return false;
                    }

                    return $user->role?->nama_role === 'Administrator'
                        || $user->lembaga_id === $id
                        || $user->lembagas()->whereKey($id)->exists();
                };

                // Prioritas: lemma yang diminta (kalau diizinkan) → session saat ini
                // (kalau masih diizinkan) → lemma milik user sendiri.
                //
                // Penting: session TIDAK boleh dibiarkan menunjuk lemma yang
                // aksesnya sudah dicabut, dan TIDAK boleh null — global scope
                // dilewati saat session null, sehingga user tanpa scope akan
                // melihat SELURUH data semua lemma.
                $resolvedLembagaId = null;
                if ($isAllowed($requestedLembagaId)) {
                    $resolvedLembagaId = $requestedLembagaId;
                } elseif ($isAllowed(session('lembaga_id'))) {
                    $resolvedLembagaId = session('lembaga_id');
                } elseif ($canonicalLembagaId !== null && $isAllowed($canonicalLembagaId)) {
                    $resolvedLembagaId = $canonicalLembagaId;
                }

                if ($resolvedLembagaId !== null && $resolvedLembagaId !== session('lembaga_id')) {
                    session(['lembaga_id' => $resolvedLembagaId]);
                }

                // Tidak ada lemma yang bisa dibuktikan untuk akun ini. Global
                // scope hanya berlaku bila session punya nilai — bila tidak,
                // scope dilewati dan akun tersebut melihat SELURUH data semua
                // lemma. Itu fail-open, jadi tolak permintaannya (fail-closed).
                if ($resolvedLembagaId === null) {
                    // Pengecualian sempit: endpoint yang memang dipakai untuk
                    // memilih/menkonfirmasi lemma (profil & ganti lemma) tetap boleh
                    // dilayani supaya akun seperti ini punya jalur pemulihan
                    // (pilih lemma) — endpoint ini tidak mengembalikan data
                    // tenant, hanya data akun.
                    if ($this->adalahEndpointPemilihanLembaga($request)) {
                        return $next($request);
                    }

                    Log::warning('lembaga.tidak_ter_resolve', [
                        'aktor_id' => $user->id,
                        'role' => $user->role?->nama_role,
                    ]);

                    abort(403, 'Lembaga aktif belum dapat ditentukan untuk akun ini.');
                }
            }
        }

        return $next($request);
    }

    /**
     * Endpoint yang dipakai akun untuk memprofilkan diri dan memilih/ganti
     * lemma. Endpoint ini tidak mengembalikan data tenant, jadi tetap boleh
     * dilayani meski lemma aktif belum dapat dibuktikan.
     */
    private function adalahEndpointPemilihanLembaga(Request $request): bool
    {
        return $request->is('api/auth/me', 'api/auth/switch-lembaga');
    }
}
