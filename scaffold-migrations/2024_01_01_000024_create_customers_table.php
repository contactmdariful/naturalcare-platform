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
        Schema::create('customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('name');
            $table->string('phone', 20);
            $table->text('address')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->integer('total_deliveries')->nullable()->default(0);
            $table->integer('successful_deliveries')->nullable()->default(0);
            $table->integer('failed_deliveries')->nullable()->default(0);
            $table->integer('cancelled_orders')->nullable()->default(0);
            $table->integer('successful_orders')->nullable()->default(0);
            $table->longText('notes')->nullable();
            $table->text('ip_address')->nullable();
            $table->integer('returned_orders')->nullable()->default(0);
            $table->integer('total_orders')->nullable()->default(0);
            $table->boolean('is_blocked')->default(false);
            $table->text('blocked_reason')->nullable();
            $table->timestamp('blocked_at', 6)->nullable();
            $table->integer('risk_score')->default(0);
            $table->text('last_device_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamp('deleted_at', 6)->nullable();
            $table->unique(['phone']);
            $table->index(['is_deleted']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
