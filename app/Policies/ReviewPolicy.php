<?php

namespace App\Policies;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;

class ReviewPolicy
{
    // PERBAIKAN NYATA: sebelumnya tidak ada cek status tugas sama sekali --
    // tugas yang BELUM selesai pun bisa direview. Sekarang wajib 'confirmed'.
    public function create(User $user, Task $task): bool
    {
        return ($user->id === $task->requester_id || $user->id === $task->runner_id)
            && $task->status === TaskStatus::Confirmed->value;
    }
}