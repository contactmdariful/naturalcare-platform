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
        Schema::create('customer_otps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('phone', 20);
            $table->text('otp_code');
            $table->timestamp('expires_at', 6);
            $table->timestamp('verified_at', 6)->nullable();
            $table->integer('attempts')->nullable()->default(0);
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
        Schema::dropIfExists('customer_otps');
    }
};
