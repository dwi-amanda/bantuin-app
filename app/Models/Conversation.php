<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Conversation extends Model
{
    // Status tugas yang menutup chat (tidak bisa kirim pesan lagi).
    public const CLOSED_TASK_STATUSES = ['confirmed', 'cancelled', 'expired'];

    protected $fillable = ['task_id', 'requester_id', 'runner_id', 'last_message_at'];

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function runner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'runner_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(Message::class)->latestOfMany();
    }

    public function isParticipant(User $user): bool
    {
        return $user->id === $this->requester_id || $user->id === $this->runner_id;
    }

    public function otherParticipant(User $user): User
    {
        return $user->id === $this->requester_id ? $this->runner : $this->requester;
    }

    public function isClosed(): bool
    {
        return in_array($this->task?->status, self::CLOSED_TASK_STATUSES, true);
    }
}