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
        Schema::create('fraud_check_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('phone')->nullable();
            $table->text('customer_type')->nullable();
            $table->decimal('success_rate', 20, 6)->nullable();
            $table->decimal('threshold', 20, 6)->nullable();
            $table->integer('total_orders')->nullable();
            $table->integer('delivered_orders')->nullable();
            $table->text('action_taken')->nullable();
            $table->text('blocked_reason')->nullable();
            $table->boolean('advance_required')->nullable();
            $table->decimal('advance_amount', 20, 6)->nullable();
            $table->boolean('otp_required')->nullable();
            $table->boolean('otp_satisfied')->nullable();
            $table->uuid('order_id')->nullable();
            $table->text('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->json('metadata')->nullable()->default('{}');
            $table->timestamp('created_at', 6)->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fraud_check_logs');
    }
};
