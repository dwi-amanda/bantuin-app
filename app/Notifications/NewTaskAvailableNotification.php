<?php

namespace App\Notifications;

use App\Models\Task;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * 4.7 & 4.10: notifikasi tugas baru, dikirim lewat dua channel -- 'database'
 * (tersimpan, dilihat via NotificationController) dan 'broadcast' (real-time
 * via Reverb ke channel privat bawaan Laravel App.Models.User.{id}).
 *
 * $priority menandai notifikasi ini dikirim ke runner trust score teratas
 * (FR-15), dipakai frontend untuk tampilan visual "prioritas".
 */
class NewTaskAvailableNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private Task $task,
        private bool $priority = false,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'task.available',
            'task_id' => $this->task->id,
            'title' => $this->task->title,
            'category' => $this->task->category,
            'final_price' => $this->task->final_price,
            'priority' => $this->priority,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }
}
