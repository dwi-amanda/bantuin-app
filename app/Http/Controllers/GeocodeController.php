<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Pencarian tempat untuk pemilih titik di peta (mis. "Gedung A10").
 *
 * Memakai Nominatim (OpenStreetMap). Aturan layanannya dijaga di sini:
 *  - maksimal 1 permintaan/detik secara global,
 *  - User-Agent yang mengidentifikasi aplikasi,
 *  - hasil di-cache, dan TIDAK dipakai untuk autocomplete (FE hanya memanggil
 *    saat user menekan Enter/Cari).
 */
class GeocodeController extends Controller
{
    private const ENDPOINT = 'https://nominatim.openstreetmap.org/search';

    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:3', 'max:100'],
            'campus' => ['nullable', Rule::in(array_keys(config('bantuin.campuses')))],
        ]);

        $query = trim(preg_replace('/\s+/', ' ', $data['q']));
        $campusLabel = ! empty($data['campus']) ? config('bantuin.campuses.' . $data['campus']) : null;

        $cacheKey = 'geocode:' . md5(mb_strtolower($query) . '|' . ($data['campus'] ?? ''));
        $results = Cache::get($cacheKey);

        if ($results === null) {
            try {
                $results = $this->search($query, $campusLabel);
            } catch (RuntimeException $e) {
                return $this->error($e->getMessage(), 503);
            }

            Cache::put($cacheKey, $results, $results === [] ? now()->addHour() : now()->addDay());
        }

        return $this->success($results, count($results) ? 'Lokasi ditemukan.' : 'Lokasi tidak ditemukan.');
    }

    // Dua percobaan: dengan konteks kampus UNESA dulu, lalu kata kunci apa adanya.
    private function search(string $query, ?string $campusLabel): array
    {
        $attempts = array_values(array_unique([
            $campusLabel
                ? "{$query}, Universitas Negeri Surabaya, {$campusLabel}"
                : "{$query}, Universitas Negeri Surabaya",
            $query,
        ]));

        foreach ($attempts as $text) {
            $this->waitForTurn();

            $results = $this->request($text);

            if ($results !== []) {
                return $results;
            }
        }

        return [];
    }

    // Batas global 1 permintaan per detik ke Nominatim.
    private function waitForTurn(): void
    {
        $tries = 0;

        while (! RateLimiter::attempt('nominatim-global', 1, fn () => true, 1)) {
            if (++$tries > 12) {
                throw new RuntimeException('Layanan pencarian lokasi sedang sibuk. Coba lagi sebentar.');
            }

            usleep(250000);
        }
    }

    private function request(string $text): array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => $this->userAgent()])
                ->acceptJson()
                ->timeout(8)
                ->get(self::ENDPOINT, [
                    'q' => $text,
                    'format' => 'jsonv2',
                    'limit' => 6,
                    'countrycodes' => 'id',
                    'addressdetails' => 0,
                    'accept-language' => 'id',
                ]);
        } catch (\Throwable $e) {
            Log::warning('Nominatim tidak terjangkau.', ['error' => $e->getMessage()]);
            throw new RuntimeException('Pencarian lokasi tidak dapat dijangkau. Coba lagi nanti.');
        }

        if ($response->failed()) {
            Log::warning('Nominatim gagal.', ['status' => $response->status()]);
            throw new RuntimeException('Pencarian lokasi gagal. Coba lagi nanti.');
        }

        return collect($response->json() ?? [])
            ->filter(fn ($item) => isset($item['lat'], $item['lon'], $item['display_name']))
            ->map(fn ($item) => [
                'name' => ($item['name'] ?? '') !== ''
                    ? $item['name']
                    : trim(Str::before($item['display_name'], ',')),
                'label' => $item['display_name'],
                'lat' => (float) $item['lat'],
                'lng' => (float) $item['lon'],
                'type' => $item['type'] ?? null,
            ])
            ->values()
            ->all();
    }

    // Nominatim mewajibkan identitas aplikasi yang jelas. Isi MAIL_FROM_ADDRESS
    // dengan email kontak yang valid.
    private function userAgent(): string
    {
        return sprintf(
            '%s/1.0 (kontak: %s)',
            config('app.name', 'Bantuin'),
            config('mail.from.address', 'admin@example.com'),
        );
    }
}