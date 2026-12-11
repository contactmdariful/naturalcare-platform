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
        Schema::create('order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id');
            $table->uuid('product_id')->nullable();
            $table->text('product_name');
            $table->text('product_image')->nullable();
            $table->decimal('product_price', 12, 2)->default(0);
            $table->integer('quantity')->default(1);
            $table->decimal('total', 12, 2)->default(0);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->uuid('variant_id')->nullable();
            $table->decimal('cost_price', 12, 2)->nullable()->default(0);
            $table->json('metadata')->nullable()->default('{}');
            $table->text('color')->nullable();
            $table->text('size')->nullable();
            $table->integer('delivered_quantity')->nullable();
            $table->integer('returned_quantity')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
