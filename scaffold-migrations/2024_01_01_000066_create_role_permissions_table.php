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
        Schema::create('role_permissions', function (Blueprint $table) {
            // role: allowed values (app_role enum) - super_admin, admin, manager, support, technical, staff
            $table->uuid('id')->primary();
            $table->string('role', 50);
            $table->string('permission_key', 150);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->unique(['role', 'permission_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('role_permissions');
    }
};
