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
        Schema::create('tracking_sessions', function (Blueprint $table) {
            $table->string('session_id', 64)->primary();
            $table->string('visitor_id', 64);
            $table->timestamp('started_at', 6)->useCurrent();
            $table->timestamp('last_activity_at', 6)->useCurrent();
            $table->text('landing_page')->nullable();
            $table->text('referrer')->nullable();
            $table->text('utm_source')->nullable();
            $table->text('utm_medium')->nullable();
            $table->text('utm_campaign')->nullable();
            $table->text('utm_content')->nullable();
            $table->text('utm_term')->nullable();
            $table->text('utm_id')->nullable();
            $table->text('fbclid')->nullable();
            $table->text('ttclid')->nullable();
            $table->text('gclid')->nullable();
            $table->text('fbp')->nullable();
            $table->text('fbc')->nullable();
            $table->text('ttp')->nullable();
            $table->text('channel')->nullable();
            $table->text('user_agent')->nullable();
            $table->text('device_type')->nullable();
            $table->text('ip_address')->nullable();
            $table->integer('event_count')->default(0);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->index(['visitor_id', 'started_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracking_sessions');
    }
};
