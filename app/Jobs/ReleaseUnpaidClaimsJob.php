<?php

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use App\Services\NotificationDispatchService;
use App\Services\TaskClaimService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Tugas Midtrans yang sudah diambil pelaksana tetapi belum dibayar requester
 * dalam batas waktu otomatis dilepas dan kembali ke daftar tugas, supaya
 * pelaksana tidak menunggu tanpa kepastian.
 */
class ReleaseUnpaidClaimsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(TaskClaimService $claimService, NotificationDispatchService $notifier): void
    {
        $timeout = (int) config('bantuin.unpaid_claim_timeout_minutes', 30);

        Task::query()
            ->where('status', TaskStatus::Claimed->value)
            ->where('payment_method', Task::PAYMENT_MIDTRANS)
            // COALESCE: baris lama yang claimed_at-nya tidak pernah tersimpan
            ->whereRaw('COALESCE(claimed_at, updated_at) <= ?', [now()->subMinutes($timeout)])
            ->whereDoesntHave('payments', fn ($q) => $q->where('status', PaymentStatus::Held->value))
            ->get()
            ->each(function (Task $task) use ($claimService, $notifier) {
                $previousRunnerId = $task->runner_id;

                try {
                    $released = $claimService->releaseClaim($task, null);
                } catch (\Throwable $e) {
                    Log::warning('Gagal melepas klaim belum dibayar.', [
                        'task_id' => $task->id,
                        'error' => $e->getMessage(),
                    ]);
                    return;
                }

                foreach ([$released->requester_id, $previousRunnerId] as $userId) {
                    if ($userId && ($user = User::find($userId))) {
                        $notifier->dispatchStatusChange($released, $user, 'claim_expired_unpaid');
                    }
                }
            });
    }
}