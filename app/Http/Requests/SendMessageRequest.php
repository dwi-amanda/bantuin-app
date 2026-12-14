<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Otorisasi peserta percakapan dicek di controller.
        return true;
    }

    public function rules(): array
    {
        return [
            'body' => ['nullable', 'string', 'max:2000', 'required_without:attachment'],
            'attachment' => [
                'nullable',
                'file',
                'max:10240', // 10 MB
                'mimes:jpg,jpeg,png,webp,pdf,doc,docx,xls,xlsx,ppt,pptx,txt',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'body.required_without' => 'Tulis pesan atau lampirkan file.',
            'attachment.max' => 'Ukuran lampiran maksimal 10 MB.',
            'attachment.mimes' => 'Jenis file tidak didukung. Gunakan gambar, PDF, Word, Excel, PowerPoint, atau TXT.',
        ];
    }
}