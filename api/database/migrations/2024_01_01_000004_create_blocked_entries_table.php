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
        Schema::create('blocked_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 50);
            $table->string('value', 255); // empty table at migration time; bounded for the (type,value) unique index
            $table->text('reason')->nullable();
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->timestamp('expires_at', 6)->nullable();
            $table->uuid('order_id')->nullable();
            $table->uuid('created_by')->nullable();
            $table->unique(['type', 'value']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('blocked_entries');
    }
};
