<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Tables that admin pages and edge functions already read/write but that never existed (security alerts, event mappings, ga4 status, messenger leads). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('security_alerts')) {
            Schema::create('security_alerts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('alert_type', 60);
                $t->string('severity', 20)->default('medium');
                $t->string('title', 255);
                $t->text('description')->nullable();
                $t->string('entity_type', 40)->nullable();
                $t->string('entity_value', 255)->nullable();
                $t->json('details')->nullable();
                $t->string('status', 20)->default('new');
                $t->string('dedupe_key', 191)->nullable()->unique();
                $t->uuid('acknowledged_by')->nullable();
                $t->dateTime('acknowledged_at', 6)->nullable();
                $t->dateTime('created_at', 6)->nullable()->useCurrent();
                $t->index(['status', 'created_at']);
            });
        }
        if (! Schema::hasTable('tracking_event_mappings')) {
            Schema::create('tracking_event_mappings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('internal_event', 60)->unique();
                $t->string('google_event_name', 80)->default('');
                $t->boolean('google_browser_enabled')->default(true);
                $t->boolean('google_server_enabled')->default(true);
                $t->string('tiktok_event_name', 80)->default('');
                $t->boolean('tiktok_browser_enabled')->default(true);
                $t->boolean('tiktok_server_enabled')->default(true);
                $t->string('meta_event_name', 80)->default('');
                $t->boolean('meta_browser_enabled')->default(true);
                $t->boolean('meta_server_enabled')->default(true);
                $t->boolean('is_active')->default(true);
            });
            foreach ([
                ['page_view', 'page_view', 'Pageview', 'PageView'],
                ['view_content', 'view_item', 'ViewContent', 'ViewContent'],
                ['add_to_cart', 'add_to_cart', 'AddToCart', 'AddToCart'],
                ['initiate_checkout', 'begin_checkout', 'InitiateCheckout', 'InitiateCheckout'],
                ['purchase', 'purchase', 'CompletePayment', 'Purchase'],
                ['lead', 'generate_lead', 'SubmitForm', 'Lead'],
            ] as [$i, $g, $tt, $m]) {
                DB::table('tracking_event_mappings')->insert(['id' => (string) Str::uuid(), 'internal_event' => $i, 'google_event_name' => $g, 'tiktok_event_name' => $tt, 'meta_event_name' => $m]);
            }
        }
        if (! Schema::hasTable('messenger_leads')) {
            Schema::create('messenger_leads', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('session_id', 100)->nullable()->index();
                $t->string('phone', 30)->nullable()->index();
                $t->string('name', 255)->nullable();
                $t->string('source', 60)->nullable();
                $t->boolean('is_test')->default(false);
                $t->json('payload')->nullable();
                $t->dateTime('created_at', 6)->nullable()->useCurrent();
            });
        }
        if (! Schema::hasTable('ga4_status_events')) {
            Schema::create('ga4_status_events', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('status', 30)->nullable();
                $t->string('report_key', 191)->nullable()->index();
                $t->string('range_key', 60)->nullable();
                $t->text('error')->nullable();
                $t->integer('latency_ms')->nullable();
                $t->dateTime('created_at', 6)->nullable()->useCurrent();
            });
        }
    }

    public function down(): void
    {
    }
};
