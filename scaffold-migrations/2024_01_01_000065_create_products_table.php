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
        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('name_en');
            $table->text('name_bn')->nullable();
            $table->string('slug', 150);
            $table->string('sku', 100)->nullable();
            $table->longText('description_en')->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->integer('stock_quantity')->default(0);
            $table->text('image_url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->longText('description_bn')->nullable();
            $table->text('short_description')->nullable();
            $table->decimal('compare_price', 12, 2)->nullable();
            $table->decimal('cost_price', 12, 2)->nullable()->default(0);
            $table->integer('low_stock_threshold')->nullable()->default(5);
            $table->decimal('weight', 10, 2)->nullable();
            $table->text('thumbnail_url')->nullable();
            $table->text('brand')->nullable();
            $table->boolean('is_featured')->nullable()->default(false);
            $table->integer('display_order')->nullable()->default(0);
            $table->text('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->text('meta_keywords')->nullable();
            $table->boolean('free_shipping')->nullable()->default(false);
            $table->json('metadata')->nullable()->default('{}');
            $table->text('video_url')->nullable();
            $table->uuid('brand_id')->nullable();
            $table->text('name')->nullable();
            $table->text('title')->nullable();
            $table->longText('content')->nullable();
            $table->boolean('is_landing_product')->nullable()->default(false);
            $table->unique(['sku']);
            $table->unique(['slug']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
