<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Review extends Model
{
    use HasFactory;

    protected $fillable = [
        'task_id', 'reviewer_id', 'reviewee_id', 'rating', 'comment',
        'sentiment_mismatch_flag',
    ];

    // Flag ML hanya untuk admin; tidak ditampilkan di profil publik.
    protected $hidden = ['sentiment_mismatch_flag'];

    protected function casts(): array
    {
        return ['sentiment_mismatch_flag' => 'boolean'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function reviewee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewee_id');
    }
}