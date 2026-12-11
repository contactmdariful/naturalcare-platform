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
        Schema::create('courier_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('courier_id')->nullable();
            $table->uuid('order_id')->nullable();
            $table->text('action');
            $table->text('status')->nullable();
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->longText('error_message')->nullable();
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->text('provider')->nullable();
            $table->boolean('success')->nullable()->default(true);
            $table->integer('status_code')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('courier_logs');
    }
};
