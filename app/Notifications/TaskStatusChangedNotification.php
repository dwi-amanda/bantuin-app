<?php

namespace App\Notifications;

use App\Models\Task;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * Dikirim ke pihak yang TIDAK melakukan aksi saat status tugas berubah --
 * misalnya requester diberi tahu saat runner "delivered", atau runner
 * diberi tahu saat requester "confirm".
 */
class TaskStatusChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private Task $task, private string $newStatus) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'task.status_changed',
            'task_id' => $this->task->id,
            'title' => $this->task->title,
            'new_status' => $this->newStatus,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }
}
