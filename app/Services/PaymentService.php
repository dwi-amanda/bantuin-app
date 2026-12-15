<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\TaskStatus;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * FR-19 s/d FR-23: escrow payment, terintegrasi dengan Midtrans Snap API.
 * Tidak ada komisi platform: 100% dana diteruskan ke runner.
 *
 * KEAMANAN KRITIS: verifikasi signature_key WAJIB sebelum memproses payload
 * webhook apa pun (lihat verifyWebhookSignature()).
 */
class PaymentService
{
    public function initiatePayment(Task $task): array
    {
        if ($task->payment_method !== Task::PAYMENT_MIDTRANS) {
            throw new RuntimeException('Tugas ini memakai pembayaran cash, tidak perlu membayar lewat aplikasi.');
        }

        if ($task->status !== TaskStatus::Claimed->value || ! $task->runner_id) {
            throw new RuntimeException('Pembayaran hanya bisa dilakukan setelah tugas diambil oleh pelaksana.');
        }

        $alreadyPaid = $task->payments()
            ->whereIn('status', [PaymentStatus::Held->value, PaymentStatus::Released->value])
            ->exists();

        if ($alreadyPaid) {
            throw new RuntimeException('Tugas ini sudah memiliki pembayaran aktif.');
        }

        // Pastikan hanya SATU percobaan bayar yang bisa berhasil pada satu waktu.
        $this->cancelPendingPayments($task);

        $amount = (float) $task->final_price;
        $orderId = 'TRX-' . $task->id . '-' . Str::upper(Str::random(8));

        $payment = Payment::create([
            'task_id' => $task->id,
            'requester_id' => $task->requester_id,
            'runner_id' => $task->runner_id,
            'amount' => $amount,
            'platform_fee' => 0,          // tanpa komisi
            'runner_payout' => $amount,   // 100% untuk runner
            'status' => PaymentStatus::Pending->value,
            'midtrans_order_id' => $orderId,
        ]);

        $snapResponse = $this->createSnapTransaction($payment, $task);
        $payment->update(['midtrans_raw_response' => $snapResponse]);

        return [
            'payment' => $payment->fresh(),
            'snap_token' => $snapResponse['token'] ?? null,
            'redirect_url' => $snapResponse['redirect_url'] ?? null,
        ];
    }

    /**
     * Membatalkan percobaan bayar yang masih pending (di Midtrans dan lokal),
     * supaya tidak ada pembayaran "nyasar" setelah klaim dilepas.
     */
    public function cancelPendingPayments(Task $task): void
    {
        $pending = $task->payments()->where('status', PaymentStatus::Pending->value)->get();

        foreach ($pending as $payment) {
            $this->cancelAtMidtrans($payment);
            $payment->update(['status' => PaymentStatus::Failed->value]);
            AuditLog::record(null, 'payment.cancelled', Payment::class, $payment->id);
        }
    }

    private function cancelAtMidtrans(Payment $payment): void
    {
        try {
            $response = Http::withBasicAuth(config('services.midtrans.server_key'), '')
                ->acceptJson()
                ->timeout(8)
                ->post($this->coreBaseUrl() . "/v2/{$payment->midtrans_order_id}/cancel");

            if ($response->failed()) {
                Log::warning('Midtrans cancel gagal.', [
                    'order_id' => $payment->midtrans_order_id,
                    'status' => $response->status(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Midtrans cancel error.', [
                'order_id' => $payment->midtrans_order_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function coreBaseUrl(): string
    {
        return config('services.midtrans.is_production', false)
            ? 'https://api.midtrans.com'
            : 'https://api.sandbox.midtrans.com';
    }

    private function createSnapTransaction(Payment $payment, Task $task): array
    {
        $serverKey = config('services.midtrans.server_key');
        $isProduction = config('services.midtrans.is_production', false);

        $baseUrl = $isProduction
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';

        $response = Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->post($baseUrl, [
                'transaction_details' => [
                    'order_id' => $payment->midtrans_order_id,
                    'gross_amount' => (int) round((float) $payment->amount),
                ],
                'customer_details' => [
                    'first_name' => $task->requester->name,
                    'email' => $task->requester->email,
                ],
                'item_details' => [[
                    'id' => 'task-' . $task->id,
                    'price' => (int) round((float) $payment->amount),
                    'quantity' => 1,
                    'name' => Str::limit($task->title, 50, ''),
                ]],
                // Token Snap kedaluwarsa bersamaan dengan batas klaim belum dibayar.
                'expiry' => [
                    'unit' => 'minutes',
                    'duration' => (int) config('bantuin.unpaid_claim_timeout_minutes', 30),
                ],
            ]);

        if ($response->failed()) {
            Log::error('Midtrans Snap API gagal', ['status' => $response->status(), 'body' => $response->body()]);
            throw new RuntimeException('Gagal membuat transaksi pembayaran. Coba lagi beberapa saat.');
        }

        return $response->json();
    }

    /**
     * Formula resmi Midtrans: SHA512(order_id + status_code + gross_amount + key).
     * Sejak 28 Oktober 2026 "key" adalah Signature Secret Key, BUKAN Server Key.
     * gross_amount dipakai APA ADANYA sebagai string dari payload.
     */
    public function verifyWebhookSignature(array $payload): bool
    {
        $signatureSecretKey = config('services.midtrans.signature_secret_key');

        $expected = hash('sha512',
            ($payload['order_id'] ?? '') .
            ($payload['status_code'] ?? '') .
            ($payload['gross_amount'] ?? '') .
            $signatureSecretKey
        );

        return hash_equals($expected, $payload['signature_key'] ?? '');
    }

    public function handleMidtransWebhook(array $payload): void
    {
        if (! $this->verifyWebhookSignature($payload)) {
            Log::warning('Midtrans webhook ditolak: signature tidak valid.', [
                'order_id' => $payload['order_id'] ?? null,
            ]);

            throw new RuntimeException('Invalid signature.');
        }

        $payment = Payment::where('midtrans_order_id', $payload['order_id'] ?? null)->first();

        if (! $payment) {
            // Jangan lempar exception: order_id tak dikenal bukan serangan,
            // dan error hanya membuat Midtrans retry tanpa akhir.
            Log::warning('Midtrans webhook: order_id tidak ditemukan.', ['order_id' => $payload['order_id'] ?? null]);
            return;
        }

        // Idempotensi & urutan tidak terjamin -- jangan mundurkan status final.
        if (in_array($payment->status, [
            PaymentStatus::Held->value,
            PaymentStatus::Released->value,
            PaymentStatus::Refunded->value,
        ], true)) {
            return;
        }

        $this->applyTransactionStatus($payment, $payload);
    }

    /**
     * Meminta status transaksi langsung ke Midtrans (server-ke-server, memakai
     * Server Key) lalu menerapkannya. Dipakai FE segera setelah Snap selesai
     * agar status tidak bergantung pada kedatangan webhook.
     */
    public function syncPayment(Payment $payment): Payment
    {
        if (in_array($payment->status, [
            PaymentStatus::Held->value,
            PaymentStatus::Released->value,
            PaymentStatus::Refunded->value,
        ], true)) {
            return $payment->fresh();
        }

        $response = Http::withBasicAuth(config('services.midtrans.server_key'), '')
            ->acceptJson()
            ->timeout(10)
            ->get($this->coreBaseUrl() . "/v2/{$payment->midtrans_order_id}/status");

        if ($response->failed()) {
            throw new RuntimeException('Gagal memeriksa status pembayaran ke Midtrans.');
        }

        $payload = $response->json() ?? [];

        // Midtrans membalas 200 dengan status_code "404" bila transaksi belum
        // dibuat (pelanggan belum memilih metode bayar di Snap).
        if (($payload['status_code'] ?? '') === '404') {
            return $payment->fresh();
        }

        $sameOrder = ($payload['order_id'] ?? null) === $payment->midtrans_order_id;
        $sameAmount = (int) round((float) ($payload['gross_amount'] ?? 0)) === (int) round((float) $payment->amount);

        if (! $sameOrder || ! $sameAmount) {
            Log::warning('Midtrans sync: data tidak cocok.', ['order_id' => $payment->midtrans_order_id]);
            throw new RuntimeException('Data pembayaran dari Midtrans tidak cocok.');
        }

        $this->applyTransactionStatus($payment, $payload);

        return $payment->fresh();
    }

    private function applyTransactionStatus(Payment $payment, array $payload): void
    {
        $statusCode = (string) ($payload['status_code'] ?? '');
        $fraudStatus = $payload['fraud_status'] ?? null;
        $transactionStatus = $payload['transaction_status'] ?? null;

        // Kartu: capture + fraud accept. Metode lain (VA, e-wallet, QRIS):
        // settlement (fraud_status boleh tidak ada).
        $isSuccess = $statusCode === '200' && (
            ($transactionStatus === 'settlement' && in_array($fraudStatus, [null, 'accept'], true))
            || ($transactionStatus === 'capture' && $fraudStatus === 'accept')
        );

        if ($isSuccess) {
            $this->markHeld($payment, $payload);
        } elseif (in_array($transactionStatus, ['deny', 'cancel', 'expire', 'failure'], true)) {
            $this->markFailed($payment, $payload);
        } else {
            // pending, atau fraud_status 'challenge' -- simpan untuk audit saja.
            $payment->update(['midtrans_raw_response' => $payload]);
        }
    }

    private function markHeld(Payment $payment, array $payload): void
    {
        $payment->update([
            'status' => PaymentStatus::Held->value,
            'midtrans_transaction_id' => $payload['transaction_id'] ?? null,
            'midtrans_raw_response' => $payload,
            'paid_at' => now(),
        ]);

        AuditLog::record(null, 'payment.held', Payment::class, $payment->id);

        // Dana masuk tetapi tugasnya sudah tidak lagi dipegang runner yang sama
        // (mis. klaim dilepas lalu pelanggan tetap membayar). Dana tetap dicatat
        // "held" agar tidak hilang dari pembukuan, dan ditandai untuk di-refund admin.
        $task = $payment->task;
        $stillValid = $task
            && $task->runner_id === $payment->runner_id
            && in_array($task->status, [
                TaskStatus::Claimed->value,
                TaskStatus::InProgress->value,
                TaskStatus::Delivered->value,
                TaskStatus::Disputed->value,
            ], true);

        if (! $stillValid) {
            AuditLog::record(null, 'payment.held_orphan', Payment::class, $payment->id, [
                'task_status' => $task?->status,
                'note' => 'Dana masuk untuk tugas yang tidak lagi aktif. Perlu refund manual oleh admin.',
            ]);
        }
    }

    private function markFailed(Payment $payment, array $payload): void
    {
        $payment->update([
            'status' => PaymentStatus::Failed->value,
            'midtrans_raw_response' => $payload,
        ]);

        AuditLog::record(null, 'payment.failed', Payment::class, $payment->id, [
            'transaction_status' => $payload['transaction_status'] ?? null,
        ]);
    }

    public function releaseToRunner(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            // Lock agar dua request bersamaan tidak mengkredit wallet dua kali.
            $locked = Payment::where('id', $payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PaymentStatus::Held->value) {
                throw new RuntimeException('Dana hanya bisa diteruskan dari status "held".');
            }

            $runner = $locked->runner;
            if (! $runner) {
                throw new RuntimeException('Pelaksana tugas tidak ditemukan, dana tidak dapat diteruskan.');
            }

            $payout = $locked->runner_payout ?? $locked->amount;

            $locked->update([
                'status' => PaymentStatus::Released->value,
                'released_at' => now(),
                'runner_payout' => $payout,
            ]);
            $runner->increment('wallet_balance', $payout);

            AuditLog::record(null, 'payment.released', Payment::class, $locked->id);
        });
    }

    public function refundToRequester(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $locked = Payment::where('id', $payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PaymentStatus::Held->value) {
                throw new RuntimeException('Refund hanya bisa dilakukan untuk dana berstatus "held".');
            }

            $requester = $locked->requester;
            if (! $requester) {
                throw new RuntimeException('Pemilik tugas tidak ditemukan, dana tidak dapat dikembalikan.');
            }

            $amount = (float) $locked->amount;

            $locked->update([
                'status' => PaymentStatus::Refunded->value,
                'refunded_at' => now(),
                'refund_credited_at' => now(),
            ]);

            $requester->increment('wallet_balance', $amount);

            AuditLog::record(null, 'payment.refunded', Payment::class, $locked->id, [
                'refund_to' => 'wallet',
                'requester_id' => $requester->id,
                'amount' => $amount,
            ]);
        });
    }
}
