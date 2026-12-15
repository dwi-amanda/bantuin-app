<?php

use App\Http\Controllers\AccountSecurityController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\DisputeController;
use App\Http\Controllers\GeocodeController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaskLocationController;
use App\Http\Controllers\TaskPreviewController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\UserProfileController;
use App\Http\Controllers\WalletController;
use Illuminate\Support\Facades\Route;

// NFR-20: seluruh endpoint menggunakan versi API v1.
Route::prefix('v1')->group(function () {

    // ---- Publik ----
    Route::post('/auth/register', [AuthController::class, 'register'])
        ->middleware('throttle:5,1');

    Route::post('/auth/google', [GoogleAuthController::class, 'login'])
        ->middleware('throttle:10,1');

    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:5,1');
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:5,1');
    Route::get('/auth/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
        ->middleware('signed')->name('verification.verify');

    Route::post('/auth/resend-verification', [AuthController::class, 'resendVerificationPublic'])
        ->middleware('throttle:3,1');

    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1');

    // Beranda tamu: daftar tugas tanpa koordinat & deskripsi lengkap
    Route::get('/task-options', [TaskController::class, 'options'])
        ->middleware('throttle:60,1');
    Route::get('/public/tasks', [TaskController::class, 'publicIndex'])
        ->middleware('throttle:60,1');
    Route::get('/public/tasks/{task}', [TaskController::class, 'publicShow'])
        ->middleware('throttle:60,1');

    // Webhook Midtrans
    Route::post('/payments/webhook', [PaymentController::class, 'webhook']);

    // ---- Wajib login ----
    Route::middleware('auth:sanctum')->group(function () {

        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/email/resend', [AuthController::class, 'resendVerificationEmail'])
            ->middleware('throttle:3,1');

        // ---- Keamanan akun ----
        Route::get('/account/security', [AccountSecurityController::class, 'show']);
        Route::put('/account/password', [AccountSecurityController::class, 'updatePassword'])
            ->middleware('throttle:5,1');
        Route::post('/account/logout-others', [AccountSecurityController::class, 'logoutOthers']);

        // ---- Profil pengguna ----
        Route::get('/profile', [ProfileController::class, 'show']);
        Route::patch('/profile', [ProfileController::class, 'update']);
        Route::post('/profile/avatar', [ProfileController::class, 'uploadAvatar']);

        // Profil publik pengguna lain
        Route::get('/users/{user}', [UserProfileController::class, 'show']);

        // ---- Tugas ----
        Route::get('/tasks', [TaskController::class, 'index']);

        // Route statis harus sebelum route dinamis
        Route::get('/tasks/mine', [TaskController::class, 'myTasks']);
        Route::get('/tasks/{task}', [TaskController::class, 'show']);

        // Live tracking lokasi pelaksana (runner menulis, requester membaca)
        Route::post('/tasks/{task}/location', [TaskLocationController::class, 'update'])
            ->middleware('throttle:20,1');
        Route::get('/tasks/{task}/location', [TaskLocationController::class, 'show'])
            ->middleware('throttle:60,1');

        // BARU: percakapan milik satu tugas (untuk tombol chat di halaman tugas)
        Route::get('/tasks/{task}/conversation', [ConversationController::class, 'forTask']);

        Route::post('/tasks/{task}/reviews', [ReviewController::class, 'store']);
        Route::post('/reports', [ReportController::class, 'store'])
            ->middleware('throttle:10,1');
        Route::post('/tasks/{task}/disputes', [DisputeController::class, 'store'])
            ->middleware('throttle:10,1');

        Route::get('/reviews/mine', [ReviewController::class, 'myReviews']);
        Route::get('/users/{user}/reviews', [ReviewController::class, 'userReviews']);

        // ---- Sengketa milik sendiri (6.12) ----
        Route::get('/disputes/mine', [DisputeController::class, 'myDisputes']);
        Route::get('/disputes/{dispute}', [DisputeController::class, 'show']);
        Route::post('/disputes/{dispute}/evidence', [DisputeController::class, 'addEvidence']);
        Route::post('/disputes/{dispute}/response', [DisputeController::class, 'respond'])
            ->middleware('throttle:10,1');

        // ---- Riwayat transaksi (8.9) ----
        Route::get('/transactions', [TransactionController::class, 'index']);

        // ---- Wallet & penarikan ----
        Route::get('/wallet', [WalletController::class, 'show']);
        Route::get('/payments/withdrawals', [WalletController::class, 'withdrawals']);
        Route::post('/payments/withdrawals', [PaymentController::class, 'requestWithdrawal'])
            ->middleware('throttle:10,1');

        // ---- Chat ----
        Route::get('/conversations', [ConversationController::class, 'index']);

        Route::get('/conversations/{conversation}', [ConversationController::class, 'show']);

        Route::post(
            '/conversations/{conversation}/messages',
            [MessageController::class, 'store']
        )->middleware('throttle:60,1');

        // BARU: unduh/tampilkan lampiran pesan (butuh token)
        Route::get('/messages/{message}/attachment', [MessageController::class, 'attachment'])
            ->middleware('throttle:120,1');

        // ---- Notifikasi ----
        Route::get('/notifications', [NotificationController::class, 'index']);

        Route::patch('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);

        Route::patch(
            '/notifications/{notificationId}/read',
            [NotificationController::class, 'markAsRead']
        );

        // ---- Wajib akun terverifikasi kampus ----
        Route::middleware('campus.verified')->group(function () {

            // Pencarian tempat untuk pemilih titik di peta (Nominatim, di-cache)
            Route::get('/geocode', GeocodeController::class)
                ->middleware('throttle:20,1');

            // Pratinjau kategori ML + saran harga (tidak menyimpan apa pun)
            Route::post('/tasks/preview', TaskPreviewController::class)
                ->middleware('throttle:30,1');

            Route::post('/tasks', [TaskController::class, 'store'])
                ->middleware('throttle:20,1');

            Route::post('/tasks/{task}/reports', [ReportController::class, 'reportTask'])
                ->middleware('throttle:10,1');

            Route::patch('/tasks/{task}', [TaskController::class, 'update']);
            Route::delete('/tasks/{task}', [TaskController::class, 'destroy']);

            Route::post('/tasks/{task}/claim', [TaskController::class, 'claim'])
                ->middleware('throttle:30,1');
            Route::post('/tasks/{task}/unclaim', [TaskController::class, 'unclaim']);

            Route::post('/tasks/{task}/start', [TaskController::class, 'startProgress']);
            Route::post('/tasks/{task}/deliver', [TaskController::class, 'markDelivered']);
            Route::post('/tasks/{task}/confirm', [TaskController::class, 'confirm']);
            Route::post('/tasks/{task}/cancel', [TaskController::class, 'cancel']);

            Route::post('/tasks/{task}/payments', [PaymentController::class, 'initiate']);
            Route::post('/tasks/{task}/payments/sync', [TaskController::class, 'syncPayment'])
                ->middleware('throttle:30,1');
        });

        // ---- Khusus admin ----
        Route::middleware('is.admin')->prefix('admin')->group(function () {

            Route::get('/dashboard', [AdminController::class, 'dashboard']);

            Route::post('/users/{user}/suspend', [AdminController::class, 'suspendUser']);
            Route::post('/users/{user}/unsuspend', [AdminController::class, 'unsuspendUser']);

            Route::get('/users', [AdminController::class, 'listUsers']);
            Route::get('/users/{user}', [AdminController::class, 'showUser']);
            Route::get('/tasks', [AdminController::class, 'listTasks']);

            Route::get('/reports', [ReportController::class, 'index']);
            Route::patch('/reports/{report}', [ReportController::class, 'resolve']);

            Route::get('/disputes', [AdminController::class, 'listDisputes']);
            Route::patch('/disputes/{dispute}/resolve', [DisputeController::class, 'resolve']);

            Route::post('/payments/{payment}/release', [PaymentController::class, 'release']);
            Route::post('/payments/{payment}/refund', [PaymentController::class, 'refund']);

            Route::get('/payments', [AdminController::class, 'listPayments']);
            Route::get('/withdrawals', [AdminController::class, 'listWithdrawals']);
            Route::patch('/withdrawals/{withdrawal}/process', [AdminController::class, 'processWithdrawal']);
            Route::get('/audit-logs', [AdminController::class, 'listAuditLogs']);
        });
    });
});
