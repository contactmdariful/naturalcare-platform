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
        Schema::create('tracking_event_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('event_name');
            $table->string('event_id', 150)->nullable(); // verified against live data: max 70 chars
            $table->text('platform');
            $table->text('source')->nullable()->default('browser');
            $table->text('status')->nullable()->default('pending');
            $table->json('payload_preview')->nullable();
            $table->json('response_preview')->nullable();
            $table->longText('error_message')->nullable();
            $table->uuid('order_id')->nullable();
            $table->text('request_id')->nullable();
            $table->integer('attempt')->nullable()->default(1);
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->index(['event_id']);
            $table->index(['order_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracking_event_logs');
    }
};
