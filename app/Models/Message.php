<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    protected $fillable = [
        'conversation_id', 'sender_id', 'body',
        'attachment_path', 'attachment_name', 'attachment_mime', 'attachment_size',
    ];

    // Path internal tidak boleh bocor ke klien; klien memakai `attachment`.
    protected $hidden = ['attachment_path', 'attachment_name', 'attachment_mime', 'attachment_size'];

    protected $appends = ['attachment'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public function getAttachmentAttribute(): ?array
    {
        if (! $this->attachment_path) {
            return null;
        }

        return [
            'name' => $this->attachment_name,
            'mime' => $this->attachment_mime,
            'size' => $this->attachment_size,
            'is_image' => str_starts_with((string) $this->attachment_mime, 'image/'),
            // Relatif terhadap /api/v1; diunduh FE lewat axios (butuh token).
            'download_path' => "/messages/{$this->id}/attachment",
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}