<?php

namespace App\Events;

use App\Models\Message;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * 4.3: broadcast real-time lewat Laravel Reverb.
 * Dikirim ke channel percakapan DAN channel privat penerima
 * (App.Models.User.{id}) agar badge/toast pesan baru muncul di halaman mana pun.
 */
class MessageSent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Message $message) {}

    public function broadcastOn(): array
    {
        $conversation = $this->message->conversation;

        $recipientId = (int) $conversation->requester_id === (int) $this->message->sender_id
            ? $conversation->runner_id
            : $conversation->requester_id;

        return [
            new PrivateChannel('conversation.' . $conversation->id),
            new PrivateChannel('App.Models.User.' . $recipientId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    public function broadcastWith(): array
    {
        $sender = $this->message->sender;

        return [
            'id' => $this->message->id,
            'conversation_id' => $this->message->conversation_id,
            'sender_id' => $this->message->sender_id,
            'body' => $this->message->body,
            'attachment' => $this->message->attachment,
            'read_at' => null,
            'created_at' => $this->message->created_at->toIso8601String(),
            'sender' => $sender ? [
                'id' => $sender->id,
                'name' => $sender->name,
                'avatar_url' => $sender->avatar_url,
            ] : null,
        ];
    }
}