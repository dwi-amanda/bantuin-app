<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Enums\TaskStatus;
use App\Exceptions\TaskAlreadyClaimedException;
use App\Http\Requests\MarkDeliveredRequest;
use App\Http\Requests\StoreTaskRequest;
use App\Http\Requests\UpdateTaskRequest;
use App\Models\AuditLog;
use App\Models\Task;
use App\Models\User;
use App\Services\MLClientService;
use App\Services\NotificationDispatchService;
use App\Services\PaymentService;
use App\Services\PricingService;
use App\Services\TaskClaimService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class TaskController extends Controller
{
    // Kolom user yang aman ditampilkan ke pengguna lain (tanpa email/HP/saldo).
    private const PUBLIC_USER_COLUMNS = 'id,name,avatar_path,prodi,fakultas,trust_score,completed_tasks_count';

    public function __construct(
        private MLClientService $mlClient,
        private PricingService $pricingService,
        private TaskClaimService $claimService,
        private NotificationDispatchService $notificationService,
        private PaymentService $paymentService,
    ) {}

    // ------------------------------------------------------------------
    // Opsi form (kategori, kampus, aturan pembayaran). Publik.
    // ------------------------------------------------------------------
    public function options()
    {
        $taxonomy = $this->mlClient->getCategories();
        $categories = $taxonomy['categories'] ?? null;
        $source = 'ml';

        if (! is_array($categories) || $categories === []) {
            $categories = config('bantuin.fallback_categories');
            $source = 'fallback';
        }

        $campuses = collect(config('bantuin.campuses'))
            ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
            ->values();

        return $this->success([
            'categories' => array_values($categories),
            'categories_source' => $source,
            'campuses' => $campuses,
            'cash' => config('bantuin.cash'),
            'unpaid_claim_timeout_minutes' => config('bantuin.unpaid_claim_timeout_minutes'),
        ], 'Opsi tugas berhasil diambil.');
    }

    // ------------------------------------------------------------------
    // Listing publik untuk tamu (belum login). Tanpa koordinat dan tanpa
    // deskripsi lengkap, demi privasi lokasi (NFR-02).
    // ------------------------------------------------------------------
    public function publicIndex(Request $request)
    {
        $query = Task::query()
            ->available()
            ->category($request->query('category'))
            ->campus($request->query('campus'))
            ->with('requester:id,name,avatar_path,prodi,fakultas,trust_score')
            ->latest();

        if ($keyword = $request->query('q')) {
            $query->where(function ($sub) use ($keyword) {
                $sub->where('title', 'like', "%{$keyword}%")
                    ->orWhere('description', 'like', "%{$keyword}%");
            });
        }

        $tasks = $query->paginate(20)->through(fn (Task $task) => $this->publicPayload($task, false));

        return $this->success($tasks, 'Daftar tugas publik berhasil diambil.');
    }

    public function publicShow(Task $task)
    {
        if (! $task->isPending()) {
            return $this->error('Tugas ini sudah tidak tersedia.', 404);
        }

        $task->load('requester:id,name,avatar_path,prodi,fakultas,trust_score');

        return $this->success($this->publicPayload($task, true), 'Detail tugas berhasil diambil.');
    }

    private function publicPayload(Task $task, bool $fullDescription): array
    {
        $requester = $task->requester;

        return [
            'id' => $task->id,
            'title' => $task->title,
            'description' => $fullDescription ? $task->description : Str::limit($task->description, 160),
            'category' => $task->category,
            'campus' => $task->campus,
            'urgency' => $task->urgency,
            'final_price' => $task->final_price,
            'payment_method' => $task->payment_method,
            'pickup_label' => $task->pickup_label,
            'dropoff_label' => $fullDescription ? $task->dropoff_label : null,
            'deadline_at' => $task->deadline_at,
            'status' => $task->status,
            'created_at' => $task->created_at,
            'requester_id' => $task->requester_id,
            'requester' => $requester ? [
                'id' => $requester->id,
                'name' => $requester->name,
                'avatar_url' => $requester->avatar_url,
                'prodi' => $requester->prodi,
                'fakultas' => $requester->fakultas,
                'trust_score' => $requester->trust_score,
            ] : null,
        ];
    }

    /**
     * FR-11, 2.8, 2.9, 2.10, 9.5: listing tugas dengan search, filter, sort,
     * dan filter radius lokasi (nearby tasks).
     *
     * Query params: q, category, campus, urgency, min_price, max_price,
     *   payment_method (midtrans|cash), exclude_mine (1), lat, lng,
     *   radius_km (default 3), sort_by (newest|price_asc|price_desc|nearest),
     *   per_page (maks 50)
     */
    public function index(Request $request)
    {
        $query = Task::query()
            ->available()
            ->with('requester:' . self::PUBLIC_USER_COLUMNS)
            ->category($request->query('category'))
            ->campus($request->query('campus'))
            ->when($request->query('urgency'), fn ($q, $urgency) => $q->where('urgency', $urgency))
            ->when($request->query('payment_method'), fn ($q, $method) => $q->where('payment_method', $method))
            ->when($request->query('min_price'), fn ($q, $price) => $q->where('final_price', '>=', $price))
            ->when($request->query('max_price'), fn ($q, $price) => $q->where('final_price', '<=', $price))
            ->when($request->boolean('exclude_mine'), fn ($q) => $q->where('requester_id', '!=', $request->user()->id));

        // 2.8 Search Task -- cari di judul & deskripsi
        if ($keyword = $request->query('q')) {
            $query->where(function ($sub) use ($keyword) {
                $sub->where('title', 'like', "%{$keyword}%")
                    ->orWhere('description', 'like', "%{$keyword}%");
            });
        }

        // 9.5 Nearby Tasks -- jarak dihitung di SQL (Haversine) agar aman dipaginasi.
        $hasLocation = $request->filled('lat') && $request->filled('lng');
        if ($hasLocation) {
            $lat = (float) $request->query('lat');
            $lng = (float) $request->query('lng');
            $radiusKm = (float) $request->query('radius_km', 3);

            $query->selectRaw(
                'tasks.*, (6371 * acos(least(1, cos(radians(?)) * cos(radians(pickup_lat))
                    * cos(radians(pickup_lng) - radians(?)) + sin(radians(?)) * sin(radians(pickup_lat))))) as distance_km',
                [$lat, $lng, $lat]
            )->having('distance_km', '<=', $radiusKm);
        }

        // 2.10 Sorting Task
        $sortBy = $request->query('sort_by', 'newest');
        match ($sortBy) {
            'price_asc' => $query->orderBy('final_price', 'asc'),
            'price_desc' => $query->orderBy('final_price', 'desc'),
            'nearest' => $hasLocation ? $query->orderBy('distance_km', 'asc') : $query->latest(),
            default => $query->latest(),
        };

        $perPage = max(1, min((int) $request->query('per_page', 20), 50));

        return $this->success($query->paginate($perPage), 'Daftar tugas berhasil diambil.');
    }

    // 2.11 My Tasks -- tugas milik user sebagai requester ATAU runner.
    // status boleh lebih dari satu, dipisah koma: ?status=claimed,in_progress
    public function myTasks(Request $request)
    {
        $role = $request->query('role', 'requester'); // requester | runner
        $column = $role === 'runner' ? 'runner_id' : 'requester_id';

        $statuses = array_filter(array_map('trim', explode(',', (string) $request->query('status', ''))));

        $tasks = Task::query()
            ->where($column, $request->user()->id)
            ->when($statuses, fn ($q) => $q->whereIn('status', $statuses))
            ->with([
                'requester:' . self::PUBLIC_USER_COLUMNS,
                'runner:' . self::PUBLIC_USER_COLUMNS,
                'payment',
            ])
            ->latest()
            ->paginate(20);

        return $this->success($tasks, 'Riwayat tugas berhasil diambil.');
    }

    public function show(Request $request, Task $task)
    {
        $this->authorize('view', $task);

        $task->load([
            'requester:' . self::PUBLIC_USER_COLUMNS,
            'runner:' . self::PUBLIC_USER_COLUMNS,
        ]);

        // Data pembayaran, ulasan, dan sengketa hanya untuk pihak yang terlibat.
        $user = $request->user();
        $isParticipant = in_array($user->id, [$task->requester_id, $task->runner_id], true) || $user->is_admin;

        if ($isParticipant) {
            $task->load(['payment', 'reviews', 'dispute']);
        }

        return $this->success($task, 'Detail tugas berhasil diambil.');
    }

    // FR-06 s/d FR-10: buat tugas + kategorisasi otomatis + saran harga
    public function store(StoreTaskRequest $request)
    {
        $data = $request->validated();

        $classification = $this->mlClient->classifyTask($data['description']);

        $category = $data['category'] ?? $classification['category'] ?? 'lainnya';
        $categorySource = isset($data['category']) ? 'manual' : ($classification ? 'ml' : 'manual');
        $urgency = $data['urgency'] ?? $classification['urgency'] ?? 'normal';

        $priceSuggestion = $this->pricingService->suggestPrice(
            array_merge($data, ['category' => $category]),
            $urgency
        );

        $finalPrice = $data['final_price'] ?? $priceSuggestion['price'];
        $paymentMethod = $data['payment_method'] ?? Task::PAYMENT_MIDTRANS;

        $this->assertPaymentMethodAllowed($request->user(), $paymentMethod, (float) $finalPrice);

        $task = Task::create([
            'requester_id' => $request->user()->id,
            'title' => $data['title'],
            'description' => $data['description'],
            'category' => $category,
            'campus' => $data['campus'],
            'category_source' => $categorySource,
            'urgency' => $urgency,
            'suggested_price' => $priceSuggestion['price'],
            'final_price' => $finalPrice,
            'payment_method' => $paymentMethod,
            'pickup_lat' => $data['pickup_lat'],
            'pickup_lng' => $data['pickup_lng'],
            'pickup_label' => $data['pickup_label'] ?? null,
            'dropoff_lat' => $data['dropoff_lat'] ?? null,
            'dropoff_lng' => $data['dropoff_lng'] ?? null,
            'dropoff_label' => $data['dropoff_label'] ?? null,
            'deadline_at' => $data['deadline_at'] ?? null,
            'status' => TaskStatus::Pending->value,
        ]);

        AuditLog::record($request->user()->id, 'task.created', Task::class, $task->id);

        $this->notificationService->dispatchNewTaskAlert($task);

        return $this->success([
            'task' => $task->load('requester:' . self::PUBLIC_USER_COLUMNS),
            'price_suggestion_source' => $priceSuggestion['source'],
        ], 'Tugas berhasil dibuat.', 201);
    }

    // 2.3 Edit Task -- hanya requester, hanya selagi pending (dicek di UpdateTaskRequest::authorize)
    public function update(UpdateTaskRequest $request, Task $task)
    {
        $data = $request->validated();

        $this->assertPaymentMethodAllowed(
            $request->user(),
            $data['payment_method'] ?? $task->payment_method,
            (float) ($data['final_price'] ?? $task->final_price),
        );

        $task->update($data);

        AuditLog::record($request->user()->id, 'task.updated', Task::class, $task->id);

        return $this->success(
            $task->fresh()->load('requester:' . self::PUBLIC_USER_COLUMNS),
            'Tugas berhasil diperbarui.'
        );
    }

    // 2.4 Delete Task -- hanya requester, hanya selagi pending
    public function destroy(Request $request, Task $task)
    {
        if ($request->user()->id !== $task->requester_id) {
            return $this->error('Hanya requester yang dapat menghapus tugas ini.', 403);
        }

        if (! $task->isPending()) {
            return $this->error('Tugas hanya dapat dihapus selagi berstatus pending.', 422);
        }

        AuditLog::record($request->user()->id, 'task.deleted', Task::class, $task->id);

        $task->delete();

        return $this->success(null, 'Tugas berhasil dihapus.');
    }

    // FR-14: klaim tugas langsung (FCFS) -- logika atomik ada di TaskClaimService
    public function claim(Request $request, Task $task)
    {
        $this->authorize('claim', $task);

        try {
            $claimed = $this->claimService->claim($task->id, $request->user());
        } catch (TaskAlreadyClaimedException $e) {
            return $this->error($e->getMessage(), 409); // 409 Conflict
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $this->notifyUser($claimed, $claimed->requester_id, 'claimed');

        return $this->success($this->withParties($claimed), 'Tugas berhasil diambil.');
    }

    // Pelaksana melepas klaim selagi belum dibayar / belum dimulai.
    public function unclaim(Request $request, Task $task)
    {
        $this->authorize('unclaim', $task);

        try {
            $released = $this->claimService->releaseClaim($task, $request->user());
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $this->notifyUser($released, $released->requester_id, 'claim_released');

        return $this->success(
            $this->withParties($released),
            'Klaim dilepas. Tugas kembali tersedia untuk pelaksana lain.'
        );
    }

    public function startProgress(Request $request, Task $task)
    {
        $this->authorize('updateStatus', $task);

        try {
            $started = $this->claimService->startProgress($task, $request->user());
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $this->notifyUser($started, $started->requester_id, 'in_progress');

        return $this->success($this->withParties($started), 'Tugas ditandai sedang dikerjakan.');
    }

    public function markDelivered(MarkDeliveredRequest $request, Task $task)
    {
        $this->authorize('updateStatus', $task);

        try {
            $updated = $this->claimService->markDelivered(
                $task,
                $request->user(),
                (float) $request->validated('lat'),
                (float) $request->validated('lng'),
            );
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $this->notifyUser($updated, $updated->requester_id, 'delivered');

        return $this->success($this->withParties($updated), 'Tugas ditandai selesai diantar.');
    }

    // Konfirmasi selesai + pelepasan dana dalam SATU transaksi: kalau pelepasan
    // dana gagal, status tugas ikut dibatalkan (tidak ada lagi "selesai tapi
    // runner tidak dibayar").
    public function confirm(Request $request, Task $task)
    {
        if ($request->user()->id !== $task->requester_id) {
            return $this->error('Hanya requester yang dapat mengonfirmasi.', 403);
        }

        try {
            $confirmed = DB::transaction(function () use ($task, $request) {
                $locked = Task::where('id', $task->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== TaskStatus::Delivered->value) {
                    throw new RuntimeException('Tugas belum ditandai selesai diantar oleh pelaksana.');
                }

                // Cash: tidak ada dana di sistem. Midtrans: lepas dana ke wallet runner (100%).
                if (! $locked->isCash()) {
                    $payment = $locked->payments()
                        ->where('status', PaymentStatus::Held->value)
                        ->latest('id')
                        ->first();

                    if (! $payment) {
                        throw new RuntimeException('Dana pembayaran tidak ditemukan dalam status ditahan. Hubungi admin.');
                    }

                    $this->paymentService->releaseToRunner($payment);
                }

                $locked->update(['status' => TaskStatus::Confirmed->value, 'confirmed_at' => now()]);
                $locked->runner?->increment('completed_tasks_count');

                AuditLog::record($request->user()->id, 'task.confirmed', Task::class, $locked->id, [
                    'payment_method' => $locked->payment_method,
                ]);

                return $locked->fresh();
            });
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $this->notifyUser($confirmed, $confirmed->runner_id, 'confirmed');

        return $this->success($this->withParties($confirmed), 'Tugas berhasil dikonfirmasi selesai.');
    }

    public function cancel(Request $request, Task $task)
    {
        $this->authorize('cancel', $task);

        $task->update(['status' => TaskStatus::Cancelled->value, 'cancelled_at' => now()]);

        AuditLog::record($request->user()->id, 'task.cancelled', Task::class, $task->id);

        return $this->success($task->fresh(), 'Tugas berhasil dibatalkan.');
    }

    // Requester meminta server memeriksa status bayar langsung ke Midtrans
    // (dipanggil FE sesudah jendela Snap ditutup). Tidak bergantung pada webhook.
    public function syncPayment(Request $request, Task $task)
    {
        if ($request->user()->id !== $task->requester_id) {
            return $this->error('Hanya requester yang dapat memeriksa pembayaran tugas ini.', 403);
        }

        $payment = $task->payment;

        if (! $payment) {
            return $this->error('Belum ada pembayaran untuk tugas ini.', 404);
        }

        try {
            $this->paymentService->syncPayment($payment);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success(
            $this->withParties($task->fresh()),
            'Status pembayaran diperbarui.'
        );
    }

    // ------------------------------------------------------------------
    // Helper
    // ------------------------------------------------------------------

    private function withParties(Task $task): Task
    {
        return $task->load([
            'requester:' . self::PUBLIC_USER_COLUMNS,
            'runner:' . self::PUBLIC_USER_COLUMNS,
            'payment',
        ]);
    }

    // Memakai User penuh dari database (bukan model parsial hasil select kolom)
    // karena notifikasi masuk antrean dan dimuat ulang oleh queue worker.
    private function notifyUser(Task $task, ?int $userId, string $status): void
    {
        if (! $userId) {
            return;
        }

        $user = User::find($userId);

        if ($user) {
            $this->notificationService->dispatchStatusChange($task, $user, $status);
        }
    }

    // Cash tidak dilindungi escrow, jadi dibatasi nominal dan reputasi requester.
    private function assertPaymentMethodAllowed(User $requester, string $method, float $price): void
    {
        if ($method !== Task::PAYMENT_CASH) {
            return;
        }

        $rules = config('bantuin.cash');

        if (! $rules['enabled']) {
            throw ValidationException::withMessages([
                'payment_method' => ['Pembayaran cash sedang dinonaktifkan.'],
            ]);
        }

        if ($price > $rules['max_price']) {
            throw ValidationException::withMessages([
                'payment_method' => [
                    'Pembayaran cash hanya untuk tugas dengan upah maksimal Rp'
                    . number_format($rules['max_price'], 0, ',', '.') . '.',
                ],
            ]);
        }

        if ((float) $requester->trust_score < $rules['min_requester_trust_score']) {
            throw ValidationException::withMessages([
                'payment_method' => ['Skor kepercayaanmu belum cukup untuk memakai pembayaran cash.'],
            ]);
        }
    }
}