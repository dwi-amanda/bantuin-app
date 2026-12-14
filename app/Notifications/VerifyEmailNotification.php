<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;

class VerifyEmailNotification extends VerifyEmail
{
    public function toMail($notifiable): MailMessage
    {
        $url = $this->verificationUrl($notifiable);

        return (new MailMessage)
            ->subject('Verifikasi Email Kampus Kamu')
            ->line('Klik tombol di bawah untuk memverifikasi email kampusmu.')
            ->action('Verifikasi Email', $url)
            ->line('Link ini berlaku 60 menit.');
    }
}