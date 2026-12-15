<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'task_id', 'requester_id', 'runner_id', 'amount', 'platform_fee',
        'runner_payout', 'status', 'midtrans_order_id', 'midtrans_transaction_id',
        'midtrans_raw_response', 'paid_at', 'released_at', 'refunded_at',
        'refund_credited_at',
    ];

    protected $hidden = ['midtrans_raw_response'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'platform_fee' => 'decimal:2',
            'runner_payout' => 'decimal:2',
            'midtrans_raw_response' => 'array',
            'paid_at' => 'datetime',
            'released_at' => 'datetime',
            'refunded_at' => 'datetime',
            'refund_credited_at' => 'datetime',
        ];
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
}
