<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disputes', function (Blueprint $table) {
            // Persentase dana untuk runner saat resolusi "split" (1-99).
            $table->unsignedTinyInteger('split_runner_percent')->nullable()->after('resolution');
        });
    }

    public function down(): void
    {
        Schema::table('disputes', function (Blueprint $table) {
            $table->dropColumn('split_runner_percent');
        });
    }
};