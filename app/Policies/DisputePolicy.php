<?php

namespace App\Policies;

use App\Models\Dispute;
use App\Models\User;

class DisputePolicy
{
    private function isParticipant(User $user, Dispute $dispute): bool
    {
        return $user->id === $dispute->raised_by
            || $user->id === $dispute->task->requester_id
            || $user->id === $dispute->task->runner_id;
    }

    public function view(User $user, Dispute $dispute): bool
    {
        return $user->is_admin || $this->isParticipant($user, $dispute);
    }

    public function addEvidence(User $user, Dispute $dispute): bool
    {
        return $this->isParticipant($user, $dispute) && $dispute->status !== 'resolved';
    }

    public function respond(User $user, Dispute $dispute): bool
    {
        $task = $dispute->task;

        $isTaskParty = $user->id === $task->requester_id || $user->id === $task->runner_id;

        return $dispute->status !== 'resolved'
            && $isTaskParty
            && $user->id !== $dispute->raised_by;
    }

    public function resolve(User $user, Dispute $dispute): bool
    {
        return $user->is_admin; // hanya admin yang boleh memutuskan hasil sengketa
    }
}
