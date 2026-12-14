<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Task;
use Illuminate\Http\Request;

class ConversationController extends Controller
{
    private const USER_COLUMNS = 'id,name,avatar_path';

    // 4.1: daftar percakapan milik user (sebagai requester ATAU runner)
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $conversations = Conversation::query()
            ->where(fn ($q) => $q->where('requester_id', $userId)->orWhere('runner_id', $userId))
            ->with([
                'task:id,title,status',
                'requester:' . self::USER_COLUMNS,
                'runner:' . self::USER_COLUMNS,
                'latestMessage',
            ])
            ->withCount(['messages as unread_count' => function ($q) use ($userId) {
                $q->whereNull('read_at')->where('sender_id', '!=', $userId);
            }])
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC')
            ->paginate(20)
            ->through(fn (Conversation $c) => $this->present($c));

        return $this->success($conversations, 'Daftar percakapan berhasil diambil.');
    }

    // Percakapan milik satu tugas (dipakai tombol chat di halaman tugas).
    public function forTask(Request $request, Task $task)
    {
        $userId = $request->user()->id;

        $conversation = Conversation::query()
            ->where('task_id', $task->id)
            ->with([
                'task:id,title,status',
                'requester:' . self::USER_COLUMNS,
                'runner:' . self::USER_COLUMNS,
            ])
            ->withCount(['messages as unread_count' => function ($q) use ($userId) {
                $q->whereNull('read_at')->where('sender_id', '!=', $userId);
            }])
            ->first();

        if (! $conversation) {
            return $this->error('Percakapan belum tersedia.', 404);
        }

        $this->authorize('view', $conversation);

        return $this->success($this->present($conversation), 'Percakapan berhasil diambil.');
    }

    // 4.4: riwayat pesan + otomatis tandai terbaca
    public function show(Request $request, Conversation $conversation)
    {
        $this->authorize('view', $conversation);

        $messages = $conversation->messages()
            ->with('sender:' . self::USER_COLUMNS)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // Admin yang hanya melihat tidak boleh menandai pesan peserta sebagai terbaca.
        if ($conversation->isParticipant($request->user())) {
            $conversation->messages()
                ->whereNull('read_at')
                ->where('sender_id', '!=', $request->user()->id)
                ->update(['read_at' => now()]);
        }

        $conversation->load([
            'task:id,title,status',
            'requester:' . self::USER_COLUMNS,
            'runner:' . self::USER_COLUMNS,
        ]);

        return $this->success([
            'conversation' => $this->present($conversation),
            'messages' => $messages,
        ], 'Riwayat percakapan berhasil diambil.');
    }

    private function present(Conversation $conversation): Conversation
    {
        $conversation->setAttribute('is_closed', $conversation->isClosed());

        return $conversation;
    }
}