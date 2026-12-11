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
        Schema::create('tracking_touchpoints', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('visitor_id', 64);
            $table->string('session_id', 64)->nullable();
            $table->text('event_name');
            $table->string('event_id', 64)->nullable();
            $table->text('channel')->nullable();
            $table->text('source')->nullable();
            $table->text('medium')->nullable();
            $table->text('campaign')->nullable();
            $table->longText('content')->nullable();
            $table->text('term')->nullable();
            $table->text('click_id')->nullable();
            $table->text('click_id_type')->nullable();
            $table->text('page_url')->nullable();
            $table->json('properties')->default('{}');
            $table->timestamp('occurred_at', 6)->useCurrent();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->unique(['event_id']);
            $table->index(['visitor_id', 'occurred_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracking_touchpoints');
    }
};
