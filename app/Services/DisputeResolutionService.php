<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\TaskStatus;
use App\Models\AuditLog;
use App\Models\Dispute;
use App\Models\Payment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Keputusan admin atas sengketa: dana + status tugas + catatan sengketa
 * diubah dalam SATU transaksi (gagal satu, gagal semua).
 *
 * Pengembalian dana ke pemberi tugas (refund penuh maupun bagian split)
 * dikreditkan ke wallet internalnya, lalu bisa ditarik lewat fitur penarikan.
 */
class DisputeResolutionService
{
    public function __construct(private PaymentService $paymentService) {}

    public function settle(
        Dispute $dispute,
        string $resolution,
        ?int $runnerPercent,
        User $admin,
        ?string $notes = null,
    ): Dispute {
        return DB::transaction(function () use ($dispute, $resolution, $runnerPercent, $admin, $notes) {
            $locked = Dispute::where('id', $dispute->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'resolved') {
                throw new RuntimeException('Sengketa ini sudah diselesaikan.');
            }

            $task = Task::where('id', $locked->task_id)->lockForUpdate()->firstOrFail();
            $isCash = $task->isCash();

            if ($isCash && $resolution === 'split') {
                throw new RuntimeException('Pembagian dana tidak berlaku untuk tugas cash.');
            }

            $payment = $isCash
                ? null
                : $task->payments()
                    ->where('status', PaymentStatus::Held->value)
                    ->latest('id')
                    ->first();

            if (! $isCash && ! $payment) {
                throw new RuntimeException(
                    'Dana pembayaran berstatus ditahan tidak ditemukan. Periksa menu Pembayaran sebelum memutuskan.'
                );
            }

            if ($resolution === 'refund_requester') {
                if ($payment) {
                    // Dikreditkan ke wallet pemberi tugas (lihat PaymentService).
                    $this->paymentService->refundToRequester($payment);
                }
                $task->update([
                    'status' => TaskStatus::Cancelled->value,
                    'cancelled_at' => now(),
                ]);
            } elseif ($resolution === 'release_runner') {
                if ($payment) {
                    $this->paymentService->releaseToRunner($payment);
                }
                $this->closeAsCompleted($task);
            } else { // split
                $this->splitPayment($payment, (int) $runnerPercent, $admin);
                $this->closeAsCompleted($task);
            }

            $locked->update([
                'status' => 'resolved',
                'resolution' => $resolution,
                'split_runner_percent' => $resolution === 'split' ? $runnerPercent : null,
                'resolution_notes' => $notes,
                'resolved_by' => $admin->id,
                'resolved_at' => now(),
            ]);

            AuditLog::record($admin->id, 'dispute.resolved', Dispute::class, $locked->id, [
                'resolution' => $resolution,
                'split_runner_percent' => $runnerPercent,
                'task_id' => $task->id,
            ]);

            return $locked->fresh(['task', 'raisedBy', 'resolvedBy']);
        });
    }

    private function closeAsCompleted(Task $task): void
    {
        $task->update([
            'status' => TaskStatus::Confirmed->value,
            'confirmed_at' => now(),
        ]);

        $task->runner?->increment('completed_tasks_count');
    }

    /**
     * Runner menerima $percent% dari dana, sisanya hak requester. Payment
     * ditandai "released" dengan runner_payout = bagian runner dan
     * refunded_at + refund_credited_at terisi. Bagian runner masuk ke wallet
     * runner, dan selisih (amount - runner_payout) langsung dikreditkan ke
     * wallet requester.
     */
    private function splitPayment(Payment $payment, int $percent, User $admin): void
    {
        if ($percent < 1 || $percent > 99) {
            throw new RuntimeException('Persentase untuk runner harus antara 1 dan 99.');
        }

        $locked = Payment::where('id', $payment->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== PaymentStatus::Held->value) {
            throw new RuntimeException('Pembagian dana hanya bisa dilakukan untuk dana berstatus "held".');
        }

        $runner = $locked->runner;
        if (! $runner) {
            throw new RuntimeException('Pelaksana tugas tidak ditemukan, dana tidak dapat dibagi.');
        }

        $requester = $locked->requester;
        if (! $requester) {
            throw new RuntimeException('Pemilik tugas tidak ditemukan, dana tidak dapat dibagi.');
        }

        $amount = (float) $locked->amount;
        $runnerShare = round($amount * $percent / 100, 2);
        $requesterRefund = round($amount - $runnerShare, 2);

        $locked->update([
            'status' => PaymentStatus::Released->value,
            'runner_payout' => $runnerShare,
            'released_at' => now(),
            'refunded_at' => now(),
            'refund_credited_at' => now(),
        ]);

        $runner->increment('wallet_balance', $runnerShare);
        $requester->increment('wallet_balance', $requesterRefund);

        AuditLog::record($admin->id, 'payment.split', Payment::class, $locked->id, [
            'runner_percent' => $percent,
            'runner_share' => $runnerShare,
            'requester_id' => $requester->id,
            'requester_refund' => $requesterRefund,
            'note' => 'Bagian requester dikreditkan ke wallet internalnya.',
        ]);
    }
}
