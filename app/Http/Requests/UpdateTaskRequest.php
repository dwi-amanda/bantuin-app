<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTaskRequest extends FormRequest
{
    // FR 2.3: hanya requester pemilik tugas, dan hanya selagi status masih pending
    // (tugas yang sudah diklaim tidak boleh diubah detailnya secara sepihak).
    public function authorize(): bool
    {
        $task = $this->route('task');

        return $task->requester_id === $this->user()->id && $task->isPending();
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:50', function ($attribute, $value, $fail) {
                $taxonomy = app(\App\Services\MLClientService::class)->getCategories();
                if ($taxonomy !== null && ! in_array($value, $taxonomy['categories'] ?? [], true)) {
                    $fail('Kategori harus salah satu dari: ' . implode(', ', $taxonomy['categories']));
                }
            }],
            'campus' => ['sometimes', 'required', Rule::in(array_keys(config('bantuin.campuses')))],
            'urgency' => ['sometimes', 'in:low,normal,high'],
            'final_price' => ['sometimes', 'numeric', 'min:1000', 'max:5000000'],
            'payment_method' => ['sometimes', 'in:midtrans,cash'],
            'pickup_lat' => ['sometimes', 'numeric', 'between:-90,90'],
            'pickup_lng' => ['sometimes', 'numeric', 'between:-180,180'],
            'pickup_label' => ['sometimes', 'nullable', 'string', 'max:255'],
            // Nama + titik tujuan satu paket (klien mengirim ketiganya, atau null semuanya).
            'dropoff_lat' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:dropoff_lng,dropoff_label'],
            'dropoff_lng' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:dropoff_lat,dropoff_label'],
            'dropoff_label' => ['sometimes', 'nullable', 'string', 'max:255', 'required_with:dropoff_lat,dropoff_lng'],
            'deadline_at' => ['sometimes', 'nullable', 'date', 'after:now'],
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