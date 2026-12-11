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
        Schema::create('capi_dedupe', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id');
            $table->string('event_name', 100);
            $table->string('action_source', 100);
            $table->string('provider', 50);
            $table->timestamp('sent_at', 6)->useCurrent();
            $table->unique(['order_id', 'event_name', 'action_source', 'provider']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('capi_dedupe');
    }
};
