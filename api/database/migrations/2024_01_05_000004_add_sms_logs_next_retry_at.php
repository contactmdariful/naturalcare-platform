<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** sms-retry schedules re-sends through sms_logs.next_retry_at, a column the Postgres table never had (so the retry worker always errored). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_logs', function (Blueprint $t) {
            if (! Schema::hasColumn('sms_logs', 'next_retry_at')) {
                $t->dateTime('next_retry_at', 6)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sms_logs', function (Blueprint $t) {
            $t->dropColumn('next_retry_at');
        });
    }
};
