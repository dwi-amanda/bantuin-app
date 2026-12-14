<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Models\AuditLog;
use App\Models\Task;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * FR-17: tugas yang tidak diklaim dalam batas waktu tertentu otomatis
 * di-expire. Dijadwalkan lewat Laravel Scheduler (lihat routes/console.php).
 */
class ExpireUnclaimedTasksJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private int $thresholdMinutes = 60) {}

    public function handle(): void
    {
        $expiredTasks = Task::query()
            ->where('status', TaskStatus::Pending->value)
            // Hitung dari kapan tugas terakhir "tersedia": dibuat atau klaimnya dilepas.
            ->whereRaw('COALESCE(last_released_at, created_at) <= ?', [now()->subMinutes($this->thresholdMinutes)])
            ->get();

        foreach ($expiredTasks as $task) {
            $task->update(['status' => TaskStatus::Expired->value]);
            AuditLog::record(null, 'task.expired', Task::class, $task->id);
        }
    }
}