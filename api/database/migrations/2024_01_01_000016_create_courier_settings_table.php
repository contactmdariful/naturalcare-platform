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
        Schema::create('courier_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('enabled')->nullable()->default(false);
            $table->text('default_provider')->nullable();
            $table->boolean('auto_create_on_confirm')->nullable()->default(false);
            $table->boolean('manual_create_enabled')->nullable()->default(true);
            $table->decimal('default_weight', 10, 2)->nullable()->default(0.5);
            $table->integer('default_item_type')->nullable()->default(1);
            $table->integer('default_delivery_type')->nullable()->default(1);
            $table->text('default_special_instruction')->nullable();
            $table->text('sender_name')->nullable();
            $table->text('sender_phone')->nullable();
            $table->text('pickup_address')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('courier_settings');
    }
};
