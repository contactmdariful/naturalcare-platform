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
        Schema::create('pathao_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('enabled')->nullable()->default(false);
            $table->text('mode')->nullable()->default('sandbox');
            $table->text('client_id')->nullable();
            $table->text('client_secret')->nullable();
            $table->text('username')->nullable();
            $table->text('password')->nullable();
            $table->text('store_id')->nullable();
            $table->text('manual_store_id')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->text('sender_name')->nullable();
            $table->text('sender_phone')->nullable();
            $table->text('pickup_address')->nullable();
            $table->decimal('default_item_weight', 20, 6)->nullable()->default(0.5);
            $table->integer('default_item_type')->nullable()->default(1);
            $table->integer('default_delivery_type')->nullable()->default(48);
            $table->text('default_special_instruction')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->dateTime('token_expires_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pathao_settings');
    }
};
