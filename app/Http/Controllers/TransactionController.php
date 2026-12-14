<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Withdrawal;
use Illuminate\Http\Request;

class TransactionController extends Controller
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $payments = Payment::where(function ($q) use ($userId) {
            $q->where('requester_id', $userId)->orWhere('runner_id', $userId);
        })->with('task:id,title')->latest()->paginate(15, ['*'], 'payments_page');

        $withdrawals = Withdrawal::where('user_id', $userId)
            ->latest()->paginate(15, ['*'], 'withdrawals_page');

        return $this->success([
            'payments' => $payments,
            'withdrawals' => $withdrawals,
        ], 'Riwayat transaksi berhasil diambil.');
    }
}