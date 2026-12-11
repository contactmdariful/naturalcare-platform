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
        Schema::create('user_roles', function (Blueprint $table) {
            // role: allowed values (app_role enum) - super_admin, admin, manager, support, technical, staff
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('role', 50);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->unique(['user_id', 'role']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_roles');
    }
};
