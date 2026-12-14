<?php

namespace App\Http\Controllers;

use App\Models\Review;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Request;

class UserProfileController extends Controller
{
    // Profil publik: tanpa email, HP, NIM, saldo.
    public function show(Request $request, User $user)
    {
        if ($user->is_suspended && ! $request->user()->is_admin) {
            return $this->error('Pengguna tidak ditemukan.', 404);
        }

        $reviewStats = Review::where('reviewee_id', $user->id)
            ->selectRaw('COUNT(*) as total, AVG(rating) as average')
            ->first();

        $openTasks = Task::where('requester_id', $user->id)
            ->where('status', 'pending')
            ->latest()
            ->limit(10)
            ->get(['id', 'title', 'category', 'campus', 'final_price', 'payment_method', 'pickup_label', 'status', 'created_at']);

        return $this->success([
            'id' => $user->id,
            'name' => $user->name,
            'avatar_url' => $user->avatar_url,
            'prodi' => $user->prodi,
            'fakultas' => $user->fakultas,
            'campus_verified' => (bool) $user->campus_verified,
            'trust_score' => $user->trust_score,
            'completed_tasks_count' => (int) $user->completed_tasks_count,
            'tasks_created_count' => Task::where('requester_id', $user->id)
                ->whereNotIn('status', ['cancelled'])
                ->count(),
            'review_count' => (int) ($reviewStats->total ?? 0),
            'average_rating' => $reviewStats?->average !== null
                ? round((float) $reviewStats->average, 1)
                : null,
            'member_since' => $user->created_at,
            'open_tasks' => $openTasks,
        ], 'Profil pengguna berhasil diambil.');
    }
}