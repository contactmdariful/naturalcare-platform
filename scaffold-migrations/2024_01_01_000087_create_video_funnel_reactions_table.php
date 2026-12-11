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
        Schema::create('video_funnel_reactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('funnel_id');
            $table->string('kind', 20);
            $table->text('device_id');
            $table->string('ip_hash', 64)->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['funnel_id', 'kind']);
            $table->index(['ip_hash', 'kind', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('video_funnel_reactions');
    }
};
