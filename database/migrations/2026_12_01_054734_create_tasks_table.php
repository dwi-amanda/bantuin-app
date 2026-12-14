<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('runner_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('title');
            $table->text('description');
            $table->string('category')->nullable();
            $table->string('category_source')->default('manual'); // 'ml' | 'manual'
            $table->string('urgency')->default('normal');         // low | normal | high

            $table->decimal('suggested_price', 10, 2)->nullable();
            $table->decimal('final_price', 10, 2);

            $table->decimal('pickup_lat', 10, 7);
            $table->decimal('pickup_lng', 10, 7);
            $table->string('pickup_label')->nullable();
            $table->decimal('dropoff_lat', 10, 7)->nullable();
            $table->decimal('dropoff_lng', 10, 7)->nullable();
            $table->string('dropoff_label')->nullable();

            $table->timestamp('deadline_at')->nullable();
            $table->string('status')->default('pending');
            // pending | claimed | in_progress | delivered | confirmed | disputed | expired | cancelled

            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->decimal('delivered_lat', 10, 7)->nullable();
            $table->decimal('delivered_lng', 10, 7)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'category']);
            $table->index(['pickup_lat', 'pickup_lng']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
