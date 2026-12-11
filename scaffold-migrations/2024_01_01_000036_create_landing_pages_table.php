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
        Schema::create('landing_pages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 150);
            $table->text('title');
            $table->boolean('is_active')->nullable()->default(true);
            $table->json('content')->nullable()->default('{}');
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->uuid('product_id')->nullable();
            $table->json('theme_config')->nullable()->default('{}');
            $table->text('template')->default('default');
            $table->text('status')->default('published');
            $table->text('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->unique(['slug']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('landing_pages');
    }
};
