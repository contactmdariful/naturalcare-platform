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
        Schema::create('branding', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('site_name')->nullable();
            $table->text('site_name_bn')->nullable();
            $table->text('logo_url')->nullable();
            $table->text('favicon_url')->nullable();
            $table->text('primary_color')->nullable();
            $table->text('secondary_color')->nullable();
            $table->text('accent_color')->nullable();
            $table->text('contact_phone')->nullable();
            $table->text('contact_email')->nullable();
            $table->text('whatsapp_number')->nullable();
            $table->text('facebook_url')->nullable();
            $table->text('address')->nullable();
            $table->text('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->text('meta_keywords')->nullable();
            $table->text('og_image_url')->nullable();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->text('site_title')->nullable()->default('Natural Care');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('branding');
    }
};
