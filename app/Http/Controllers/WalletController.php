<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Withdrawal;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    public const MIN_WITHDRAWAL = 10000;

    // Saldo + ringkasan pendapatan. Saldo hanya bisa dilihat pemiliknya.
    public function show(Request $request)
    {
        $user = $request->user();

        $pendingWithdrawals = Withdrawal::where('user_id', $user->id)
            ->where('status', 'pending')
            ->sum('amount');

        $totalEarned = Payment::where('runner_id', $user->id)
            ->where('status', 'released')
            ->sum('runner_payout');

        return $this->success([
            'balance' => (float) $user->wallet_balance,
            'pending_withdrawals' => (float) $pendingWithdrawals,
            'total_earned' => (float) $totalEarned,
            'completed_tasks_count' => (int) $user->completed_tasks_count,
            'min_withdrawal' => self::MIN_WITHDRAWAL,
            'commission_percent' => 0,
        ], 'Wallet berhasil diambil.');
    }

    // Riwayat penarikan milik sendiri. Query params: status, page
    public function withdrawals(Request $request)
    {
        $withdrawals = Withdrawal::where('user_id', $request->user()->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest()
            ->paginate(20);

        return $this->success($withdrawals, 'Riwayat penarikan berhasil diambil.');
    }
}