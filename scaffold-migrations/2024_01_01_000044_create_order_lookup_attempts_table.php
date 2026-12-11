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
        Schema::create('order_lookup_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('token_hash', 64)->nullable();
            $table->string('client_ip', 45)->nullable();
            $table->boolean('success')->default(false);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['client_ip', 'created_at']);
            $table->index(['token_hash', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_lookup_attempts');
    }
};
