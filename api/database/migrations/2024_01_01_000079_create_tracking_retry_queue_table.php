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
        Schema::create('tracking_retry_queue', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('event_type');
            $table->json('payload')->nullable();
            $table->integer('attempts')->nullable()->default(0);
            $table->longText('last_error')->nullable();
            $table->text('status')->nullable()->default('pending');
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracking_retry_queue');
    }
};
