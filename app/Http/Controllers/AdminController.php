<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Dispute;
use App\Models\Payment;
use App\Models\Report;
use App\Models\Task;
use App\Models\User;
use App\Models\Withdrawal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    public function dashboard()
    {
        return $this->success([
            'total_users' => User::count(),
            'suspended_users' => User::where('is_suspended', true)->count(),
            'total_tasks' => Task::count(),
            'active_tasks' => Task::whereIn('status', ['pending', 'claimed', 'in_progress'])->count(),
            'completed_tasks' => Task::where('status', 'confirmed')->count(),
            'disputed_tasks' => Task::where('status', 'disputed')->count(),
            'open_disputes' => Dispute::where('status', '!=', 'resolved')->count(),
            'pending_reports' => Report::where('status', 'pending')->count(),
            'total_gmv_held' => Payment::where('status', 'held')->sum('amount'),
            'pending_withdrawals' => Withdrawal::where('status', 'pending')->count(),
            'pending_withdrawals_amount' => Withdrawal::where('status', 'pending')->sum('amount'),
        ], 'Ringkasan dashboard berhasil diambil.');
    }

    public function suspendUser(Request $request, User $user)
    {
        if ($user->is_admin || $user->id === $request->user()->id) {
            return $this->error('Akun admin tidak dapat dibekukan.', 422);
        }

        $user->update(['is_suspended' => true]);
        // Sesi aktif langsung berakhir; login ulang akan ditolak.
        $user->tokens()->delete();

        AuditLog::record($request->user()->id, 'user.suspended', User::class, $user->id);

        return $this->success($user, 'Akun berhasil dibekukan.');
    }

    public function unsuspendUser(Request $request, User $user)
    {
        $user->update(['is_suspended' => false]);
        AuditLog::record($request->user()->id, 'user.unsuspended', User::class, $user->id);

        return $this->success($user, 'Akun berhasil diaktifkan kembali.');
    }

    // Query params: q, verified, suspended
    public function listUsers(Request $request)
    {
        $users = User::query()
            ->when($request->query('q'), function ($q, $keyword) {
                $q->where(function ($sub) use ($keyword) {
                    $sub->where('name', 'like', "%{$keyword}%")
                        ->orWhere('email', 'like', "%{$keyword}%")
                        ->orWhere('nim', 'like', "%{$keyword}%");
                });
            })
            ->when($request->filled('verified'), fn ($q) => $q->where('campus_verified', $request->boolean('verified')))
            ->when($request->filled('suspended'), fn ($q) => $q->where('is_suspended', $request->boolean('suspended')))
            ->latest()
            ->paginate(20)
            ->through(fn (User $user) => $user->makeVisible('wallet_balance'));

        return $this->success($users, 'Daftar pengguna berhasil diambil.');
    }

    public function showUser(User $user)
    {
        $user->loadCount(['tasksRequested', 'tasksRun', 'receivedReviews'])
            ->makeVisible('wallet_balance');

        return $this->success($user, 'Detail pengguna berhasil diambil.');
    }

    // Query params: status, category, q
    public function listTasks(Request $request)
    {
        $tasks = Task::query()
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('category'), fn ($q, $category) => $q->where('category', $category))
            ->when($request->query('q'), fn ($q, $keyword) => $q->where('title', 'like', "%{$keyword}%"))
            ->with(['requester:id,name,email', 'runner:id,name,email', 'payment'])
            ->latest()
            ->paginate(20);

        return $this->success($tasks, 'Daftar tugas berhasil diambil.');
    }

    public function listPayments(Request $request)
    {
        $payments = Payment::query()
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with(['task:id,title', 'requester:id,name', 'runner:id,name'])
            ->latest()
            ->paginate(20);

        return $this->success($payments, 'Daftar pembayaran berhasil diambil.');
    }

    // BARU: admin harus bisa menemukan sengketa yang menunggu keputusan.
    // Query params: status (open|resolved)
    public function listDisputes(Request $request)
    {
        $disputes = Dispute::query()
            ->when($request->query('status'), function ($q, $status) {
                $status === 'open'
                    ? $q->where('status', '!=', 'resolved')
                    : $q->where('status', $status);
            })
            ->with([
                'task:id,title,status,final_price,payment_method,requester_id,runner_id',
                'task.requester:id,name',
                'task.runner:id,name',
                'task.payment',
                'raisedBy:id,name',
                'resolvedBy:id,name',
            ])
            ->latest()
            ->paginate(20);

        return $this->success($disputes, 'Daftar sengketa berhasil diambil.');
    }

    // Status penarikan: pending | processed | rejected
    public function listWithdrawals(Request $request)
    {
        $withdrawals = Withdrawal::query()
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with('user:id,name,email')
            ->latest()
            ->paginate(20);

        return $this->success($withdrawals, 'Daftar permintaan penarikan berhasil diambil.');
    }

    // Saldo SUDAH dipotong saat pengajuan; bila ditolak, saldo dikembalikan di sini.
    public function processWithdrawal(Request $request, Withdrawal $withdrawal)
    {
        $data = $request->validate([
            'action' => ['required', 'in:approve,reject'],
            'admin_notes' => ['nullable', 'string', 'max:500'],
        ]);

        if ($withdrawal->status !== 'pending') {
            return $this->error('Permintaan ini sudah diproses sebelumnya.', 422);
        }

        DB::transaction(function () use ($withdrawal, $data, $request) {
            if ($data['action'] === 'approve') {
                $withdrawal->update(['status' => 'processed', 'processed_at' => now()]);

                AuditLog::record($request->user()->id, 'withdrawal.approved', Withdrawal::class, $withdrawal->id);
            } else {
                $withdrawal->update(['status' => 'rejected', 'processed_at' => now()]);
                $withdrawal->user->increment('wallet_balance', $withdrawal->amount);

                AuditLog::record($request->user()->id, 'withdrawal.rejected', Withdrawal::class, $withdrawal->id, [
                    'admin_notes' => $data['admin_notes'] ?? null,
                ]);
            }
        });

        return $this->success($withdrawal->fresh(), 'Permintaan penarikan berhasil diproses.');
    }

    // Query params: action, subject_type
    public function listAuditLogs(Request $request)
    {
        $logs = AuditLog::query()
            ->when($request->query('action'), fn ($q, $action) => $q->where('action', 'like', "%{$action}%"))
            ->when($request->query('subject_type'), fn ($q, $type) => $q->where('subject_type', $type))
            ->with('actor:id,name')
            ->latest()
            ->paginate(30);

        return $this->success($logs, 'Audit log berhasil diambil.');
    }
}