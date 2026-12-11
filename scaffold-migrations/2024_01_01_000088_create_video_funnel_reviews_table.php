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
        Schema::create('video_funnel_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('customer_name');
            $table->text('comment');
            $table->text('avatar_path')->nullable();
            $table->text('avatar_url')->nullable();
            $table->text('source')->default('facebook');
            $table->boolean('is_active')->default(true);
            $table->integer('display_order')->default(0);
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->index(['is_active', 'display_order', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('video_funnel_reviews');
    }
};
