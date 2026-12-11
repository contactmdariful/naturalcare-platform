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
        Schema::create('courier_webhooks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('courier_code');
            $table->text('event_type')->nullable();
            $table->json('payload')->nullable();
            $table->text('status')->nullable()->default('received');
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('courier_webhooks');
    }
};
