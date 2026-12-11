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
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('name');
            $table->string('slug', 150);
            $table->longText('description')->nullable();
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->text('name_en')->nullable();
            $table->boolean('is_active')->nullable()->default(true);
            $table->boolean('is_recurring')->nullable()->default(false);
            $table->unique(['slug']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('expense_categories');
    }
};
