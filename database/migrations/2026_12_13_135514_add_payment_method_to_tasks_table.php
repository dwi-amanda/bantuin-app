<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            // midtrans (escrow) | cash (bayar langsung ke pelaksana)
            $table->string('payment_method', 20)->default('midtrans')->after('final_price');

            // Waktu terakhir klaim dilepas; dipakai agar tugas yang dikembalikan
            // ke daftar tidak langsung di-expire oleh ExpireUnclaimedTasksJob.
            $table->timestamp('last_released_at')->nullable()->after('claimed_at');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['payment_method', 'last_released_at']);
        });
    }
};