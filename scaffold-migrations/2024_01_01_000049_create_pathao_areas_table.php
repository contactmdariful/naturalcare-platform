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
        Schema::create('pathao_areas', function (Blueprint $table) {
            $table->integer('area_id')->primary();
            $table->integer('zone_id')->nullable();
            $table->text('area_name');
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->integer('pathao_area_id')->nullable();
            $table->boolean('home_delivery_available')->nullable()->default(true);
            $table->integer('pathao_zone_id')->nullable();
            $table->json('raw_data')->nullable();
            $table->timestamp('synced_at', 6)->nullable();
            $table->boolean('pickup_available')->nullable()->default(true);
            $table->unique(['pathao_area_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pathao_areas');
    }
};
