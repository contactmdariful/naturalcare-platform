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
        Schema::create('pathao_webhook_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->json('payload')->nullable();
            $table->text('status')->nullable()->default('received');
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->text('event')->nullable();
            $table->boolean('verified')->nullable()->default(false);
            $table->boolean('processed')->nullable()->default(false);
            $table->json('headers')->nullable();
            $table->text('consignment_id')->nullable();
            $table->longText('error')->nullable();
            $table->index(['created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pathao_webhook_logs');
    }
};
