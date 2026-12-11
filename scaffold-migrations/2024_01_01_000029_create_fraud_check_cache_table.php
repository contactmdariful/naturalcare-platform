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
        Schema::create('fraud_check_cache', function (Blueprint $table) {
            $table->string('phone', 20)->primary();
            $table->integer('rating')->nullable()->default(0);
            $table->integer('total_deliveries')->nullable()->default(0);
            $table->integer('successful_deliveries')->nullable()->default(0);
            $table->integer('failed_deliveries')->nullable()->default(0);
            $table->timestamp('updated_at', 6)->nullable()->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fraud_check_cache');
    }
};
