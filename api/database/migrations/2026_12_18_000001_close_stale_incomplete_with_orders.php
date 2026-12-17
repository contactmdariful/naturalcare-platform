<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One-time data repair (no deletes): incomplete/draft leads whose customer later placed a real order are marked converted
 * (they were left in "Incomplete" because the browser-side cleanup call was lost on navigation).
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('abandoned_checkouts as a')
            ->join('orders as o', function ($j) {
                $j->on('o.customer_phone', '=', 'a.phone')->whereColumn('o.created_at', '>=', 'a.created_at')->where('o.is_deleted', 0);
            })
            ->whereIn('a.status', ['draft', 'incomplete'])->whereNull('a.converted_order_id')
            ->groupBy('a.id')->selectRaw('a.id, max(o.id) as order_id')->get();
        foreach ($rows as $r) {
            DB::table('abandoned_checkouts')->where('id', $r->id)->update(['status' => 'converted', 'admin_status' => 'converted', 'converted_order_id' => $r->order_id]);
        }
    }

    public function down(): void {}
};
