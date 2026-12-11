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
        Schema::create('incomplete_checkout_audit', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('checkout_id');
            $table->text('field');
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->text('reason')->nullable();
            $table->text('source')->default('edit');
            $table->uuid('actor_id')->nullable();
            $table->text('actor_name')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['checkout_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('incomplete_checkout_audit');
    }
};
