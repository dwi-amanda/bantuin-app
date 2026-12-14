<?php

namespace App\Enums;

enum TaskStatus: string
{
    case Pending = 'pending';
    case Claimed = 'claimed';
    case InProgress = 'in_progress';
    case Delivered = 'delivered';
    case Confirmed = 'confirmed';
    case Disputed = 'disputed';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}
