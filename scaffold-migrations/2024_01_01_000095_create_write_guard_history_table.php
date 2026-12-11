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
        Schema::create('write_guard_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('enabled');
            $table->text('reason');
            $table->uuid('actor_id')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('write_guard_history');
    }
};
