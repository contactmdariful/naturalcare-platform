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
        Schema::create('pathao_shipments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id')->nullable();
            $table->string('pathao_consignment_id', 100);
            $table->text('pathao_status')->nullable();
            $table->text('delivery_status')->nullable();
            $table->text('tracking_code')->nullable();
            $table->longText('last_error')->nullable();
            $table->text('mode')->nullable()->default('sandbox');
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->unique(['pathao_consignment_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pathao_shipments');
    }
};
