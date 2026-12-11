<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * pathao-admin / pathao-webhook read and write columns that the live Postgres tables never had, so those writes were
 * silently rejected there (store sync metadata, shipment request/response audit, webhook toggles). Additive, nullable columns only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pathao_stores', function (Blueprint $t) {
            foreach (['client_id', 'client_id_hash'] as $c) {
                if (! Schema::hasColumn('pathao_stores', $c)) {
                    $t->string($c, 255)->nullable();
                }
            }
            foreach (['city_id', 'zone_id', 'hub_id'] as $c) {
                if (! Schema::hasColumn('pathao_stores', $c)) {
                    $t->integer($c)->nullable();
                }
            }
            foreach (['is_default_store', 'is_default_return_store'] as $c) {
                if (! Schema::hasColumn('pathao_stores', $c)) {
                    $t->boolean($c)->nullable()->default(false);
                }
            }
            if (! Schema::hasColumn('pathao_stores', 'raw_data')) {
                $t->json('raw_data')->nullable();
            }
            if (! Schema::hasColumn('pathao_stores', 'synced_at')) {
                $t->dateTime('synced_at', 6)->nullable();
            }
        });
        Schema::table('pathao_shipments', function (Blueprint $t) {
            if (! Schema::hasColumn('pathao_shipments', 'merchant_order_id')) {
                $t->string('merchant_order_id', 255)->nullable();
            }
            if (! Schema::hasColumn('pathao_shipments', 'amount_to_collect')) {
                $t->decimal('amount_to_collect', 14, 2)->nullable();
            }
            foreach (['raw_request', 'raw_response'] as $c) {
                if (! Schema::hasColumn('pathao_shipments', $c)) {
                    $t->json($c)->nullable();
                }
            }
        });
        Schema::table('pathao_settings', function (Blueprint $t) {
            foreach (['webhook_auto_update', 'webhook_respect_lock'] as $c) {
                if (! Schema::hasColumn('pathao_settings', $c)) {
                    $t->boolean($c)->nullable()->default(true);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('pathao_stores', fn (Blueprint $t) => $t->dropColumn(['client_id', 'client_id_hash', 'city_id', 'zone_id', 'hub_id', 'is_default_store', 'is_default_return_store', 'raw_data', 'synced_at']));
        Schema::table('pathao_shipments', fn (Blueprint $t) => $t->dropColumn(['merchant_order_id', 'amount_to_collect', 'raw_request', 'raw_response']));
        Schema::table('pathao_settings', fn (Blueprint $t) => $t->dropColumn(['webhook_auto_update', 'webhook_respect_lock']));
    }
};
