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
        Schema::create('webhook_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('source')->nullable()->default('courier');
            $table->text('event_type')->nullable();
            $table->json('payload');
            $table->json('headers')->nullable();
            $table->text('status')->default('pending');
            $table->longText('response')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->longText('processing_result')->nullable();
            $table->text('courier_code')->nullable();
            $table->uuid('order_id')->nullable();
            $table->text('order_number')->nullable();
            $table->text('status_received')->nullable();
            $table->text('status_mapped')->nullable();
            $table->longText('error_message')->nullable();
            $table->json('request_headers')->nullable();
            $table->json('request_payload')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamp('processed_at', 6)->nullable();
            $table->text('ip_address')->nullable();
            $table->json('response_sent')->nullable();
            $table->index(['created_at']);
            $table->index(['order_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('webhook_logs');
    }
};
