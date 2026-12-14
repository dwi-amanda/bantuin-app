<?php

namespace App\Http\Controllers;

use App\Events\MessageSent;
use App\Http\Requests\SendMessageRequest;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MessageController extends Controller
{
    // 4.3: kirim pesan (teks dan/atau lampiran) + broadcast real-time
    public function store(SendMessageRequest $request, Conversation $conversation)
    {
        $this->authorize('sendMessage', $conversation);

        $conversation->loadMissing('task:id,title,status');

        if ($conversation->isClosed()) {
            return $this->error('Chat sudah ditutup karena tugas telah berakhir.', 409);
        }

        $data = [
            'conversation_id' => $conversation->id,
            'sender_id' => $request->user()->id,
            'body' => $request->validated('body'),
        ];

        if ($file = $request->file('attachment')) {
            $data['attachment_path'] = $file->store("chat-attachments/{$conversation->id}", 'local');
            $data['attachment_name'] = Str::limit($file->getClientOriginalName(), 150, '');
            $data['attachment_mime'] = $file->getMimeType() ?: $file->getClientMimeType();
            $data['attachment_size'] = $file->getSize();
        }

        $message = Message::create($data);

        $conversation->update(['last_message_at' => now()]);

        broadcast(new MessageSent($message))->toOthers();

        return $this->success(
            $message->load('sender:id,name,avatar_path'),
            'Pesan berhasil dikirim.',
            201
        );
    }

    // Unduh/tampilkan lampiran: hanya peserta percakapan (dan admin).
    public function attachment(Request $request, Message $message)
    {
        $this->authorize('view', $message->conversation);

        $disk = Storage::disk('local');

        if (! $message->attachment_path || ! $disk->exists($message->attachment_path)) {
            return $this->error('Lampiran tidak ditemukan.', 404);
        }

        return response()->streamDownload(function () use ($disk, $message) {
            $stream = $disk->readStream($message->attachment_path);
            fpassthru($stream);
            fclose($stream);
        },
            $message->attachment_name ?: 'lampiran',
            [
                'Content-Type' => $message->attachment_mime ?: 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }
}