<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\CustomerCreditAuthorizationException;
use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditException;
use App\Exceptions\PeriodeTutupException;
use App\Http\Controllers\Controller;
use App\Models\AkunPengguna;
use App\Services\Keuangan\CustomerCreditHakAkses;
use App\Services\Keuangan\CustomerCreditMonetaryCorrectionService;
use App\Services\Keuangan\CustomerCreditOtorisasi;
use App\Services\Keuangan\InvoiceArService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Endpoint koreksi moneter invoice (ADR-19, Batch C.2A).
 *
 * Koreksi moneter membukukan **selisih ekonomi yang sah** antara nominal
 * yang disetujui dan pendapatan yang sudah diakui — bukan pembalikan buta.
 *
 * Atribut yang wajib menyertai permintaan:
 *
 *   - `nominal_baru`    — nominal ekonomi yang disetujui (string desimal).
 *   - `idempotency_key` — identitas peristiwa yang stabil. Pengulangan
 *     permintaan dengan kunci sama tidak membuat jurnal kedua.
 *   - `bukti_persetujuan` — rujukan bukti persetujuan adjustment ekonomi.
 *     Nilai ini dicatat di jejak audit; layanan tidak pernah mengarangnya.
 *
 * `$lembagaId` dan `invoice_id` di URL harus milik tenant yang diminta;
 * kalau tidak, jawabannya 404 tanpa membocorkan keberadaan invoice itu.
 */
class CustomerCreditMonetaryCorrectionController extends Controller
{
    public function __construct(
        private CustomerCreditMonetaryCorrectionService $koreksi,
        private CustomerCreditOtorisasi $otorisasi,
        private InvoiceArService $invoiceAr,
    ) {}

    public function store(Request $request, string $invoiceId): JsonResponse
    {
        try {
            $aktor = $this->aktor($request);
            $lembagaId = $this->tenantId($request);

            $this->otorisasi->assertIzin($aktor, CustomerCreditHakAkses::AKSI_EKSEKUSI, $lembagaId);

            // `invoice` tidak punya kolom `lembaga_id`; kepemilikan tenant
            // lewat siklus. Karena itu invoice dicari lewat kontrak
            // penenan invoice yang sudah pasti milik tenant.
            try {
                $invoice = $this->invoiceAr->ambilInvoiceTenant($lembagaId, $invoiceId);
            } catch (CustomerCreditException) {
                abort(404, 'Invoice tidak ditemukan pada tenant yang diminta.');
            }

            $hasil = $this->koreksi->koreksi(
                $aktor,
                $lembagaId,
                $invoice,
                (string) $request->input('nominal_baru', ''),
                (string) $request->input('idempotency_key', ''),
                $request->input('bukti_persetujuan'),
                $request->input('catatan'),
            );

            return response()->json([
                'message' => $hasil['alasan'],
                'data' => [
                    'invoice_id' => (string) $invoice->id,
                    'delta' => $hasil['delta'],
                    'jurnal_dibuat' => $hasil['dibuat'],
                    'jurnal_id' => $hasil['jurnal'] ? (string) $hasil['jurnal']->id : null,
                    'nomor_jurnal' => $hasil['jurnal']?->nomor,
                    'total_debit' => $hasil['jurnal'] ? (string) $hasil['jurnal']->total_debit : null,
                    'total_kredit' => $hasil['jurnal'] ? (string) $hasil['jurnal']->total_kredit : null,
                ],
            ]);
        } catch (CustomerCreditAuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (CustomerCreditBlockedException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (CustomerCreditException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (PeriodeTutupException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function aktor(Request $request): AkunPengguna
    {
        $aktor = $request->user();

        if (! $aktor instanceof AkunPengguna) {
            abort(401, 'Tidak terautentikasi.');
        }

        return $aktor;
    }

    private function tenantId(Request $request): string
    {
        $lembagaId = $request->input('lembaga_id')
            ?? $request->query('lembaga_id')
            ?? $request->header('X-Lembaga-Id')
            ?? session('lembaga_id');

        if (! is_string($lembagaId) || trim($lembagaId) === '') {
            abort(422, 'Tenant wajib disebutkan eksplisit.');
        }

        return $lembagaId;
    }
}
