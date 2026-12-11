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
        Schema::create('tracking_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('kind');
            $table->text('severity')->nullable()->default('info');
            $table->text('message');
            $table->json('details')->nullable();
            $table->uuid('order_id')->nullable();
            $table->text('event_name')->nullable();
            $table->text('event_id')->nullable();
            $table->text('source')->nullable();
            $table->boolean('is_resolved')->nullable()->default(false);
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->index(['is_resolved']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracking_alerts');
    }
};
