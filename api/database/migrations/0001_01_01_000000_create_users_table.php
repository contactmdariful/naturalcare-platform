<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * `id` is a uuid, not an auto-increment integer, so it matches Supabase's
     * `auth.users.id` exactly — staff/admin accounts import with their original
     * id, and every uuid column elsewhere (activity_logs.user_id,
     * expenses.created_by, staff_profiles.user_id, team_profiles.user_id) keeps
     * pointing at the same row with no remapping. `password` stores the
     * existing bcrypt ($2a$) hash as-is (verified: all 12 current accounts use
     * email + $2a$ bcrypt, PHP's password_verify() accepts $2a$/$2b$/$2y$
     * interchangeably) so no one needs to reset their password.
     */
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->dateTime('email_verified_at', 6)->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->dateTime('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->uuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
