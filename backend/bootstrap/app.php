<?php

use App\Exceptions\JurnalAkrualException;
use App\Exceptions\JurnalKonteksLembagaException;
use App\Exceptions\PeriodeTutupException;
use App\Http\Middleware\EnsurePrivilege;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLembagaSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->alias([
            'privilege' => EnsurePrivilege::class,
            'lembaga' => SetLembagaSession::class,
        ]);

        // Enable session untuk API routes (Sanctum token auth but fit for session-based scoping).
        $middleware->api(prepend: [
            StartSession::class,
        ]);

        $middleware->redirectGuestsTo(fn () => response()->json([
            'message' => 'Tidak terautentikasi. Silakan login ulang.',
        ], 401));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Penolakan pencatatan pada periode tertutup — 422, bukan 500.
        $exceptions->render(function (PeriodeTutupException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'tahun' => $e->tahun,
                'bulan' => $e->bulan,
            ], 422);
        });

        // Jurnal akrual (pengakuan pendapatan / pembalikan) gagal dibuat —
        // 422, bukan 500: permintaannya valid, tetapi data akuntansinya
        // belum lengkap. Transaksi bisnis ikut dibatalkan oleh rollback.
        $exceptions->render(function (JurnalAkrualException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        });

        // Konteks lemma tidak tersedia saat menulis jurnal — 422.
        $exceptions->render(function (JurnalKonteksLembagaException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        });
    })->create();
