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
        Schema::create('otp_audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('phone', 20);
            $table->text('action');
            $table->text('outcome');
            $table->text('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->index(['created_at']);
            $table->index(['phone']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('otp_audit_logs');
    }
};
