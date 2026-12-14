<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GoogleAuthController extends Controller
{
    private const ALLOWED_DOMAIN_PATTERN = '/^[\w.+-]+@(mhs\.unesa\.ac\.id|unesa\.ac\.id)$/i';

    public function login(Request $request)
    {
        $request->validate(['id_token' => ['required', 'string']]);

        $payload = $this->verifyGoogleToken($request->input('id_token'));

        if (! $payload) {
            return $this->error('Token Google tidak valid atau kedaluwarsa.', 401);
        }
        if (($payload['email_verified'] ?? 'false') !== true && ($payload['email_verified'] ?? 'false') !== 'true') {
            return $this->error('Email Google belum terverifikasi oleh Google.', 403);
        }

        $email = strtolower($payload['email']);
        if (! preg_match(self::ALLOWED_DOMAIN_PATTERN, $email)) {
            return $this->error('Hanya email kampus UNESA (@mhs.unesa.ac.id atau @unesa.ac.id) yang diizinkan login lewat Google.', 403);
        }

        $user = User::where('email', $email)->first();

        if ($user) {
            if ($user->is_suspended) {
                return $this->error('Akun sedang dibekukan. Hubungi admin.', 403);
            }

            // Menautkan Google ke akun yang sudah ada.
            if (! $user->google_id) {
                $user->update(['google_id' => $payload['sub']]);
                AuditLog::record($user->id, 'user.google_linked', User::class, $user->id);
            }

            // Google sudah membuktikan kepemilikan email kampus ini, jadi akun
            // yang masih "belum terverifikasi" otomatis dianggap terverifikasi.
            if (! $user->hasVerifiedEmail() || ! $user->campus_verified) {
                $user->forceFill([
                    'email_verified_at' => $user->email_verified_at ?? now(),
                    'campus_verified' => true,
                ])->save();
                AuditLog::record($user->id, 'user.email_verified_via_google', User::class, $user->id);
            }
        } else {
            $user = new User([
                'name' => $payload['name'] ?? Str::before($email, '@'),
                'email' => $email,
                'google_id' => $payload['sub'],
                'password' => null,
            ]);
            // email_verified_at tidak ada di $fillable, jadi harus forceFill.
            $user->forceFill([
                'campus_verified' => true,
                'email_verified_at' => now(),
            ])->save();

            AuditLog::record($user->id, 'user.registered_via_google', User::class, $user->id);
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return $this->success(['user' => $user->fresh(), 'token' => $token], 'Login Google berhasil.');
    }

    private function verifyGoogleToken(string $idToken): ?array
    {
        try {
            $response = Http::timeout(8)->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $idToken]);
            if (! $response->successful()) {
                return null;
            }
            $payload = $response->json();
            $clientId = config('services.google.client_id');
            if (! $clientId || ($payload['aud'] ?? null) !== $clientId) {
                return null;
            }
            return $payload;
        } catch (\Throwable $e) {
            return null;
        }
    }
/**
 * Response untuk request yang gagal.
 */
protected function error($message, $status = 400)
{
    return response()->json([
        'success' => false,
        'message' => $message,
    ], $status);
}

/**
 * Response untuk request yang berhasil.
 */
protected function success(
    $data = [],
    $message = 'Berhasil.',
    $status = 200
) {
    return response()->json([
        'success' => true,
        'message' => $message,
        'data' => $data,
    ], $status);
}
    
}