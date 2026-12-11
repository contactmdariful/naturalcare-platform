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
        Schema::create('pathao_location_mappings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('district_name');
            $table->text('area_name')->nullable();
            $table->integer('pathao_city_id');
            $table->integer('pathao_zone_id');
            $table->integer('pathao_area_id')->nullable();
            $table->text('city_name')->nullable();
            $table->text('zone_name')->nullable();
            $table->text('pathao_city_name')->nullable();
            $table->text('pathao_zone_name')->nullable();
            $table->text('pathao_area_name')->nullable();
            $table->text('district_id')->nullable();
            $table->text('zone_id')->nullable();
            $table->text('area_id')->nullable();
            $table->text('thana_upazila_name')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pathao_location_mappings');
    }
};
