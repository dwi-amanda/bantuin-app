<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->campus_verified ?? false;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:50', function ($attribute, $value, $fail) {
                $taxonomy = app(\App\Services\MLClientService::class)->getCategories();
                if ($taxonomy !== null && ! in_array($value, $taxonomy['categories'] ?? [], true)) {
                    $fail('Kategori harus salah satu dari: ' . implode(', ', $taxonomy['categories']));
                }
            }],
            'campus' => ['required', Rule::in(array_keys(config('bantuin.campuses')))],
            'urgency' => ['nullable', 'in:low,normal,high'],
            'final_price' => ['nullable', 'numeric', 'min:1000', 'max:5000000'], // boleh kosong, dipakai saran ML
            'payment_method' => ['nullable', 'in:midtrans,cash'],
            'pickup_lat' => ['required', 'numeric', 'between:-90,90'],
            'pickup_lng' => ['required', 'numeric', 'between:-180,180'],
            'pickup_label' => ['nullable', 'string', 'max:255'],
            // Tujuan opsional, tetapi nama + titik peta harus selalu satu paket
            // agar runner tahu koordinat pengantaran.
            'dropoff_lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:dropoff_lng,dropoff_label'],
            'dropoff_lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:dropoff_lat,dropoff_label'],
            'dropoff_label' => ['nullable', 'string', 'max:255', 'required_with:dropoff_lat,dropoff_lng'],
            'deadline_at' => ['nullable', 'date', 'after:now'],
        ];
    }

    public function messages(): array
    {
        return [
            'campus.required' => 'Pilih kampus lokasi tugas (Ketintang, Lidah Wetan, atau Magetan).',
            'campus.in' => 'Kampus yang dipilih tidak valid.',
            'dropoff_lat.required_with' => 'Tandai titik tujuan pada peta bila lokasi tujuan diisi.',
            'dropoff_lng.required_with' => 'Tandai titik tujuan pada peta bila lokasi tujuan diisi.',
            'dropoff_label.required_with' => 'Nama lokasi tujuan wajib diisi bila titik tujuan dipilih.',
        ];
    }
}