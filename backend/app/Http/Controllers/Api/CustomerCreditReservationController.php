<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\CustomerCreditAuthorizationException;
use App\Exceptions\CustomerCreditBlockedException;
use App\Exceptions\CustomerCreditException;
use App\Exceptions\PeriodeTutupException;
use App\Http\Controllers\Controller;
use App\Models\AkunPengguna;
use App\Models\CustomerCredit;
use App\Models\CustomerCreditReservation;
use App\Services\Keuangan\CustomerCreditHakAkses;
use App\Services\Keuangan\CustomerCreditOtorisasi;
use App\Services\Keuangan\CustomerCreditReservationService;
use App\Services\Keuangan\CustomerCreditSaldoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Endpoint alur reservasi kredit pelanggan (Batch C.2A).
 *
 * ## Bentuk kontrol
 *
 *   - **Aktor** selalu dari token autentikasi, tidak pernah dari body.
 *   - **Tenant** selalu Mentioned eksplisit dan diverifikasi keanggotaannya
 *     di lapisan servis (`CustomerCreditOtorisasi::assertAnggotaLembaga`).
 *     Nilai dari klien tidak pernah dipercaya apa adanya.
 *   - **Halaman baca** (saldo, daftar reservasi) tidak pernah menulis apa pun.
 *
 * ## Pemetaan error
 *
 *   - 403 — aktor tidak punya izin, atau bukan anggota tenant.
 *   - 404 — sumber daya tidak ada pada tenant yang diminta. Pesannya tidak
 *     membocorkan keberadaan sumber daya milik tenant lain.
 *   - 409 — keadaan tidak cocok: saldo tidak cukup, status reservasi tidak
 *     cocok, atau operasi diblokir kebijakan yang belum diputuskan.
 *   - 422 — masukan tidak valid (nominal bukan desimal, alasan kosong).
 */
class CustomerCreditReservationController extends Controller
{
    public function __construct(
        private CustomerCreditReservationService $reservasi,
        private CustomerCreditSaldoService $saldo,
        private CustomerCreditOtorisasi $otorisasi,
    ) {}

    /**
     * Saldo kewajiban kredit pelanggan: posted, reserved, available.
     */
    public function saldo(Request $request, string $customerCreditId): JsonResponse
    {
        return $this->jalankan(function () use ($request, $customerCreditId) {
            $aktor = $this->aktor($request);
            $lembagaId = $this->tenantId($request);

            $this->otorisasiLihat($aktor, $lembagaId);

            $header = CustomerCredit::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->whereKey($customerCreditId)
                ->first();

            if (! $header) {
                return $this->tidakDitemukan('Saldo kewajiban kredit pelanggan tidak ditemukan.');
            }

            $saldo = $this->saldo->saldo($lembagaId, $customerCreditId);

            return response()->json([
                'message' => 'Saldo kewajiban kredit pelanggan.',
                'data' => [
                    'customer_credit_id' => (string) $header->id,
                    'nominal' => (string) $header->nominal,
                    'posted' => $saldo['posted'],
                    'reserved' => $saldo['reserved'],
                    'available' => $saldo['available'],
                ],
            ]);
        });
    }

    /**
     * Daftar reservasi pada tenant.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->jalankan(function () use ($request) {
            $aktor = $this->aktor($request);
            $lembagaId = $this->tenantId($request);

            $this->otorisasiLihat($aktor, $lembagaId);

            $status = $request->query('status');
            $customerCreditId = $request->query('customer_credit_id');

            $query = CustomerCreditReservation::withoutGlobalScope('lembaga')
                ->where('lembaga_id', $lembagaId)
                ->orderByDesc('created_at');

            if (is_string($status) && $status !== '') {
                $query->where('status', $status);
            }

            if (is_string($customerCreditId) && $customerCreditId !== '') {
                $query->where('customer_credit_id', $customerCreditId);
            }

            $reservasi = $query->get()->map(fn (CustomerCreditReservation $r) => [
                'id' => (string) $r->id,
                'customer_credit_id' => (string) $r->customer_credit_id,
                'invoice_id' => $r->invoice_id ? (string) $r->invoice_id : null,
                'tipe' => (string) $r->tipe,
                'nominal' => (string) $r->nominal,
                'status' => (string) $r->status,
                'requested_by' => $r->requested_by ? (string) $r->requested_by : null,
                'decided_by' => $r->decided_by ? (string) $r->decided_by : null,
                'decided_at' => $r->decided_at ? $r->decided_at->toDateTimeString() : null,
                'alasan' => $r->alasan,
                'created_at' => $r->created_at?->toDateTimeString(),
            ]);

            return response()->json([
                'message' => 'Daftar reservasi.',
                'data' => $reservasi,
            ]);
        });
    }

    /**
     * Ajukan reservasi (status `menunggu` — belum mengunci dana).
     */
    public function store(Request $request): JsonResponse
    {
        return $this->jalankan(function () use ($request) {
            $aktor = $this->aktor($request);
            $lembagaId = $this->tenantId($request);

            $reservasi = $this->reservasi->ajukan(
                $aktor,
                $lembagaId,
                (string) $request->input('customer_credit_id'),
                (string) $request->input('tipe', CustomerCreditReservation::TIPE_ALOKASI),
                (string) $request->input('nominal'),
                $request->input('invoice_id'),
                (string) $request->input('idempotency_key'),
                $request->input('alasan'),
                $request->input('sumber_bukti'),
            );

            return response()->json([
                'message' => 'Permintaan reservasi diajukan. Dana belum terkunci sampai disetujui.',
                'data' => $this->ringkas($reservasi),
            ], 201);
        });
    }

    /**
     * Setujui reservasi — dana terkunci pada status `disetujui`.
     */
    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->jalankan(function () use ($request, $id) {
            $aktor = $this->aktor($request);
            $lembagaId = $this->tenantId($request);

            $reservasi = $this->cariReservasi($lembagaId, $id);

            $hasil = $this->reservasi->setujui($aktor, $lembagaId, $reservasi, $request->input('alasan'));

            return response()->json([
                'message' => 'Reservasi disetujui. Dana kini terkunci.',
                'data' => $this->ringkas($hasil),
            ]);
        });
    }

    /**
     * Tolak reservasi — dana tidak pernah terkunci.
     */
    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->jalankan(function () use ($request, $id) {
            $aktor = $this->aktor($request);
            $lembagaId = $this->tenantId($request);

            $reservasi = $this->cariReservasi($lembagaId, $id);

            $hasil = $this->reservasi->tolak(
                $aktor,
                $lembagaId,
                $reservasi,
                (string) $request->input('alasan', ''),
            );

            return response()->json([
                'message' => 'Reservasi ditolak.',
                'data' => $this->ringkas($hasil),
            ]);
        });
    }

    /**
     * Batalkan reservasi oleh pemohon — dana dilepas dari kunci.
     */
    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->jalankan(function () use ($request, $id) {
            $aktor = $this->aktor($request);
            $lembagaId = $this->tenantId($request);

            $reservasi = $this->cariReservasi($lembagaId, $id);

            $hasil = $this->reservasi->batalkan(
                $aktor,
                $lembagaId,
                $reservasi,
                (string) $request->input('alasan', ''),
            );

            return response()->json([
                'message' => 'Reservasi dibatalkan.',
                'data' => $this->ringkas($hasil),
            ]);
        });
    }

    /**
     * Eksekusi alokasi atas reservasi yang sudah disetujui.
     */
    public function execute(Request $request, string $id): JsonResponse
    {
        return $this->jalankan(function () use ($request, $id) {
            $aktor = $this->aktor($request);
            $lembagaId = $this->tenantId($request);

            $reservasi = $this->cariReservasi($lembagaId, $id);

            $hasil = $this->reservasi->eksekusi($aktor, $lembagaId, $reservasi);

            return response()->json([
                'message' => 'Alokasi dieksekusi.',
                'data' => $hasil,
            ]);
        });
    }

    // ═══════════════════════════════════════════════════════════════════
    // Helper
    // ═══════════════════════════════════════════════════════════════════

    /**
     * @return array<string, mixed>
     */
    private function ringkas(CustomerCreditReservation $reservasi): array
    {
        return [
            'id' => (string) $reservasi->id,
            'customer_credit_id' => (string) $reservasi->customer_credit_id,
            'invoice_id' => $reservasi->invoice_id ? (string) $reservasi->invoice_id : null,
            'tipe' => (string) $reservasi->tipe,
            'nominal' => (string) $reservasi->nominal,
            'status' => (string) $reservasi->status,
            'requested_by' => $reservasi->requested_by ? (string) $reservasi->requested_by : null,
            'decided_by' => $reservasi->decided_by ? (string) $reservasi->decided_by : null,
            'decided_at' => $reservasi->decided_at ? $reservasi->decided_at->toDateTimeString() : null,
            'alasan' => $reservasi->alasan,
            'created_at' => $reservasi->created_at?->toDateTimeString(),
        ];
    }

    /**
     * Reservasi milik tenant yang diminta, atau 404.
     */
    private function cariReservasi(string $lembagaId, string $id): CustomerCreditReservation
    {
        $reservasi = CustomerCreditReservation::withoutGlobalScope('lembaga')
            ->where('lembaga_id', $lembagaId)
            ->whereKey($id)
            ->first();

        if (! $reservasi) {
            abort(404, 'Reservasi tidak ditemukan pada tenant yang diminta.');
        }

        return $reservasi;
    }

    private function aktor(Request $request): AkunPengguna
    {
        $aktor = $request->user();

        if (! $aktor instanceof AkunPengguna) {
            abort(401, 'Tidak terautentikasi.');
        }

        return $aktor;
    }

    /**
     * Tenant selalu Mentioned eksplisit dan divalidasi keanggotaannya di
     * lapisan servis.
     */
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

    /**
     * @throws CustomerCreditAuthorizationException
     */
    private function otorisasiLihat(AkunPengguna $aktor, string $lembagaId): void
    {
        $this->otorisasi->assertIzin($aktor, CustomerCreditHakAkses::AKSI_LIHAT, $lembagaId);
    }

    /**
     * @param  callable(): JsonResponse  $callback
     */
    private function jalankan(callable $callback): JsonResponse
    {
        try {
            return $callback();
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

    private function tidakDitemukan(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 404);
    }
}
