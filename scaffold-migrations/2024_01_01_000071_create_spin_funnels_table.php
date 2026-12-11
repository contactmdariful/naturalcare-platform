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
        Schema::create('spin_funnels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 150);
            $table->text('title');
            $table->uuid('product_id');
            $table->decimal('original_price', 12, 2)->default(6000);
            $table->decimal('offer_price', 12, 2)->default(2250);
            $table->integer('wheel_result')->default(60);
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->json('content')->default('{}');
            $table->unique(['slug']);
            $table->index(['product_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('spin_funnels');
    }
};
