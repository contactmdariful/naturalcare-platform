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
        Schema::create('sms_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('phone');
            $table->text('message');
            $table->text('template_name')->nullable();
            $table->text('provider')->nullable()->default('bulksmsbd');
            $table->text('status')->default('pending');
            $table->longText('response')->nullable();
            $table->decimal('cost', 10, 4)->nullable();
            $table->uuid('order_id')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->text('type')->nullable();
            $table->text('template')->nullable();
            $table->string('order_number', 50)->nullable();
            $table->string('phone_number', 20)->nullable();
            $table->text('event_key')->nullable();
            $table->integer('retry_count')->nullable()->default(0);
            $table->longText('error')->nullable();
            $table->timestamp('last_retry_at', 6)->nullable();
            $table->json('metadata')->nullable();
            $table->longText('error_message')->nullable();
            $table->timestamp('sent_at', 6)->nullable();
            $table->json('provider_response')->nullable();
            $table->index(['created_at']);
            $table->index(['order_number']);
            $table->index(['phone_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sms_logs');
    }
};
