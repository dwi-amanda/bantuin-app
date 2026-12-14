<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReportRequest;
use App\Models\AuditLog;
use App\Models\Report;
use App\Models\Task;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function store(StoreReportRequest $request)
    {
        $data = $request->validated();
        $reporterId = $request->user()->id;

        if ($this->hasPendingDuplicate($reporterId, (int) $data['reported_user_id'], $data['task_id'] ?? null)) {
            return $this->error('Laporanmu sebelumnya untuk hal yang sama masih ditinjau admin.', 422);
        }

        $report = Report::create(['reporter_id' => $reporterId, ...$data]);

        AuditLog::record($reporterId, 'report.created', Report::class, $report->id);

        return $this->success($report, 'Laporan berhasil dikirim.', 201);
    }

    // Admin. Query params: status
    public function index(Request $request)
    {
        $reports = Report::with([
            'reporter:id,name,email',
            'reportedUser:id,name,email,is_suspended',
            'task:id,title,status',
        ])
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest()
            ->paginate(20);

        return $this->success($reports, 'Daftar laporan berhasil diambil.');
    }

    public function resolve(Request $request, Report $report)
    {
        $data = $request->validate([
            'status' => ['required', 'in:reviewed,resolved,dismissed'],
            'admin_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $report->update([...$data, 'handled_by' => $request->user()->id]);

        AuditLog::record($request->user()->id, 'report.' . $data['status'], Report::class, $report->id);

        return $this->success($report->fresh(), 'Laporan berhasil diperbarui.');
    }

    public function reportTask(Request $request, Task $task)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $reporterId = $request->user()->id;
        $reportedUserId = match ($reporterId) {
            $task->requester_id => $task->runner_id,
            $task->runner_id => $task->requester_id,
            default => null,
        };

        if (! $reportedUserId) {
            return $this->error('Anda bukan bagian dari tugas ini, atau tugas belum memiliki pelaksana.', 403);
        }

        if ($this->hasPendingDuplicate($reporterId, $reportedUserId, $task->id)) {
            return $this->error('Laporanmu sebelumnya untuk tugas ini masih ditinjau admin.', 422);
        }

        $report = Report::create([
            'reporter_id' => $reporterId,
            'reported_user_id' => $reportedUserId,
            'task_id' => $task->id,
            'reason' => $data['reason'],
            'description' => $data['description'] ?? null,
        ]);

        AuditLog::record($reporterId, 'report.created', Report::class, $report->id, ['task_id' => $task->id]);

        return $this->success($report, 'Laporan tugas berhasil dikirim.', 201);
    }

    private function hasPendingDuplicate(int $reporterId, int $reportedUserId, ?int $taskId): bool
    {
        return Report::where('reporter_id', $reporterId)
            ->where('reported_user_id', $reportedUserId)
            ->where('task_id', $taskId)
            ->where('status', 'pending')
            ->exists();
    }
}