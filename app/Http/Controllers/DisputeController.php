<?php

namespace App\Http\Controllers;

use App\Enums\TaskStatus;
use App\Models\AuditLog;
use App\Models\Dispute;
use App\Models\Task;
use App\Services\DisputeResolutionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DisputeController extends Controller
{
    private const EVIDENCE_RULES = ['file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'];
    private const MAX_EVIDENCE_TOTAL = 10;

    public function __construct(private DisputeResolutionService $resolutionService) {}

    public function store(Request $request, Task $task)
    {
        $user = $request->user();

        if (! in_array($user->id, [$task->requester_id, $task->runner_id], true)) {
            return $this->error('Hanya requester atau pelaksana tugas ini yang dapat mengajukan sengketa.', 403);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'evidence' => ['sometimes', 'array', 'max:3'],
            'evidence.*' => self::EVIDENCE_RULES,
        ]);

        try {
            $dispute = DB::transaction(function () use ($task, $user, $data) {
                $locked = Task::where('id', $task->id)->lockForUpdate()->firstOrFail();

                $eligible = in_array($locked->status, [
                    TaskStatus::Claimed->value,
                    TaskStatus::InProgress->value,
                    TaskStatus::Delivered->value,
                ], true) && $locked->hasSecuredPayment();

                if (! $eligible) {
                    throw new RuntimeException(
                        'Sengketa hanya bisa diajukan untuk tugas yang sedang berjalan dan pembayarannya sudah aman.'
                    );
                }

                if ($locked->dispute()->exists()) {
                    throw new RuntimeException('Tugas ini sudah memiliki sengketa.');
                }

                $dispute = Dispute::create([
                    'task_id' => $locked->id,
                    'raised_by' => $user->id,
                    'reason' => $data['reason'],
                    'evidence_paths' => [],
                ]);

                $locked->update(['status' => TaskStatus::Disputed->value]);

                AuditLog::record($user->id, 'dispute.created', Dispute::class, $dispute->id, [
                    'task_id' => $locked->id,
                ]);

                return $dispute;
            });
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        if ($request->hasFile('evidence')) {
            $paths = [];
            foreach ($request->file('evidence') as $file) {
                $paths[] = $file->store('dispute-evidence', 'public');
            }
            $dispute->update(['evidence_paths' => $paths]);
        }

        return $this->success($dispute->fresh(), 'Sengketa berhasil diajukan.', 201);
    }

    public function myDisputes(Request $request)
    {
        $userId = $request->user()->id;

        $disputes = Dispute::where(function ($q) use ($userId) {
            $q->where('raised_by', $userId)
                ->orWhereHas('task', function ($sub) use ($userId) {
                    $sub->where('requester_id', $userId)->orWhere('runner_id', $userId);
                });
        })
            ->with('task:id,title,status,requester_id,runner_id')
            ->latest()
            ->paginate(20);

        return $this->success($disputes, 'Daftar sengketa saya berhasil diambil.');
    }

    public function show(Request $request, Dispute $dispute)
    {
        $this->authorize('view', $dispute);

        return $this->success(
            $dispute->load([
                'task:id,title,status,final_price,payment_method,requester_id,runner_id',
                'task.requester:id,name',
                'task.runner:id,name',
                'raisedBy:id,name',
                'resolvedBy:id,name',
            ]),
            'Detail sengketa berhasil diambil.'
        );
    }

    public function addEvidence(Request $request, Dispute $dispute)
    {
        $this->authorize('addEvidence', $dispute);

        $data = $request->validate([
            'evidence' => ['required', 'array', 'max:3'],
            'evidence.*' => self::EVIDENCE_RULES,
        ]);

        $existing = $dispute->evidence_paths ?? [];

        if (count($existing) + count($data['evidence']) > self::MAX_EVIDENCE_TOTAL) {
            return $this->error('Total bukti maksimal ' . self::MAX_EVIDENCE_TOTAL . ' berkas.', 422);
        }

        $newPaths = [];
        foreach ($request->file('evidence') as $file) {
            $newPaths[] = $file->store('dispute-evidence', 'public');
        }

        $dispute->update(['evidence_paths' => array_merge($existing, $newPaths)]);

        AuditLog::record($request->user()->id, 'dispute.evidence_added', Dispute::class, $dispute->id, [
            'count' => count($newPaths),
        ]);

        return $this->success($dispute->fresh(), 'Bukti berhasil ditambahkan.');
    }

    public function respond(Request $request, Dispute $dispute)
    {
        $this->authorize('respond', $dispute);

        $data = $request->validate([
            'statement' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $isUpdate = filled($dispute->counter_statement);

        $dispute->update([
            'counter_statement' => $data['statement'],
            'counter_at' => now(),
        ]);

        AuditLog::record(
            $request->user()->id,
            $isUpdate ? 'dispute.response_updated' : 'dispute.responded',
            Dispute::class,
            $dispute->id,
            ['task_id' => $dispute->task_id],
        );

        return $this->success($dispute->fresh(), 'Tanggapanmu berhasil disimpan.');
    }

    public function resolve(Request $request, Dispute $dispute)
    {
        $this->authorize('resolve', $dispute);

        $data = $request->validate([
            'resolution' => ['required', 'in:refund_requester,release_runner,split'],
            'split_runner_percent' => ['required_if:resolution,split', 'nullable', 'integer', 'between:1,99'],
            'resolution_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $resolved = $this->resolutionService->settle(
                $dispute,
                $data['resolution'],
                $data['split_runner_percent'] ?? null,
                $request->user(),
                $data['resolution_notes'] ?? null,
            );
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($resolved, 'Sengketa berhasil diselesaikan.');
    }
}
