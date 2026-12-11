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
        Schema::create('order_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('phone')->nullable();
            $table->text('device_id')->nullable();
            $table->text('ip_address')->nullable();
            $table->text('outcome')->default('attempt');
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['device_id', 'created_at']);
            $table->index(['phone', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_attempts');
    }
};
