<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Dispute extends Model
{
    use HasFactory;

    protected $fillable = [
        'task_id', 'raised_by', 'reason', 'counter_statement', 'counter_at',
        'evidence_paths', 'status', 'resolution',
        'split_runner_percent', 'resolution_notes', 'resolved_by', 'resolved_at',
    ];

    protected $appends = ['evidence_urls'];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
            'counter_at' => 'datetime',
            'evidence_paths' => 'array',
            'split_runner_percent' => 'integer',
        ];
    }

    protected function evidenceUrls(): Attribute
    {
        return Attribute::get(function () {
            /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
            $disk = Storage::disk('public');

            return collect($this->evidence_paths ?? [])
                ->map(fn ($path) => $disk->url($path))
                ->values()
                ->all();
        });
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function raisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
