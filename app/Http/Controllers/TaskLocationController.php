<?php

namespace App\Http\Controllers;

use App\Enums\TaskStatus;
use App\Models\Task;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Live tracking lokasi pelaksana untuk pemilik tugas.
 *
 * Privasi (NFR-02, NFR-08): posisi HANYA disimpan di cache dengan masa hidup
 * singkat, tidak ditulis ke database. Hanya pelaksana yang boleh menulis, hanya
 * pemilik tugas (dan admin) yang boleh membaca, dan hanya saat tugas berstatus
 * "in_progress". Cache dihapus saat tugas ditandai selesai atau klaim dilepas.
 */
class TaskLocationController extends Controller
{
    public const LOCATION_CACHE_KEY = 'task:%d:location';
    private const TTL_MINUTES = 3;

    public function update(Request $request, Task $task)
    {
        if ($request->user()->id !== $task->runner_id) {
            return $this->error('Hanya pelaksana tugas ini yang dapat membagikan lokasi.', 403);
        }

        if ($task->status !== TaskStatus::InProgress->value) {
            return $this->error('Lokasi hanya dapat dibagikan saat tugas sedang dikerjakan.', 422);
        }

        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        Cache::put(
            sprintf(self::LOCATION_CACHE_KEY, $task->id),
            [
                'lat' => (float) $data['lat'],
                'lng' => (float) $data['lng'],
                'accuracy' => isset($data['accuracy']) ? (int) round($data['accuracy']) : null,
                'updated_at' => now()->toIso8601String(),
            ],
            now()->addMinutes(self::TTL_MINUTES),
        );

        return $this->success(null, 'Lokasi diperbarui.');
    }

    public function show(Request $request, Task $task)
    {
        $user = $request->user();

        if ($user->id !== $task->requester_id && ! $user->is_admin) {
            return $this->error('Hanya pemilik tugas yang dapat melihat lokasi pelaksana.', 403);
        }

        if ($task->status !== TaskStatus::InProgress->value) {
            return $this->success(['active' => false, 'location' => null], 'Pelacakan tidak aktif.');
        }

        $location = Cache::get(sprintf(self::LOCATION_CACHE_KEY, $task->id));

        if (! $location) {
            return $this->success(
                ['active' => true, 'location' => null],
                'Pelaksana belum membagikan lokasi.'
            );
        }

        $runner = [(float) $location['lat'], (float) $location['lng']];

        $toPickup = $task->pickup_lat !== null
            ? $this->distanceMeters($runner[0], $runner[1], (float) $task->pickup_lat, (float) $task->pickup_lng)
            : null;

        $toDropoff = $task->dropoff_lat !== null
            ? $this->distanceMeters($runner[0], $runner[1], (float) $task->dropoff_lat, (float) $task->dropoff_lng)
            : null;

        return $this->success([
            'active' => true,
            'location' => $location + [
                // Bilangan bulat (sebelumnya bisa desimal pada Carbon 3).
                'seconds_ago' => max(0, (int) round(now()->diffInSeconds(Carbon::parse($location['updated_at']), true))),
                'distance_to_pickup_m' => $toPickup,
                'distance_to_dropoff_m' => $toDropoff,
                // Dipertahankan agar FE lama tidak rusak: tujuan, atau penjemputan bila tujuan kosong.
                'distance_to_target_m' => $toDropoff ?? $toPickup,
            ],
        ], 'Lokasi pelaksana berhasil diambil.');
    }

    // Rumus Haversine (meter)
    private function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $earthRadius = 6371000;

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return (int) round($earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }
}