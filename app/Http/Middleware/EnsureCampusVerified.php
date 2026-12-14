<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * NFR-04 pendukung: beberapa aksi (posting tugas, klaim tugas) hanya
 * boleh dilakukan user yang sudah terverifikasi email kampus (FR-01).
 */
class EnsureCampusVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->campus_verified) {
            return response()->json([
                'message' => 'Akun belum terverifikasi sebagai mahasiswa aktif. Selesaikan verifikasi email kampus terlebih dahulu.',
            ], 403);
        }

        if ($request->user()->is_suspended) {
            return response()->json(['message' => 'Akun sedang dibekukan.'], 403);
        }

        return $next($request);
    }
}
