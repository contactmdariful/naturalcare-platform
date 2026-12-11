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
        Schema::create('courier_api_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('provider');
            $table->text('action');
            $table->integer('status_code')->nullable();
            $table->boolean('success')->nullable()->default(true);
            $table->longText('error_message')->nullable();
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('courier_api_logs');
    }
};
