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
        Schema::create('call_click_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('visitor_id')->nullable();
            $table->text('phone')->nullable();
            $table->text('page_path')->nullable();
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->string('session_id', 64)->nullable();
            $table->text('event_id')->nullable();
            $table->text('phone_number')->nullable();
            $table->string('normalized_phone', 20)->nullable();
            $table->text('landing_page_slug')->nullable();
            $table->text('product_slug')->nullable();
            $table->uuid('product_id')->nullable();
            $table->text('button_location')->nullable();
            $table->text('fbclid')->nullable();
            $table->text('fbc')->nullable();
            $table->text('fbp')->nullable();
            $table->text('utm_source')->nullable();
            $table->text('utm_medium')->nullable();
            $table->text('utm_campaign')->nullable();
            $table->text('utm_content')->nullable();
            $table->text('utm_term')->nullable();
            $table->text('campaign_id')->nullable();
            $table->text('adset_id')->nullable();
            $table->text('ad_id')->nullable();
            $table->text('event_source_url')->nullable();
            $table->text('user_agent')->nullable();
            $table->text('ip_address')->nullable();
            $table->boolean('meta_contact_sent')->nullable();
            $table->json('meta_response')->nullable();
            $table->longText('error_message')->nullable();
            $table->timestamp('clicked_at', 6)->useCurrent();
            $table->index(['normalized_phone', 'clicked_at']);
            $table->index(['session_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('call_click_events');
    }
};
