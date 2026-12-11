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
        Schema::create('courier_provider_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 50);
            $table->boolean('enabled')->nullable()->default(false);
            $table->text('mode')->nullable()->default('sandbox');
            $table->text('base_url')->nullable();
            $table->json('settings')->nullable()->default('{}');
            $table->json('credentials')->nullable()->default('{}');
            $table->text('status')->nullable();
            $table->timestamp('updated_at', 6)->nullable()->useCurrent();
            $table->unique(['provider']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('courier_provider_settings');
    }
};
