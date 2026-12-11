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
        Schema::create('video_funnels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 150);
            $table->text('title');
            $table->uuid('product_id');
            $table->text('status')->default('draft');
            $table->boolean('is_active')->default(false);
            $table->text('youtube_url')->nullable();
            $table->text('youtube_id')->nullable();
            $table->json('content')->default('{}');
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->unique(['slug']);
            $table->index(['product_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('video_funnels');
    }
};
