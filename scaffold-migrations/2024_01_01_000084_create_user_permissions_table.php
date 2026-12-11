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
        Schema::create('user_permissions', function (Blueprint $table) {
            // override_type: allowed values (permission_override enum) - grant, revoke
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('permission_key', 150);
            $table->string('override_type', 50);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->unique(['user_id', 'permission_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_permissions');
    }
};
