<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'string', 'max:20'],
            // FR 1.7: NIM unik per user, boleh kosong dulu lalu diisi menyusul
            'nim' => [
                'sometimes', 'nullable', 'string', 'max:20',
                Rule::unique('users', 'nim')->ignore($this->user()->id),
            ],
            'prodi' => ['sometimes', 'nullable', 'string', 'max:100'],
            'fakultas' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
