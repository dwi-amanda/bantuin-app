<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReviewRequest;
use App\Models\Review;
use App\Models\Task;
use App\Models\User;
use App\Services\MLClientService;
use App\Services\TrustScoreService;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function __construct(
        private MLClientService $mlClient,
        private TrustScoreService $trustScoreService,
    ) {}

    public function store(StoreReviewRequest $request, Task $task)
    {
        $this->authorize('create', [Review::class, $task]);

        $reviewerId = $request->user()->id;
        $revieweeId = match ($reviewerId) {
            $task->requester_id => $task->runner_id,
            $task->runner_id => $task->requester_id,
            default => null,
        };

        if ($revieweeId === null) {
            return $this->error('Pihak yang akan diulas tidak ditemukan untuk tugas ini.', 422);
        }

        // Ada unique(task_id, reviewer_id) di database: tanpa pengecekan ini,
        // ulasan kedua akan berakhir sebagai error 500.
        $alreadyReviewed = Review::where('task_id', $task->id)
            ->where('reviewer_id', $reviewerId)
            ->exists();

        if ($alreadyReviewed) {
            return $this->error('Kamu sudah memberi ulasan untuk tugas ini.', 422);
        }

        $data = $request->validated();

        $mismatch = false;
        if (! empty($data['comment'])) {
            $mismatch = $this->mlClient->checkSentimentMismatch($data['rating'], $data['comment']) ?? false;
        }

        $review = Review::create([
            'task_id' => $task->id,
            'reviewer_id' => $reviewerId,
            'reviewee_id' => $revieweeId,
            'rating' => $data['rating'],
            'comment' => $data['comment'] ?? null,
            'sentiment_mismatch_flag' => $mismatch,
        ]);

        // Ulasan sudah tersimpan; kegagalan hitung ulang skor tidak boleh
        // membuat pengguna melihat error (skor dihitung ulang di job lain).
        try {
            $this->trustScoreService->recalculate($review->reviewee);
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->success($review, 'Ulasan berhasil dikirim.', 201);
    }

    // 6.3 Review History -- riwayat ulasan akun sendiri (given/received)
    public function myReviews(Request $request)
    {
        $type = $request->query('type', 'received'); // received | given
        $relation = $type === 'given' ? 'givenReviews' : 'receivedReviews';

        $reviews = $request->user()->{$relation}()
            ->with(['task:id,title', 'reviewer:id,name,avatar_path', 'reviewee:id,name,avatar_path'])
            ->latest()
            ->paginate(20);

        return $this->success($reviews, 'Riwayat ulasan saya berhasil diambil.');
    }

    // 6.3: ulasan yang DITERIMA user lain (untuk menilai rekam jejak sebelum berinteraksi)
    public function userReviews(Request $request, User $user)
    {
        $reviews = $user->receivedReviews()
            ->with(['task:id,title', 'reviewer:id,name,avatar_path'])
            ->latest()
            ->paginate(20);

        return $this->success($reviews, 'Riwayat ulasan pengguna berhasil diambil.');
    }
}