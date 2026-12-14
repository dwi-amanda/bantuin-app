<?php

namespace App\Services;

/**
 * FR-09 & FR-10: estimasi harga wajar. Mengutamakan model ML, dengan
 * fallback formula rule-based (gaya tarif ojek online) saat ML Service
 * belum tersedia / belum cukup data historis (cold-start).
 */
class PricingService
{
    private const BASE_FARE = 3000;
    private const PER_KM_RATE = 2000;

    private const URGENCY_MULTIPLIER = [
        'low' => 1.0,
        'normal' => 1.1,
        'high' => 1.3,
    ];

    public function __construct(
        private GeoService $geoService,
        private MLClientService $mlClient,
    ) {}

    public function suggestPrice(array $task, string $urgency = 'normal'): array
    {
        $distanceKm = $this->geoService->distanceInKm(
            (float) $task['pickup_lat'],
            (float) $task['pickup_lng'],
            (float) ($task['dropoff_lat'] ?? $task['pickup_lat']),
            (float) ($task['dropoff_lng'] ?? $task['pickup_lng']),
        );

        $mlPrice = $this->mlClient->suggestPrice([
            'category' => $task['category'] ?? null,
            'distance_km' => $distanceKm,
            'urgency' => $urgency,
            'hour_of_day' => now()->hour,
        ]);

        if ($mlPrice !== null) {
            return ['price' => round($mlPrice, -2), 'source' => 'ml'];
        }

        $multiplier = self::URGENCY_MULTIPLIER[$urgency] ?? 1.0;
        $price = (self::BASE_FARE + ($distanceKm * self::PER_KM_RATE)) * $multiplier;

        return ['price' => round($price, -2), 'source' => 'rule_based'];
    }
}
