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
        Schema::create('footer_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->longText('about_text')->nullable();
            $table->text('copyright_text')->nullable();
            $table->json('payment_icons')->nullable()->default('[]');
            $table->json('social_links')->nullable()->default('{}');
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->longText('about_text_en')->nullable();
            $table->text('copyright_text_en')->nullable();
            $table->text('facebook_url')->nullable();
            $table->text('instagram_url')->nullable();
            $table->text('tiktok_url')->nullable();
            $table->text('youtube_url')->nullable();
            $table->text('whatsapp_number')->nullable();
            $table->longText('whatsapp_message')->nullable();
            $table->text('payment_methods')->nullable();
            $table->text('contact_phone')->nullable();
            $table->text('contact_email')->nullable();
            $table->text('contact_address')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('footer_settings');
    }
};
