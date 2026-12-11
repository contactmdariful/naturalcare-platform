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
        Schema::create('spin_funnel_results', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('funnel_id');
            $table->string('visitor_hash', 64);
            $table->decimal('original_price', 12, 2);
            $table->decimal('offer_price', 12, 2);
            $table->integer('wheel_result');
            $table->timestamp('created_at', 6)->useCurrent();
            $table->uuid('product_id');
            $table->unique(['funnel_id', 'visitor_hash']);
            $table->index(['product_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('spin_funnel_results');
    }
};
