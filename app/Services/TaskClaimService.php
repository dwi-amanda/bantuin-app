<?php

namespace App\Services;

use App\Enums\TaskStatus;
use App\Exceptions\TaskAlreadyClaimedException;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Inti dari FR-14: klaim tugas harus atomik agar dua runner tidak bisa
 * mengklaim tugas yang sama secara bersamaan (race condition).
 *
 * Kuncinya ada di lockForUpdate() di dalam DB::transaction(): baris tugas
 * dikunci (SELECT ... FOR UPDATE) sampai transaksi selesai, jadi request kedua
 * yang datang hampir bersamaan menunggu baris terbuka, lalu membaca status
 * TERBARU yang sudah berubah dan gagal dengan aman (409) -- bukan menimpa
 * klaim yang pertama. Butuh tabel InnoDB.
 */
class TaskClaimService
{
    // Posisi runner (live tracking) disimpan di cache, bukan database.
    public const LOCATION_CACHE_KEY = 'task-location:%d';

    public function __construct(
        private GeoService $geoService,
        private PaymentService $paymentService,
    ) {}

    public function claim(int $taskId, User $runner): Task
    {
        return DB::transaction(function () use ($taskId, $runner) {
            $task = Task::where('id', $taskId)->lockForUpdate()->first();

            if (! $task) {
                throw new RuntimeException('Tugas tidak ditemukan.');
            }

            if ($task->status !== TaskStatus::Pending->value) {
                throw new TaskAlreadyClaimedException(
                    "Tugas #{$taskId} sudah tidak tersedia (status saat ini: {$task->status})."
                );
            }

            if ($task->requester_id === $runner->id) {
                throw new RuntimeException('Tidak dapat mengambil tugas milik sendiri.');
            }

            if (! $runner->isEligibleToClaimTasks()) {
                throw new RuntimeException('Akun belum terverifikasi atau sedang dibekukan.');
            }

            // Tugas cash tidak punya dana yang harus ditahan dulu, jadi langsung
            // berstatus "dikerjakan". Tugas Midtrans menunggu pembayaran (claimed).
            $startsImmediately = $task->isCash();

            $task->update([
                'runner_id' => $runner->id,
                'status' => $startsImmediately
                    ? TaskStatus::InProgress->value
                    : TaskStatus::Claimed->value,
                'claimed_at' => now(),
                'last_released_at' => null,
            ]);

            AuditLog::record($runner->id, 'task.claimed', Task::class, $task->id, [
                'auto_started' => $startsImmediately,
            ]);

            // 4.1 & 4.6: percakapan dibuat otomatis begitu klaim berhasil --
            // chat di platform ini selalu terikat konteks satu tugas.
            Conversation::create([
                'task_id' => $task->id,
                'requester_id' => $task->requester_id,
                'runner_id' => $runner->id,
            ]);

            return $task->fresh();
        }, 3); // retry otomatis hingga 3x bila terjadi deadlock di level DB
    }

    /**
     * Mulai bekerja (khusus tugas Midtrans). Dana WAJIB sudah ditahan sistem
     * (escrow) -- ini yang mencegah penipuan dari sisi requester.
     */
    public function startProgress(Task $task, User $runner): Task
    {
        return DB::transaction(function () use ($task, $runner) {
            $task = Task::where('id', $task->id)->lockForUpdate()->firstOrFail();

            if ($task->runner_id !== $runner->id) {
                throw new RuntimeException('Hanya pelaksana tugas ini yang dapat memulai pekerjaan.');
            }

            if ($task->status !== TaskStatus::Claimed->value) {
                throw new RuntimeException('Tugas harus berstatus "claimed" terlebih dahulu.');
            }

            $this->assertPaymentSecured($task);

            $task->update(['status' => TaskStatus::InProgress->value]);

            AuditLog::record($runner->id, 'task.started', Task::class, $task->id);

            return $task->fresh();
        });
    }

    /**
     * FR-18: verifikasi lokasi runner saat menandai tugas selesai diantar.
     */
    public function markDelivered(Task $task, User $runner, float $lat, float $lng, float $radiusMeters = 100): Task
    {
        $delivered = DB::transaction(function () use ($task, $runner, $lat, $lng, $radiusMeters) {
            $task = Task::where('id', $task->id)->lockForUpdate()->firstOrFail();

            if ($task->runner_id !== $runner->id) {
                throw new RuntimeException('Hanya runner yang mengklaim tugas ini yang dapat mengubah status.');
            }

            if (! in_array($task->status, [TaskStatus::Claimed->value, TaskStatus::InProgress->value], true)) {
                throw new RuntimeException('Status tugas tidak valid untuk ditandai selesai diantar.');
            }

            // Menutup celah claimed -> delivered yang melompati syarat pembayaran.
            $this->assertPaymentSecured($task);

            $targetLat = (float) ($task->dropoff_lat ?? $task->pickup_lat);
            $targetLng = (float) ($task->dropoff_lng ?? $task->pickup_lng);

            $withinRadius = $this->geoService->isWithinRadius($lat, $lng, $targetLat, $targetLng, $radiusMeters);

            $task->update([
                'status' => TaskStatus::Delivered->value,
                'delivered_at' => now(),
                'delivered_lat' => $lat,
                'delivered_lng' => $lng,
            ]);

            AuditLog::record($runner->id, 'task.delivered', Task::class, $task->id, [
                'within_radius' => $withinRadius,
                'radius_meters' => $radiusMeters,
            ]);

            // within_radius sengaja tidak memblokir aksi, hanya dicatat sebagai
            // sinyal untuk admin/dispute resolution.

            return $task->fresh();
        });

        // Pelacakan berhenti: hapus posisi terakhir runner.
        Cache::forget(sprintf(self::LOCATION_CACHE_KEY, $delivered->id));

        return $delivered;
    }

    /**
     * Melepas klaim: tugas kembali ke daftar (pending). Dipakai saat runner
     * membatalkan sendiri ($actor diisi) atau saat requester tidak membayar
     * dalam batas waktu ($actor null, dari ReleaseUnpaidClaimsJob).
     *
     * - Midtrans: hanya saat "claimed" dan dana BELUM ditahan.
     * - Cash: boleh saat "claimed" atau "in_progress" (belum diantar), karena
     *   tidak ada dana yang perlu diselamatkan.
     */
    public function releaseClaim(Task $task, ?User $actor = null): Task
    {
        $released = DB::transaction(function () use ($task, $actor) {
            $locked = Task::where('id', $task->id)->lockForUpdate()->firstOrFail();

            $releasable = $locked->isCash()
                ? [TaskStatus::Claimed->value, TaskStatus::InProgress->value]
                : [TaskStatus::Claimed->value];

            if (! in_array($locked->status, $releasable, true)) {
                throw new RuntimeException(
                    $locked->isCash()
                        ? 'Klaim tugas cash hanya bisa dilepas sebelum ditandai selesai diantar.'
                        : 'Klaim hanya bisa dilepas selama tugas berstatus "claimed".'
                );
            }

            if ($actor && $locked->runner_id !== $actor->id) {
                throw new RuntimeException('Hanya pelaksana tugas ini yang dapat melepas klaim.');
            }

            if (! $locked->isCash() && $locked->payments()->where('status', 'held')->exists()) {
                throw new RuntimeException(
                    'Pembayaran sudah diamankan sistem sehingga klaim tidak dapat dilepas. Hubungi admin bila ada kendala.'
                );
            }

            $previousRunnerId = $locked->runner_id;

            // Riwayat chat dengan pelaksana sebelumnya tidak boleh terlihat oleh
            // pelaksana berikutnya.
            Conversation::where('task_id', $locked->id)->get()->each(function (Conversation $conversation) {
                $conversation->messages()->delete();
                $conversation->delete();
            });

            $locked->update([
                'runner_id' => null,
                'status' => TaskStatus::Pending->value,
                'claimed_at' => null,
                'last_released_at' => now(),
            ]);

            AuditLog::record(
                $actor?->id,
                $actor ? 'task.claim_released' : 'task.claim_expired_unpaid',
                Task::class,
                $locked->id,
                ['previous_runner_id' => $previousRunnerId],
            );

            return $locked->fresh();
        });

        Cache::forget(sprintf(self::LOCATION_CACHE_KEY, $released->id));

        // Di luar transaksi (memanggil API eksternal): batalkan upaya bayar yang
        // masih menggantung agar tidak ada uang masuk ke tugas tanpa pelaksana.
        $this->paymentService->cancelPendingPayments($released);

        return $released;
    }

    private function assertPaymentSecured(Task $task): void
    {
        if (! $task->hasSecuredPayment()) {
            throw new RuntimeException(
                'Pemilik tugas belum membayar. Pekerjaan baru bisa dimulai setelah dana pembayaran diamankan sistem.'
            );
        }
    }
}