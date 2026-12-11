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
        Schema::create('write_guard_config', function (Blueprint $table) {
            $table->integer('id')->default(1)->primary();
            $table->boolean('enabled')->default(false);
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->uuid('updated_by')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('write_guard_config');
    }
};
