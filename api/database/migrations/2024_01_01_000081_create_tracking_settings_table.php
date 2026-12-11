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
        Schema::create('tracking_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('tracking_enabled')->nullable()->default(true);
            $table->boolean('browser_tracking_enabled')->nullable()->default(true);
            $table->boolean('server_tracking_enabled')->nullable()->default(true);
            $table->boolean('consent_mode_enabled')->nullable()->default(false);
            $table->boolean('debug_mode_enabled')->nullable()->default(false);
            $table->boolean('event_logging_enabled')->nullable()->default(true);
            $table->boolean('exclude_admin_users')->nullable()->default(true);
            $table->boolean('exclude_localhost')->nullable()->default(true);
            $table->boolean('fire_once_per_session')->nullable()->default(false);
            $table->integer('scroll_depth_threshold')->nullable()->default(50);
            $table->integer('time_on_page_threshold')->nullable()->default(30);
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracking_settings');
    }
};
