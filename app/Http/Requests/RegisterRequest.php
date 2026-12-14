<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // FR-01: wajib pakai email kampus UNESA -- mahasiswa (@mhs.unesa.ac.id)
            // atau civitas/staf (@unesa.ac.id). Dua domain ini sengaja dipisah eksplisit
            // (bukan wildcard *.unesa.ac.id) supaya subdomain lain milik UNESA yang
            // bukan untuk mahasiswa tidak ikut lolos validasi.
            'email' => [
                'required', 'email', 'unique:users,email',
                'regex:/^[\w.+-]+@(mhs\.unesa\.ac\.id|unesa\.ac\.id)$/i',
            ],
            'password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()],
            'phone' => ['required', 'string', 'max:20'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.regex' => 'Gunakan email kampus UNESA (@mhs.unesa.ac.id untuk mahasiswa, atau @unesa.ac.id) untuk mendaftar.',
        ];
    }
}
