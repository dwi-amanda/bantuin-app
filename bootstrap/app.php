<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Configuration\Exceptions;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Otorisasi channel privat Reverb memakai token Sanctum (Bearer).
    // Endpoint yang dipakai Echo di FE: POST /api/broadcasting/auth
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'campus.verified' => \App\Http\Middleware\EnsureCampusVerified::class,
            'is.admin' => \App\Http\Middleware\EnsureIsAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\Illuminate\Validation\ValidationException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Data yang dikirim tidak valid.',
                    'data' => ['errors' => $e->errors()],
                ], 422);
            }
        });

        $exceptions->render(function (\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json(['status' => 'error', 'message' => 'Data tidak ditemukan.', 'data' => null], 404);
            }
        });

        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json(['status' => 'error', 'message' => 'Silakan login terlebih dahulu.', 'data' => null], 401);
            }
        });

        $exceptions->render(function (\Illuminate\Auth\Access\AuthorizationException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json(['status' => 'error', 'message' => 'Anda tidak memiliki akses untuk melakukan aksi ini.', 'data' => null], 403);
            }
        });

        // BARU: pertahankan status HTTP aslinya (429 rate limit, 405, 409, dst).
        // Tanpa ini, handler \Throwable di bawah mengubah semuanya jadi 500.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, $request) {
            if ($request->is('api/*')) {
                $status = $e->getStatusCode();
                $message = $status === 429
                    ? 'Terlalu banyak permintaan. Coba lagi beberapa saat lagi.'
                    : ($e->getMessage() ?: 'Permintaan tidak dapat diproses.');

                return response()->json(
                    ['status' => 'error', 'message' => $message, 'data' => null],
                    $status,
                    $e->getHeaders()
                );
            }
        });

        $exceptions->render(function (\Throwable $e, $request) {
            if ($request->is('api/*') && ! config('app.debug')) {
                return response()->json(['status' => 'error', 'message' => 'Terjadi kesalahan pada server.', 'data' => null], 500);
            }
        });
    })
    ->create();