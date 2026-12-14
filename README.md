# Skeleton Backend -- Platform Jasa Pekerjaan Ringan Kampus

Kode ini adalah skeleton Laravel yang mengimplementasikan FR & NFR dari
dokumen requirements (lihat komentar `// FR-xx` / `// NFR-xx` di tiap file
untuk penelusuran langsung ke requirement terkait).

## Cara Integrasi ke Project Laravel Kosong-mu

1. **Install dependency yang dibutuhkan:**
   ```bash
   composer require laravel/sanctum
   php artisan vendor:publish --provider="Laravel\Sanctum\SanctumServiceProvider"
   ```

2. **Copy seluruh folder** `app/`, `database/`, `routes/` dari skeleton ini
   ke root project Laravel-mu. Ini akan menimpa:
   - `routes/api.php` dan `routes/console.php` bawaan Laravel
   - `database/migrations/0001_01_01_000000_create_users_table.php` bawaan
     Laravel -- **file ini SENGAJA ditimpa**, karena migration `users` di
     skeleton sudah digabung dengan kolom tambahan platform (phone,
     trust_score, wallet_balance, dll) jadi satu file, bukan dua migration
     terpisah. Backup dulu kalau project lamamu sudah punya data di tabel
     `users`.

3. **Daftarkan middleware kustom.** Di `bootstrap/app.php` (Laravel 11+):
   ```php
   ->withMiddleware(function (Middleware $middleware) {
       $middleware->alias([
           'campus.verified' => \App\Http\Middleware\EnsureCampusVerified::class,
           'is.admin' => \App\Http\Middleware\EnsureIsAdmin::class,
       ]);
   })
   ```
   (Untuk Laravel 10 ke bawah: daftarkan di `app/Http/Kernel.php` pada
   `$middlewareAliases`.)

4. **Daftarkan Policy** -- lihat `app/Providers/README_POLICIES.md`.

5. **Tambahkan konfigurasi ML Service.** Gabungkan isi
   `config/services_ml_snippet.php` ke dalam `config/services.php` yang
   sudah ada, lalu tambahkan ke `.env`:
   ```
   ML_SERVICE_URL=http://localhost:8001
   ML_SERVICE_TIMEOUT=2
   ```

6. **Jalankan migration:**
   ```bash
   php artisan migrate
   ```

7. **Aktifkan scheduler** (untuk auto-expire tugas & retrain trust score):
   ```bash
   php artisan schedule:work   # saat development
   # atau daftarkan cron job `php artisan schedule:run` tiap menit di produksi
   ```

## Update Batch "Fondasi" (Profil, Edit/Delete Task, Search/Filter/Sort)

Langkah tambahan khusus batch ini:

1. **Daftarkan exception handler global** -- buka `bootstrap_exceptions_snippet.php`,
   salin isi closure-nya ke dalam `->withExceptions(function (Exceptions $exceptions) { ... })`
   di `bootstrap/app.php` project-mu. Ini membuat SELURUH error bawaan Laravel
   (validasi, 404, 401, 403, 500) ikut format `{ status, message, data }` yang
   sama dengan endpoint lain -- tanpa ini, response error akan punya dua bentuk
   berbeda dan bikin pusing sisi Next.js.

2. **Jalankan `php artisan storage:link`** -- supaya foto profil yang diupload
   lewat `/profile/avatar` bisa diakses lewat URL publik (`avatar_url` di response).

3. Baca `API_REFERENCE_FONDASI.md` untuk detail lengkap endpoint baru
   (profil, NIM/prodi/fakultas, edit/delete tugas, search/filter/sort/nearby,
   my-tasks) -- termasuk catatan soal struktur pagination yang perlu
   didiskusikan dengan tim frontend.

4. Seluruh controller lama (`TaskController`) sudah dirapikan memakai
   `$this->success()` / `$this->error()` dari `ApiResponse` trait. **Controller
   lain (AuthController, PaymentController, ReviewController, dll) belum
   diretrofit ke format baru** -- masih pakai `response()->json()` manual.
   Beri tahu saya kalau mau sekalian dirapikan semua.

---

## Update Batch "Chat & Notifikasi Real-time" (Fase 4, pakai Laravel Reverb)

Langkah tambahan khusus batch ini:

1. **Install Reverb:**
   ```bash
   composer require laravel/reverb
   php artisan reverb:install
   ```
   Perintah ini otomatis menambahkan konfigurasi `BROADCAST_CONNECTION=reverb`
   dan variabel `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` ke `.env`.

2. **Jalankan server Reverb** (terpisah dari `php artisan serve`):
   ```bash
   php artisan reverb:start
   ```

3. **Copy `routes/channels.php`** dari skeleton ini ke project-mu (berisi
   otorisasi siapa yang boleh "dengar" tiap channel privat).

4. **Sisi Next.js** butuh **Laravel Echo** + **pusher-js** (Reverb kompatibel
   protokol Pusher):
   ```bash
   npm install laravel-echo pusher-js
   ```
   ```js
   import Echo from 'laravel-echo';
   import Pusher from 'pusher-js';

   window.Pusher = Pusher;
   window.Echo = new Echo({
       broadcaster: 'reverb',
       key: process.env.NEXT_PUBLIC_REVERB_APP_KEY,
       wsHost: process.env.NEXT_PUBLIC_REVERB_HOST,
       wsPort: process.env.NEXT_PUBLIC_REVERB_PORT,
       forceTLS: false,
       authEndpoint: 'http://localhost:8000/broadcasting/auth',
       auth: { headers: { Authorization: `Bearer ${token}` } }, // token Sanctum
   });

   // Dengar pesan baru di satu percakapan
   Echo.private(`conversation.${conversationId}`)
       .listen('.message.sent', (e) => console.log(e));

   // Dengar notifikasi pribadi (otomatis dari Laravel Notification)
   Echo.private(`App.Models.User.${userId}`)
       .notification((notification) => console.log(notification));
   ```

5. **Jalankan queue worker** -- notifikasi (`ShouldQueue`) tidak terkirim
   kalau worker tidak jalan:
   ```bash
   php artisan queue:work
   ```

## Yang Baru Ditambahkan Batch Ini

- Chat **selalu terikat ke satu tugas**, dibuat otomatis saat tugas diklaim
  (`TaskClaimService::claim()`) -- bukan chat bebas tanpa konteks.
- Notifikasi tugas baru & perubahan status terkirim lewat 2 channel sekaligus:
  `database` (bisa dilihat lewat `GET /notifications`) dan `broadcast`
  (real-time via Reverb).
- Endpoint baru: `GET/POST /conversations`, `GET /conversations/{id}`,
  `POST /conversations/{id}/messages`, `GET /notifications`,
  `PATCH /notifications/{id}/read`, `PATCH /notifications/read-all`.

---

## Update Batch "Payment Finalization" (Midtrans Snap API + Signature Verification)

**Temuan penting saat pengerjaan batch ini:** per 28 Oktober 2026, Midtrans
memisahkan kunci verifikasi signature webhook dari Server Key menjadi
**Signature Secret Key** tersendiri. Banyak tutorial/contoh kode lama di
internet masih memakai Server Key untuk ini -- kalau kamu contek tutorial
lama, verifikasimu akan SELALU GAGAL karena pakai key yang salah.

Langkah integrasi:

1. **Daftar akun Midtrans Sandbox** di https://dashboard.sandbox.midtrans.com,
   ambil 3 kunci dari menu *Settings > Access Keys*: Server Key, Client Key,
   dan **Signature Secret Key** (yang terakhir ini terpisah, jangan sampai
   salah ambil Server Key).

2. **Gabungkan `config_midtrans_snippet.php`** ke dalam `config/services.php`
   project-mu, dan isi `.env`:
   ```
   MIDTRANS_SERVER_KEY=SB-Mid-server-xxxxx
   MIDTRANS_CLIENT_KEY=SB-Mid-client-xxxxx
   MIDTRANS_SIGNATURE_SECRET_KEY=xxxxx
   MIDTRANS_IS_PRODUCTION=false
   ```

3. **Set URL webhook** di dashboard Midtrans (*Settings > Configuration >
   Payment Notification URL*) ke `https://domainmu.com/api/v1/payments/webhook`.
   Untuk testing lokal, pakai ngrok/expose supaya Midtrans sandbox bisa
   menjangkau localhost-mu.

4. **Alur lengkap:** `POST /tasks/{id}/payments` sekarang mengembalikan
   `snap_token` asli dari Midtrans -> frontend Next.js pakai Snap.js
   (`snap.pay(snapToken)`) untuk menampilkan popup pembayaran -> begitu
   dibayar, Midtrans mengirim webhook ke `/payments/webhook` -> signature
   diverifikasi pakai Signature Secret Key -> kalau valid & status sukses,
   dana masuk status `held` (escrow).

5. **Retry pembayaran didukung** -- relasi `Task::payment()` sekarang
   `latestOfMany()`, jadi kalau percobaan bayar pertama gagal/expired, user
   bisa coba lagi dan sistem otomatis pakai payment attempt yang terbaru.

6. **Keputusan yang perlu kamu tinjau:** saat signature tidak valid, webhook
   saat ini membalas HTTP 403 (supaya kegagalan terlihat jelas saat testing).
   Sebagian panduan Midtrans menyarankan tetap balas 200 agar Midtrans tidak
   retry terus-menerus untuk request yang memang mencurigakan -- pertimbangkan
   ini kalau nanti produksi.

---

## Yang Masih Perlu Kamu Lengkapi (ditandai `// TODO` di kode)

- **Integrasi Midtrans Snap API** (`PaymentService::initiatePayment`,
  `handleMidtransWebhook` -- terutama **verifikasi signature_key**, jangan
  skip ini, krusial untuk keamanan NFR-01/NFR-05).
- **Channel notifikasi real-time** (`NotificationDispatchService` --
  disarankan pakai Laravel Reverb sesuai rekomendasi arsitektur sebelumnya).
- **Listener verifikasi email kampus** agar `campus_verified` otomatis
  `true` setelah user klik link verifikasi.
- **ML Service (Python/FastAPI)** -- skeleton ini mengasumsikan ML Service
  sudah menyediakan endpoint `/classify`, `/predict-price`,
  `/predict-trust-score`, `/sentiment-check`. Backend akan otomatis
  fallback ke logic rule-based jika service ini belum ada/down, jadi kamu
  bisa test alur backend dulu sebelum ML Service selesai dibuat.

## Peta FR/NFR -> File

| Kebutuhan | File Utama |
|---|---|
| FR-14 (atomic claim) | `app/Services/TaskClaimService.php` |
| FR-18 (verifikasi radius lokasi) | `TaskClaimService::markDelivered()` |
| FR-09/10 (saran harga) | `app/Services/PricingService.php` |
| FR-25/26 (trust score + cold start) | `app/Services/TrustScoreService.php` |
| FR-37/38 (integrasi ML + fallback) | `app/Services/MLClientService.php` |
| FR-19/20/21 (escrow) | `app/Services/PaymentService.php` |
| FR-15 (notifikasi prioritas) | `app/Services/NotificationDispatchService.php` |
| NFR-04 (RBAC) | `app/Policies/*`, `app/Http/Middleware/*` |
| NFR-06 (anti race condition) | `TaskClaimService::claim()` (lockForUpdate + transaction) |
| NFR-07 (audit log) | `app/Models/AuditLog.php`, dipanggil di tiap controller aksi sensitif |
