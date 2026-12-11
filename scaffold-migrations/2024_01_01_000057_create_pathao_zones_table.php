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
        Schema::create('pathao_zones', function (Blueprint $table) {
            $table->integer('zone_id')->primary();
            $table->integer('city_id')->nullable();
            $table->text('zone_name');
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->integer('pathao_zone_id')->nullable();
            $table->boolean('is_active')->nullable()->default(true);
            $table->integer('pathao_city_id')->nullable();
            $table->json('raw_data')->nullable();
            $table->timestamp('synced_at', 6)->nullable();
            $table->unique(['pathao_zone_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pathao_zones');
    }
};
