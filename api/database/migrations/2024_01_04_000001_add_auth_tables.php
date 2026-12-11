<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GoTrue-compatible auth storage (replaces Supabase's auth schema):
 * user metadata columns carried over from auth.users, sessions, rotating
 * refresh tokens, one-time tokens (password recovery links).
 */
return new class extends Migration
{
    public function up(): void
    {
        // idempotent: MariaDB DDL auto-commits, so a half-applied run must be re-runnable
        if (! Schema::hasColumn('users', 'user_metadata')) {
            Schema::table('users', function (Blueprint $table) {
                $table->json('user_metadata')->nullable()->after('remember_token');     // auth.users.raw_user_meta_data
                $table->json('app_metadata')->nullable()->after('user_metadata');       // auth.users.raw_app_meta_data
                $table->dateTime('last_sign_in_at', 6)->nullable()->after('app_metadata');
                $table->dateTime('banned_until', 6)->nullable()->after('last_sign_in_at');
            });
        }
        Schema::dropIfExists('auth_one_time_tokens');
        Schema::dropIfExists('auth_refresh_tokens');
        Schema::dropIfExists('auth_sessions');

        Schema::create('auth_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->string('aal', 10)->default('aal1');
            $table->string('user_agent', 500)->nullable();
            $table->string('ip', 45)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('refreshed_at', 6)->nullable();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('auth_refresh_tokens', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('token_hash', 64)->unique();
            $table->uuid('user_id')->index();
            $table->uuid('session_id')->index();
            $table->string('parent_hash', 64)->nullable()->index();
            $table->boolean('revoked')->default(false);
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->foreign('session_id')->references('id')->on('auth_sessions')->cascadeOnDelete();
        });

        Schema::create('auth_one_time_tokens', function (Blueprint $table) {
            $table->string('token_hash', 64)->primary();
            $table->uuid('user_id')->index();
            $table->string('type', 30);             // recovery
            $table->string('redirect_to', 500)->nullable();
            $table->dateTime('expires_at', 6);
            $table->dateTime('used_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_one_time_tokens');
        Schema::dropIfExists('auth_refresh_tokens');
        Schema::dropIfExists('auth_sessions');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['user_metadata', 'app_metadata', 'last_sign_in_at', 'banned_until']);
        });
    }
};
