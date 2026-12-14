<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Task;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PaymentController extends Controller
{
    public function __construct(private PaymentService $paymentService) {}

    public function initiate(Request $request, Task $task)
    {
        if ($request->user()->id !== $task->requester_id) {
            return $this->error('Hanya requester yang dapat membayar tugas ini.', 403);
        }

        try {
            $result = $this->paymentService->initiatePayment($task);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($result, 'Pembayaran berhasil diinisiasi.', 201);
    }

    // Dipanggil langsung oleh server Midtrans. Signature diverifikasi di service.
    public function webhook(Request $request)
    {
        try {
            $this->paymentService->handleMidtransWebhook($request->all());
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 403);
        }

        return $this->success(null, 'Webhook diterima.');
    }

    public function release(Payment $payment)
    {
        try {
            $this->paymentService->releaseToRunner($payment);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($payment->fresh(), 'Dana berhasil diteruskan ke runner.');
    }

    public function refund(Payment $payment)
    {
        try {
            $this->paymentService->refundToRequester($payment);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($payment->fresh(), 'Dana berhasil dikembalikan ke requester.');
    }

    // Cek saldo + potong saldo dalam satu transaksi dengan row lock,
    // agar dua permintaan bersamaan tidak bisa menarik saldo yang sama.
    public function requestWithdrawal(Request $request)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:' . WalletController::MIN_WITHDRAWAL],
            'destination_type' => ['required', 'in:bank,ewallet'],
            'destination_account' => ['required', 'string', 'max:100'],
        ]);

        try {
            $withdrawal = DB::transaction(function () use ($request, $data) {
                $user = User::where('id', $request->user()->id)->lockForUpdate()->firstOrFail();

                if ((float) $data['amount'] > (float) $user->wallet_balance) {
                    throw new RuntimeException('Saldo tidak mencukupi.');
                }

                $withdrawal = Withdrawal::create([
                    'user_id' => $user->id,
                    'amount' => $data['amount'],
                    'destination_type' => $data['destination_type'],
                    'destination_account' => $data['destination_account'],
                ]);

                $user->decrement('wallet_balance', $data['amount']);

                AuditLog::record($user->id, 'withdrawal.requested', Withdrawal::class, $withdrawal->id, [
                    'amount' => $data['amount'],
                ]);

                return $withdrawal;
            });
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($withdrawal, 'Permintaan penarikan saldo berhasil diajukan.', 201);
    }
}