<?php
namespace App\Policies;
use App\Models\Payment;
use App\Models\User;

class PaymentPolicy
{
    public function view(User $user, Payment $payment): bool
    {
        return $user->id === $payment->requester_id || $user->id === $payment->runner_id || $user->is_admin;
    }
}