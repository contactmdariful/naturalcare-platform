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
        Schema::create('income_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('name');
            $table->longText('description')->nullable();
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->text('name_en')->nullable();
            $table->boolean('is_active')->nullable()->default(true);
            $table->boolean('is_recurring')->nullable()->default(false);
            $table->text('slug')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('income_categories');
    }
};
