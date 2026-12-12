<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fraud protection: browser/device fingerprint hash (links a device even after its stored device id was cleared). Additive, nullable. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'device_fp')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->string('device_fp', 64)->nullable();
                $t->index('device_fp', 'idx_orders_device_fp');
            });
        }
        if (! Schema::hasColumn('customer_devices', 'fp_hash')) {
            Schema::table('customer_devices', function (Blueprint $t) {
                $t->string('fp_hash', 64)->nullable();
                $t->index('fp_hash', 'idx_customer_devices_fp');
            });
        }
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('device_fp'));
        Schema::table('customer_devices', fn (Blueprint $t) => $t->dropColumn('fp_hash'));
    }
};
