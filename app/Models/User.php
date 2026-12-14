<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'password', 'phone', 'campus_verified', 'avatar_path',
        'nim', 'prodi', 'fakultas', 'google_id',
    ];

    // wallet_balance disembunyikan agar saldo tidak bocor lewat relasi (mis.
    // requester/runner di data tugas). Saldo diambil lewat GET /wallet.
    protected $hidden = ['password', 'remember_token', 'wallet_balance'];

    // URL foto profil otomatis ikut di setiap JSON user.
    protected $appends = ['avatar_url'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'campus_verified' => 'boolean',
            'is_suspended' => 'boolean',
            'is_admin' => 'boolean',
            'trust_score' => 'decimal:2',
            'wallet_balance' => 'decimal:2',
        ];
    }

    protected function avatarUrl(): Attribute
    {
        return Attribute::get(
            function () {
                if (! $this->avatar_path) {
                    return null;
                }

                /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
                $disk = Storage::disk('public');

                return $disk->url($this->avatar_path);
            }
        );
    }

    // Catatan: tidak ada kolom "role" terpisah -- satu akun bisa berperan
    // sebagai requester (pembuat tugas) maupun runner (pengklaim tugas),
    // sesuai FR-02.

    public function tasksRequested(): HasMany
    {
        return $this->hasMany(Task::class, 'requester_id');
    }

    public function tasksRun(): HasMany
    {
        return $this->hasMany(Task::class, 'runner_id');
    }

    public function receivedReviews(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewee_id');
    }

    public function givenReviews(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewer_id');
    }

    public function trustScoreLogs(): HasMany
    {
        return $this->hasMany(TrustScoreLog::class);
    }

    public function withdrawals(): HasMany
    {
        return $this->hasMany(Withdrawal::class);
    }

    public function isEligibleToClaimTasks(): bool
    {
        return $this->campus_verified && ! $this->is_suspended;
    }

public function sendEmailVerificationNotification(): void
    {
        (new \App\Notifications\VerifyEmailNotification())->sendViaBrevo($this);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \App\Notifications\ResetPasswordNotification($token));
    }
}
