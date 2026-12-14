<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    // 4.8: daftar notifikasi milik user yang login
    public function index(Request $request)
    {
        $notifications = $request->user()
            ->notifications()
            ->when($request->boolean('unread_only'), fn ($q) => $q->whereNull('read_at'))
            ->paginate(20);

        return $this->success($notifications, 'Daftar notifikasi berhasil diambil.');
    }

    // 4.9: tandai satu notifikasi sebagai sudah dibaca
    public function markAsRead(Request $request, string $notificationId)
    {
        $notification = $request->user()->notifications()->findOrFail($notificationId);
        $notification->markAsRead();

        return $this->success(null, 'Notifikasi ditandai sudah dibaca.');
    }

    // 4.9: tandai seluruh notifikasi sebagai sudah dibaca sekaligus
    public function markAllAsRead(Request $request)
    {
        $request->user()->unreadNotifications->markAsRead();

        return $this->success(null, 'Seluruh notifikasi ditandai sudah dibaca.');
    }
}
