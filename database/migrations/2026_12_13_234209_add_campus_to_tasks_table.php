<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            // ketintang | lidah_wetan | magetan. Nullable hanya untuk tugas lama;
            // tugas baru wajib mengisinya (divalidasi di StoreTaskRequest).
            $table->string('campus', 20)->nullable()->after('category')->index();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropIndex(['campus']);
            $table->dropColumn('campus');
        });
    }
};