<?php

namespace App\Http\Controllers;

use App\Services\MLClientService;
use App\Services\PricingService;
use Illuminate\Http\Request;

/**
 * FR-08 & FR-09: pratinjau kategori (ML) dan saran harga SEBELUM tugas
 * dipublikasikan, agar requester bisa mengonfirmasi atau mengubahnya.
 * Tidak menyimpan apa pun.
 */
class TaskPreviewController extends Controller
{
    public function __construct(
        private MLClientService $mlClient,
        private PricingService $pricingService,
    ) {}

    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'description' => ['required', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:50'],
            'urgency' => ['nullable', 'in:low,normal,high'],
            'pickup_lat' => ['required', 'numeric', 'between:-90,90'],
            'pickup_lng' => ['required', 'numeric', 'between:-180,180'],
            'dropoff_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'dropoff_lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $classification = $this->mlClient->classifyTask($data['description']);

        $category = $data['category'] ?? $classification['category'] ?? 'lainnya';
        $categorySource = isset($data['category']) ? 'manual' : ($classification ? 'ml' : 'manual');
        $urgency = $data['urgency'] ?? $classification['urgency'] ?? 'normal';

        $suggestion = $this->pricingService->suggestPrice(
            array_merge($data, ['category' => $category]),
            $urgency
        );

        return $this->success([
            'category' => $category,
            'category_source' => $categorySource,
            'urgency' => $urgency,
            'suggested_price' => $suggestion['price'],
            'price_source' => $suggestion['source'],
        ], 'Pratinjau tugas berhasil dibuat.');
    }
}