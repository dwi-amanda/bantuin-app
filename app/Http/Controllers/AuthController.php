<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterRequest;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

class AuthController extends Controller
{
    public function register(RegisterRequest $request)
    {
        $user = User::create([
            'name' => $request->validated('name'),
            'email' => $request->validated('email'),
            'phone' => $request->validated('phone'),
            'password' => Hash::make($request->validated('password')),
        ]);

        // Event ini memicu pengiriman email verifikasi (SMTP) ke email kampus.
        event(new \Illuminate\Auth\Events\Registered($user));

        AuditLog::record($user->id, 'user.registered', User::class, $user->id);

        return $this->success($user, 'Registrasi berhasil. Silakan cek email kampus untuk verifikasi.', 201);
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $existing = User::where('email', $credentials['email'])->first();
        if ($existing && is_null($existing->password)) {
            throw ValidationException::withMessages([
                'email' => ['Akun ini terdaftar lewat Google. Silakan login dengan Google.'],
            ]);
        }

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages(['email' => ['Email atau password salah.']]);
        }

        $user = Auth::user();
        if ($user->is_suspended) {
            Auth::logout();
            throw ValidationException::withMessages(['email' => ['Akun sedang dibekukan. Hubungi admin.']]);
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return $this->success(['user' => $user, 'token' => $token], 'Login berhasil.');
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return $this->success(null, 'Berhasil logout.');
    }

    public function me(Request $request)
    {
        return $this->success($request->user(), 'Data pengguna berhasil diambil.');
    }

    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);
        Password::sendResetLink($request->only('email'));
        return $this->success(null, 'Kalau email terdaftar, link reset password sudah dikirim.');
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)->mixedCase()->numbers()],
        ]);

        $status = Password::reset($data, function ($user, $password) {
            $user->update(['password' => Hash::make($password)]);
            AuditLog::record($user->id, 'user.password_reset', User::class, $user->id);
        });

        if ($status !== Password::PASSWORD_RESET) {
            return $this->error(__($status), 422);
        }

        return $this->success(null, 'Password berhasil direset.');
    }

    public function verifyEmail(Request $request, $id, $hash)
    {
        $user = User::findOrFail($id);
        $frontend = rtrim(config('app.frontend_url'), '/');

        if (! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
            return redirect($frontend . '/email-verified?status=invalid');
        }
        if ($user->hasVerifiedEmail()) {
            return redirect($frontend . '/email-verified?status=already');
        }

        $user->markEmailAsVerified();
        $user->update(['campus_verified' => true]);

        AuditLog::record($user->id, 'user.email_verified', User::class, $user->id);

        return redirect($frontend . '/email-verified?status=success');
    }

    // Untuk user yang SUDAH login tapi email belum terverifikasi (banner di FE).
    public function resendVerificationPublic(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);

        $user = User::where('email', $request->input('email'))->first();
        if ($user && ! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return $this->success(null, 'Jika email terdaftar dan belum terverifikasi, link verifikasi sudah dikirim ulang.');
    }

    // BARU -- untuk halaman "Cek Email Kampus" setelah registrasi (belum login).
    // Respons selalu sama supaya tidak membocorkan apakah email terdaftar.
public function resendVerificationEmail(Request $request)
{
    if ($request->user()->hasVerifiedEmail()) {
        return $this->error('Email sudah terverifikasi.', 422);
    }

    try {
        $this->sendVerificationEmailViaBrevo($request->user());
    } catch (\Throwable $e) {
        return $this->error('Gagal mengirim email verifikasi. Coba lagi.', 500);
    }

    return $this->success(null, 'Email verifikasi sudah dikirim ulang.');
}
    
    private function sendVerificationEmailViaBrevo(User $user): void
{
    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify', // pastikan nama route verifikasi email kamu sesuai
        now()->addMinutes(config('auth.verification.expire', 60)),
        [
            'id' => $user->getKey(),
            'hash' => sha1($user->getEmailForVerification()),
        ]
    );

    $response = Http::timeout(10)
        ->withHeaders([
            'accept' => 'application/json',
            'api-key' => config('services.brevo.key'),
            'content-type' => 'application/json',
        ])
        ->post('https://api.brevo.com/v3/smtp/email', [
            'sender' => [
                'name' => config('mail.from.name', 'Bantuin.'),
                'email' => config('mail.from.address', 'dwiamanda.1078@gmail.com'),
            ],
            'to' => [
                [
                    'email' => $user->email,
                    'name' => $user->name ?? $user->email,
                ],
            ],
            'subject' => 'Verifikasi Email Akun Bantuin.',
            'htmlContent' => '<p>Halo ' . e($user->name) . ',</p>'
                . '<p>Klik tautan berikut untuk memverifikasi email kampus kamu:</p>'
                . '<p><a href="' . e($verificationUrl) . '">Verifikasi Email</a></p>',
        ]);

    if ($response->failed()) {
        logger()->error('Brevo verification email failed', [
            'user_id' => $user->id,
            'status' => $response->status(),
            'body' => $response->body(),
        ]);
        throw new \RuntimeException('Gagal mengirim email verifikasi.');
    }
}
}
