<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class VerifyEmailNotification extends VerifyEmail
{
    public function via($notifiable): array
    {
        return [];
    }

    public function sendViaBrevo($notifiable): void
    {
        $url = $this->verificationUrl($notifiable);
        $apiKey = config('services.brevo.key');

        if (! is_string($apiKey) || $apiKey === '') {
            throw new RuntimeException('BREVO_API_KEY belum dikonfigurasi.');
        }

        $name = e((string) ($notifiable->name ?? 'Pengguna'));
        $safeUrl = e($url);

        $response = Http::timeout(10)
            ->withHeaders([
                'accept' => 'application/json',
                'api-key' => $apiKey,
                'content-type' => 'application/json',
            ])
            ->post('https://api.brevo.com/v3/smtp/email', [
                'sender' => [
                    'name' => config('mail.from.name', config('app.name', 'Bantuin.')),
                    'email' => config('mail.from.address'),
                ],
                'to' => [
                    [
                        'email' => $notifiable->email,
                        'name' => $notifiable->name ?? $notifiable->email,
                    ],
                ],
                'subject' => 'Verifikasi Email Kampus Kamu',
                'htmlContent' => "<p>Halo {$name},</p>"
                    . "<p>Klik tombol di bawah untuk memverifikasi email kampusmu.</p>"
                    . "<p><a href=\"{$safeUrl}\">Verifikasi Email</a></p>"
                    . "<p>Link ini berlaku 60 menit.</p>",
            ]);

        if ($response->failed()) {
            logger()->error('Brevo verification email failed', [
                'user_id' => $notifiable->id ?? null,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw new RuntimeException('Gagal mengirim email verifikasi melalui Brevo API.');
        }
    }
}
