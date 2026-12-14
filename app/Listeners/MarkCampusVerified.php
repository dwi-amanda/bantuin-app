<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Verified;

class MarkCampusVerified
{
    public function handle(Verified $event): void
    {
        $event->user->forceFill(['campus_verified' => true])->save();
    }
}
