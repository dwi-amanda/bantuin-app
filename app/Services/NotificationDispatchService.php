<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use App\Notifications\NewTaskAvailableNotification;
use App\Notifications\TaskStatusChangedNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * FR-15: notifikasi tugas baru diprioritaskan ke runner trust_score tertinggi
 * terlebih dahulu, baru ke sisanya. Pengiriman nyata lewat Laravel
 * Notification (channel database + broadcast via Reverb).
 */
class NotificationDispatchService
{
    private const PRIORITY_TIER_SIZE = 5;
    private const DEFAULT_RADIUS_KM = 2.0;

    public function __construct(private GeoService $geoService) {}

    public function dispatchNewTaskAlert(Task $task, float $radiusKm = self::DEFAULT_RADIUS_KM): void
    {
        $candidates = User::query()
            ->where('is_suspended', false)
            ->where('campus_verified', true)
            ->where('id', '!=', $task->requester_id)
            ->get();

        // TODO: begitu ada kolom lokasi runner real-time, filter radius
        // sebaiknya dilakukan di level query (WHERE), bukan menarik semua
        // lalu diranking di memori seperti saat ini.

        $ranked = $this->rankByTrustAndProximity($candidates, $task);

        $priorityTier = $ranked->take(self::PRIORITY_TIER_SIZE);
        $restTier = $ranked->skip(self::PRIORITY_TIER_SIZE);

        if ($priorityTier->isNotEmpty()) {
            Notification::send($priorityTier, new NewTaskAvailableNotification($task, priority: true));
        }

        if ($restTier->isNotEmpty()) {
            Notification::send($restTier, new NewTaskAvailableNotification($task, priority: false));
        }
    }

    // Dipanggil dari TaskController saat status tugas berubah, untuk memberi
    // tahu pihak yang TIDAK melakukan aksi tersebut.
    public function dispatchStatusChange(Task $task, User $recipient, string $newStatus): void
    {
        $recipient->notify(new TaskStatusChangedNotification($task, $newStatus));
    }

    private function rankByTrustAndProximity(Collection $candidates, Task $task): Collection
    {
        return $candidates->sortByDesc(fn (User $u) => $u->trust_score)->values();
    }
}
