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
        Schema::create('tracking_event_queue', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('event_name');
            $table->string('event_id', 64);
            $table->string('platform', 50);
            $table->json('payload');
            $table->integer('attempts')->nullable()->default(0);
            $table->integer('max_attempts')->nullable()->default(5);
            $table->string('status', 50)->nullable()->default('pending');
            $table->longText('last_error')->nullable();
            $table->json('last_response')->nullable();
            $table->dateTime('next_retry_at', 6)->nullable();
            $table->uuid('order_id')->nullable();
            $table->text('actor')->nullable();
            $table->text('visitor_id')->nullable();
            $table->text('session_id')->nullable();
            $table->dateTime('locked_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->index(['status', 'next_retry_at']);
            $table->unique(['platform', 'event_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracking_event_queue');
    }
};
