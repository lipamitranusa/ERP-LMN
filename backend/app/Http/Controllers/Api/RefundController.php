<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\RefundAuthorizationException;
use App\Exceptions\RefundException;
use App\Exceptions\RefundValidationException;
use App\Http\Controllers\Controller;
use App\Models\AkunPengguna;
use App\Models\Invoice;
use App\Models\RefundRequest;
use App\Models\SiklusAkreditasi;
use App\Services\Refund\RefundApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint pengembalian dana tingkat invoice (Batch C.2B — C2A-F7).
 *
 * ## Bentuk kontrol
 *
 *   - **Aktor** selalu dari token autentikasi, tidak pernah dari body.
 *   - **Tenant** diturunkan dari sumber dayanya (`invoice.siklus.lembaga_id`)
 *     dan diverifikasi keanggotaannya di lapisan servis. Nilai dari klien
 *     tidak pernah dipercaya apa adanya.
 *   - **Halaman baca** (`pending`) hanya menampilkan refund milik tenant
 *     yang sedang aktif dan tidak pernah menulis apa pun.
 *
 * ## Pemetaan error
 *
 *   - 403 — aktor tidak punya izin, bukan anggota tenant, atau mencoba
 *     memeriksa permintaannya sendiri.
 *   - 404 — sumber daya tidak ada pada tenant yang diminta. Pesannya tidak
 *     membocorkan keberadaan sumber daya milik tenant lain.
 *   - 409 — keadaan tidak cocok: status refund tidak cocok, atau penyedia
 *     pembayaran belum mengonfirmasi refund.
 *   - 422 — masukan tidak valid (nominal bukan angka, alasan kosong).
 */
class RefundController extends Controller
{
    public function __construct(
        private RefundApprovalService $service,
    ) {}

    public function store(Request $request, string $invoiceId): JsonResponse
    {
        return $this->jalankan(function () use ($request, $invoiceId) {
            $aktor = $this->aktor($request);

            $data = $request->validate([
                'nominal' => 'required|numeric|min:1',
                'alasan' => 'required|string|min:10',
            ]);

            $invoice = $this->invoiceTerpakai($request, $aktor, $invoiceId);

            $refund = $this->service->ajukan(
                $aktor,
                $invoice,
                (string) $data['nominal'],
                (string) $data['alasan'],
            );

            return response()->json([
                'message' => 'Permintaan refund diajukan. Dana belum keluar sampai disetujui dan dieksekusi.',
                'data' => $refund,
            ], 201);
        });
    }

    public function pending(Request $request): JsonResponse
    {
        return $this->jalankan(function () use ($request) {
            $aktor = $this->aktor($request);
            $lembagaId = $this->tenantAktif($request, $aktor);

            $refunds = $this->service->daftarPending($lembagaId);

            return response()->json(['data' => $refunds]);
        });
    }

    public function approve(Request $request, string $refundId): JsonResponse
    {
        return $this->jalankan(function () use ($request, $refundId) {
            $aktor = $this->aktor($request);
            $refund = $this->refundTerpakai($request, $aktor, $refundId);

            $data = $request->validate([
                'catatan' => 'nullable|string|max:1000',
            ]);

            $result = $this->service->approve($aktor, $refund, $data['catatan'] ?? null);

            return response()->json(['data' => $result]);
        });
    }

    public function reject(Request $request, string $refundId): JsonResponse
    {
        return $this->jalankan(function () use ($request, $refundId) {
            $aktor = $this->aktor($request);
            $refund = $this->refundTerpakai($request, $aktor, $refundId);

            $data = $request->validate([
                'alasan' => 'required|string|min:5',
            ]);

            $result = $this->service->reject($aktor, $refund, (string) $data['alasan']);

            return response()->json(['data' => $result]);
        });
    }

    public function execute(Request $request, string $refundId): JsonResponse
    {
        return $this->jalankan(function () use ($request, $refundId) {
            $aktor = $this->aktor($request);
            $refund = $this->refundTerpakai($request, $aktor, $refundId);

            $result = $this->service->execute($aktor, $refund);

            return response()->json(['data' => $result]);
        });
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    private function aktor(Request $request): AkunPengguna
    {
        $aktor = $request->user();

        if (! $aktor instanceof AkunPengguna) {
            abort(401, 'Tidak terautentikasi.');
        }

        return $aktor;
    }

    /**
     * Tenant aktif untuk halaman baca.
     *
     * Middleware `lembaga` sudah menyelaraskan session dengan lemma yang
     * diminta dan diizinkan. Bila session kosong, lemma milik akun dipakai
     * sebagai cadangan.
     */
    private function tenantAktif(Request $request, AkunPengguna $aktor): string
    {
        $lembagaId = session('lembaga_id') ?? $aktor->lembaga_id;

        if (! is_string($lembagaId) || trim($lembagaId) === '') {
            abort(422, 'Tenant wajib disebutkan eksplisit.');
        }

        if (! $aktor->belongsToLembaga($lembagaId)) {
            abort(403, 'Akun bukan anggota tenant yang diminta.');
        }

        return $lembagaId;
    }

    /**
     * Invoice pada tenant aktif.
     *
     * Route memakai parameter biasa — bukan binding model — supaya
     * pemeriksaan tenant tidak bergantung pada session saat binding
     * dijalankan. Middleware `lembaga` dieksekusi **setelah** binding
     * route, sehingga session pada saat binding bisa saja masih menunjuk
     * tenant sebelumnya.
     */
    private function invoiceTerpakai(Request $request, AkunPengguna $aktor, string $invoiceId): Invoice
    {
        $lembagaId = $this->tenantAktif($request, $aktor);

        $invoice = Invoice::withoutGlobalScope('lembaga')->whereKey($invoiceId)->first();

        if (! $invoice || $this->tenantInvoice($invoice) !== $lembagaId) {
            abort(404, 'Invoice tidak ditemukan.');
        }

        return $invoice;
    }

    /**
     * Refund pada tenant aktif.
     *
     * Sumber daya milik tenant lain diperlakukan sama dengan sumber daya
     * yang tidak ada — pesannya sama, jadi keberadaannya tidak bocor.
     */
    private function refundTerpakai(Request $request, AkunPengguna $aktor, string $refundId): RefundRequest
    {
        $lembagaId = $this->tenantAktif($request, $aktor);

        $refund = RefundRequest::withoutGlobalScope('lembaga')->whereKey($refundId)->first();

        if (! $refund) {
            abort(404, 'Refund tidak ditemukan.');
        }

        $invoice = Invoice::withoutGlobalScope('lembaga')->find($refund->invoice_id);

        if (! $invoice || $this->tenantInvoice($invoice) !== $lembagaId) {
            abort(404, 'Refund tidak ditemukan.');
        }

        return $refund;
    }

    /**
     * Tenant pemilik invoice, dibaca tanpa global scope.
     */
    private function tenantInvoice(Invoice $invoice): ?string
    {
        $siklus = SiklusAkreditasi::withoutGlobalScope('lembaga')
            ->find($invoice->siklus_id);

        return is_string($siklus?->lembaga_id) ? $siklus->lembaga_id : null;
    }

    /**
     * @param  callable(): JsonResponse  $callback
     */
    private function jalankan(callable $callback): JsonResponse
    {
        try {
            return $callback();
        } catch (RefundAuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (RefundValidationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RefundException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }
}
