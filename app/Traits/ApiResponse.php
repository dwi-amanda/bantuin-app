<?php

namespace App\Traits;

/**
 * Format response diseragamkan untuk seluruh API: { status, message, data }.
 * Dipakai oleh semua controller (lewat base Controller) supaya konsumen
 * Next.js tidak perlu menangani bentuk respons yang berbeda-beda per endpoint.
 */
trait ApiResponse
{
    protected function success(mixed $data = [], string $message = 'Berhasil.', int $code = 200)
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    protected function error(string $message = 'Terjadi kesalahan.', int $code = 400, mixed $errors = null)
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
            'data' => $errors !== null ? ['errors' => $errors] : null,
        ], $code);
    }
}
