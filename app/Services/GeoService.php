<?php

namespace App\Services;

/**
 * Menangani kalkulasi geospasial dasar tanpa dependensi API berbayar.
 * FR-29 (perhitungan jarak) & pendukung FR-18 (verifikasi radius lokasi).
 */
class GeoService
{
    private const EARTH_RADIUS_KM = 6371;

    public function distanceInKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return self::EARTH_RADIUS_KM * $c;
    }

    public function isWithinRadius(float $lat1, float $lng1, float $lat2, float $lng2, float $radiusMeters): bool
    {
        return $this->distanceInKm($lat1, $lng1, $lat2, $lng2) * 1000 <= $radiusMeters;
    }
}
