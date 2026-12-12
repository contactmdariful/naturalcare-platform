<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** check-courier-history has always written/read these cache columns, but the table never had them, so BD Courier ratings were never cached or shown. Additive, nullable. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fraud_check_cache', function (Blueprint $t) {
            if (! Schema::hasColumn('fraud_check_cache', 'source')) {
                $t->string('source', 30)->nullable();
            }
            if (! Schema::hasColumn('fraud_check_cache', 'courier_data')) {
                $t->json('courier_data')->nullable();
            }
            if (! Schema::hasColumn('fraud_check_cache', 'cached_at')) {
                $t->dateTime('cached_at', 6)->nullable();
            }
            if (! Schema::hasColumn('fraud_check_cache', 'expires_at')) {
                $t->dateTime('expires_at', 6)->nullable();
            }
            if (! Schema::hasColumn('fraud_check_cache', 'is_fallback')) {
                $t->boolean('is_fallback')->default(false);
            }
        });
    }

    public function down(): void
    {
    }
};
