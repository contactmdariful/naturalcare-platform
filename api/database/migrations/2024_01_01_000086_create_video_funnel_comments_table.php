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
        Schema::create('video_funnel_comments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('funnel_id');
            $table->text('name');
            $table->longText('body');
            $table->text('avatar')->nullable();
            $table->text('avatar_mime')->nullable();
            $table->string('status', 50)->default('pending'); // empty table at migration time; bounded for the index
            $table->string('ip_hash', 64)->nullable();
            $table->text('device_id')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->timestamp('reviewed_at', 6)->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->index(['funnel_id', 'status', 'created_at']);
            $table->index(['ip_hash', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('video_funnel_comments');
    }
};
