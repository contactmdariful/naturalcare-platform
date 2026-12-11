<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('customer_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('device_id', 64);
            $table->string('phone', 20);
            $table->uuid('customer_id')->nullable();
            $table->integer('order_count')->default(0);
            $table->boolean('is_blocked')->default(false);
            $table->timestamp('first_seen_at', 6)->useCurrent();
            $table->timestamp('last_seen_at', 6)->useCurrent();
            $table->timestamp('last_order_at', 6)->nullable();
            $table->index(['device_id']);
            $table->unique(['device_id', 'phone']);
            $table->index(['phone']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_devices');
    }
};
