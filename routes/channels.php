<?php

use App\Models\Conversation;
use Illuminate\Support\Facades\Broadcast;

/**
 * Otorisasi siapa yang boleh "listen" ke channel privat lewat Reverb.
 * Next.js akan request endpoint /broadcasting/auth (otomatis disediakan
 * Laravel) dengan token Sanctum sebelum subscribe ke channel manapun.
 */

// Channel per percakapan -- hanya requester & runner tugas itu yang boleh dengar
Broadcast::channel('conversation.{conversationId}', function ($user, $conversationId) {
    $conversation = Conversation::find($conversationId);

    return $conversation && $conversation->isParticipant($user);
});

// Channel pribadi per-user (dipakai otomatis oleh Laravel Notification saat
// via() mengandung 'broadcast') -- bawaan framework, hanya didaftarkan di
// sini supaya eksplisit terlihat ada dan tidak lupa diaktifkan.
Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});
