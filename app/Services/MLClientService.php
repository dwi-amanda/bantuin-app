<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

/**
 * FR-37 & FR-38: jembatan ke ML Service (Python) via REST API internal,
 * dengan fallback aman jika service tidak merespons -- alur bisnis utama
 * (buat tugas, bayar, dsb) tidak boleh berhenti hanya karena ML down.
 */
class MLClientService
{
    private string $baseUrl;
    private int $timeoutSeconds;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.ml.base_url'), '/');
        $this->timeoutSeconds = (int) config('services.ml.timeout', 2);
    }

    public function classifyTask(string $description): ?array
    {
        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->post("{$this->baseUrl}/classify", ['description' => $description]);

            if ($response->successful()) {
                // Format respons yang diharapkan dari ML Service:
                // { "category": "print", "urgency": "normal", "confidence": 0.87 }
                return $response->json();
            }
        } catch (\Throwable $e) {
            Log::warning('ML Service classifyTask gagal, fallback manual digunakan.', [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    public function suggestPrice(array $payload): ?float
    {
        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->post("{$this->baseUrl}/predict-price", $payload);

            if ($response->successful()) {
                return (float) $response->json('suggested_price');
            }
        } catch (\Throwable $e) {
            Log::warning('ML Service suggestPrice gagal, fallback rule-based digunakan.', [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    public function predictTrustScore(array $features): ?float
    {
        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->post("{$this->baseUrl}/predict-trust-score", $features);

            if ($response->successful()) {
                return (float) $response->json('trust_score');
            }
        } catch (\Throwable $e) {
            Log::warning('ML Service predictTrustScore gagal, fallback rule-based digunakan.', [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    public function checkSentimentMismatch(int $rating, string $comment): ?bool
    {
        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->post("{$this->baseUrl}/sentiment-check", ['rating' => $rating, 'comment' => $comment]);

            if ($response->successful()) {
                return (bool) $response->json('mismatch');
            }
        } catch (\Throwable $e) {
            Log::warning('ML Service sentiment check gagal.', ['error' => $e->getMessage()]);
        }

        return null; // null berarti tidak dicek, bukan "tidak ada mismatch"
    }

    public function getCategories(): ?array
    {
        if (Cache::has('ml_categories')) {
            return Cache::get('ml_categories');
        }

        try {
            $response = Http::timeout($this->timeoutSeconds)->get("{$this->baseUrl}/categories");
            if ($response->successful()) {
                $categories = $response->json();
                Cache::put('ml_categories', $categories, now()->addHour());
                return $categories;
            }
        } catch (\Throwable $e) {
            Log::warning('ML Service getCategories gagal.', ['error' => $e->getMessage()]);
        }

        return null;
    }
}
