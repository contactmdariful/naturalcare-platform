<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** attribution-recovery filters on and writes orders.recovered_attribution / recovery_method / recovery_confidence / recovered_at, which the Postgres table never had
 *  (so the batch always failed to fetch and the updates were rejected). Additive columns; existing rows read as not recovered. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            if (! Schema::hasColumn('orders', 'recovered_attribution')) {
                $t->boolean('recovered_attribution')->nullable()->default(false);
            }
            foreach (['recovery_method', 'recovery_confidence'] as $c) {
                if (! Schema::hasColumn('orders', $c)) {
                    $t->string($c, 100)->nullable();
                }
            }
            if (! Schema::hasColumn('orders', 'recovered_at')) {
                $t->dateTime('recovered_at', 6)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['recovered_attribution', 'recovery_method', 'recovery_confidence', 'recovered_at']));
    }
};
