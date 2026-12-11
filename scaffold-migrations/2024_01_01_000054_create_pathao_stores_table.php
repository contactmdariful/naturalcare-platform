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
        Schema::create('pathao_stores', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->integer('store_id');
            $table->text('store_name');
            $table->text('store_address')->nullable();
            $table->boolean('is_active')->nullable()->default(true);
            $table->string('mode', 20)->nullable()->default('sandbox');
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->unique(['store_id', 'mode']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pathao_stores');
    }
};
