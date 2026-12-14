<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Enums\TaskStatus;
use App\Services\GeoService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Task extends Model
{
    use HasFactory;

    public const PAYMENT_MIDTRANS = 'midtrans';
    public const PAYMENT_CASH = 'cash';

    protected $fillable = [
        'requester_id', 'runner_id', 'title', 'description', 'category',
        'campus', 'category_source', 'urgency', 'suggested_price', 'final_price',
        'payment_method',
        'pickup_lat', 'pickup_lng', 'pickup_label',
        'dropoff_lat', 'dropoff_lng', 'dropoff_label',
        'deadline_at', 'status',
        // Kolom waktu/lokasi progres -- sebelumnya tidak ada di $fillable
        // sehingga diam-diam tidak pernah tersimpan.
        'claimed_at', 'last_released_at', 'delivered_at',
        'delivered_lat', 'delivered_lng', 'confirmed_at', 'cancelled_at',
    ];

    // Jarak garis lurus titik jemput -> titik tujuan (km), ikut tampil di JSON.
    protected $appends = ['route_distance_km'];

    protected function casts(): array
    {
        return [
            'deadline_at' => 'datetime',
            'claimed_at' => 'datetime',
            'last_released_at' => 'datetime',
            'delivered_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'pickup_lat' => 'decimal:7',
            'pickup_lng' => 'decimal:7',
            'dropoff_lat' => 'decimal:7',
            'dropoff_lng' => 'decimal:7',
            'delivered_lat' => 'decimal:7',
            'delivered_lng' => 'decimal:7',
            'final_price' => 'decimal:2',
            'suggested_price' => 'decimal:2',
        ];
    }

    /**
     * Jarak jemput -> antar dengan Haversine (GeoService). Null bila salah satu
     * titik belum punya koordinat, atau kolomnya tidak ikut di-select.
     */
    protected function routeDistanceKm(): Attribute
    {
        return Attribute::get(function () {
            $attributes = $this->getAttributes();

            $pickupLat = $attributes['pickup_lat'] ?? null;
            $pickupLng = $attributes['pickup_lng'] ?? null;
            $dropoffLat = $attributes['dropoff_lat'] ?? null;
            $dropoffLng = $attributes['dropoff_lng'] ?? null;

            if ($pickupLat === null || $pickupLng === null || $dropoffLat === null || $dropoffLng === null) {
                return null;
            }

            return round(
                app(GeoService::class)->distanceInKm(
                    (float) $pickupLat,
                    (float) $pickupLng,
                    (float) $dropoffLat,
                    (float) $dropoffLng,
                ),
                2,
            );
        });
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function runner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'runner_id');
    }

    // latestOfMany(): mendukung retry pembayaran -- kalau percobaan pertama
    // gagal/expired, Payment baru dibuat (bukan menimpa baris lama), dan
    // relasi ini selalu mengambil yang PALING BARU sebagai payment "aktif".
    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function dispute(): HasOne
    {
        return $this->hasOne(Dispute::class);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('status', TaskStatus::Pending->value);
    }

    public function scopeCategory(Builder $query, ?string $category): Builder
    {
        return $category ? $query->where('category', $category) : $query;
    }

    public function scopeCampus(Builder $query, ?string $campus): Builder
    {
        return $campus ? $query->where('campus', $campus) : $query;
    }

    public function isPending(): bool
    {
        return $this->status === TaskStatus::Pending->value;
    }

    public function isCash(): bool
    {
        return $this->payment_method === self::PAYMENT_CASH;
    }

    /**
     * Syarat mulai bekerja: tugas cash selalu boleh; tugas Midtrans hanya
     * jika dana sudah ditahan sistem (escrow, status "held").
     */
    public function hasSecuredPayment(): bool
    {
        return $this->isCash()
            || $this->payments()->where('status', PaymentStatus::Held->value)->exists();
    }
}