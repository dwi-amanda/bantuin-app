<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AccountSecurityController extends Controller
{
    // Status keamanan akun untuk halaman "Keamanan Akun" di FE.
    public function show(Request $request)
    {
        $user = $request->user();

        return $this->success([
            'has_password' => ! is_null($user->password),
            'google_linked' => ! empty($user->google_id),
            'email_verified' => $user->hasVerifiedEmail(),
            'campus_verified' => (bool) $user->campus_verified,
            'active_sessions' => $user->tokens()->count(),
        ], 'Status keamanan akun berhasil diambil.');
    }

    // Ubah password. Akun yang daftar lewat Google (belum punya password)
    // boleh langsung membuat password tanpa "password saat ini".
    public function updatePassword(Request $request)
    {
        $user = $request->user();
        $hasPassword = ! is_null($user->password);

        $data = $request->validate([
            'current_password' => [Rule::requiredIf($hasPassword), 'nullable', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)->mixedCase()->numbers()],
        ]);

        if ($hasPassword && ! Hash::check($data['current_password'] ?? '', $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Password saat ini salah.'],
            ]);
        }

        if ($hasPassword && Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['Password baru tidak boleh sama dengan password saat ini.'],
            ]);
        }

        // Cast 'hashed' pada model User meng-hash otomatis.
        $user->update(['password' => $data['password']]);

        // Cabut semua sesi lain demi keamanan; sesi saat ini tetap aktif.
        $currentTokenId = $request->user()->currentAccessToken()->id ?? null;
        $user->tokens()->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))->delete();

        AuditLog::record($user->id, 'user.password_changed', User::class, $user->id);

        return $this->success(null, $hasPassword ? 'Password berhasil diubah.' : 'Password berhasil dibuat.');
    }

    // Keluar dari semua perangkat lain (token selain yang sedang dipakai).
    public function logoutOthers(Request $request)
    {
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()->id ?? null;

        $revoked = $user->tokens()
            ->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))
            ->delete();

        AuditLog::record($user->id, 'user.logout_other_devices', User::class, $user->id, ['revoked' => $revoked]);

        return $this->success(['revoked' => $revoked], 'Berhasil keluar dari perangkat lain.');
    }
}