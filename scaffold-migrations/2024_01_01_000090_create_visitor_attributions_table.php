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
        Schema::create('visitor_attributions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('visitor_id')->nullable();
            $table->text('utm_source')->nullable();
            $table->text('utm_medium')->nullable();
            $table->text('utm_campaign')->nullable();
            $table->text('utm_content')->nullable();
            $table->text('utm_term')->nullable();
            $table->text('fbclid')->nullable();
            $table->text('gclid')->nullable();
            $table->text('referring_domain')->nullable();
            $table->text('landing_page')->nullable();
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->string('session_id', 64)->nullable();
            $table->string('customer_phone', 20)->nullable();
            $table->text('fbp')->nullable();
            $table->text('fbc')->nullable();
            $table->text('landing_page_url')->nullable();
            $table->text('landing_page_slug')->nullable();
            $table->text('event_source_url')->nullable();
            $table->uuid('product_id')->nullable();
            $table->text('product_slug')->nullable();
            $table->text('product_name')->nullable();
            $table->text('campaign_id')->nullable();
            $table->text('adset_id')->nullable();
            $table->text('ad_id')->nullable();
            $table->text('referrer')->nullable();
            $table->text('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->text('device_type')->nullable();
            $table->boolean('call_clicked')->default(false);
            $table->timestamp('call_clicked_at', 6)->nullable();
            $table->text('clicked_phone_number')->nullable();
            $table->text('call_button_location')->nullable();
            $table->text('last_call_button_location')->nullable();
            $table->boolean('whatsapp_clicked')->default(false);
            $table->timestamp('whatsapp_clicked_at', 6)->nullable();
            $table->text('clicked_whatsapp_number')->nullable();
            $table->text('whatsapp_button_location')->nullable();
            $table->text('last_whatsapp_button_location')->nullable();
            $table->timestamp('first_seen_at', 6)->useCurrent();
            $table->timestamp('last_seen_at', 6)->useCurrent();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->unique(['visitor_id']);
            $table->index(['call_clicked_at']);
            $table->index(['customer_phone', 'last_seen_at']);
            $table->unique(['session_id']);
            $table->index(['whatsapp_clicked_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('visitor_attributions');
    }
};
