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
        Schema::create('pathao_cities', function (Blueprint $table) {
            $table->integer('city_id')->primary();
            $table->text('city_name');
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->integer('pathao_city_id')->nullable();
            $table->boolean('is_active')->nullable()->default(true);
            $table->json('raw_data')->nullable();
            $table->timestamp('synced_at', 6)->nullable();
            $table->unique(['pathao_city_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pathao_cities');
    }
};
