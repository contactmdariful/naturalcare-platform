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
        Schema::create('tracking_visitors', function (Blueprint $table) {
            $table->string('visitor_id', 64)->primary();
            $table->text('device_id')->nullable();
            $table->string('phone', 20)->nullable();
            $table->uuid('customer_id')->nullable();
            $table->timestamp('first_seen_at', 6)->useCurrent();
            $table->timestamp('last_seen_at', 6)->useCurrent();
            $table->json('first_touch')->default('{}');
            $table->json('last_touch')->default('{}');
            $table->integer('session_count')->default(0);
            $table->json('traits')->default('{}');
            $table->timestamp('created_at', 6)->useCurrent();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->index(['phone']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracking_visitors');
    }
};
