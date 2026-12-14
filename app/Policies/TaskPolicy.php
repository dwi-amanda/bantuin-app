<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;

/**
 * NFR-04: RBAC pada level resource -- requester, runner, dan admin
 * punya hak akses berbeda terhadap satu tugas yang sama.
 */
class TaskPolicy
{
    // Tugas yang masih tersedia (pending) boleh dilihat semua user login
    // supaya calon runner bisa membuka detail sebelum mengambilnya.
    public function view(User $user, Task $task): bool
    {
        return $task->isPending()
            || $user->id === $task->requester_id
            || $user->id === $task->runner_id
            || $user->is_admin;
    }

    public function cancel(User $user, Task $task): bool
    {
        return $user->id === $task->requester_id && $task->isPending();
    }

    public function updateStatus(User $user, Task $task): bool
    {
        return $user->id === $task->runner_id || $user->is_admin;
    }

    // Status "masih pending?" sengaja diperiksa di TaskClaimService (atomik,
    // dengan lock) agar yang kalah balapan mendapat 409, bukan 403.
    public function claim(User $user, Task $task): bool
    {
        return $user->id !== $task->requester_id
            && $user->isEligibleToClaimTasks();
    }

    public function unclaim(User $user, Task $task): bool
    {
        return $user->id === $task->runner_id;
    }
}