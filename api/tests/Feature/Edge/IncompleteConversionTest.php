<?php

namespace Tests\Feature\Edge;

use Illuminate\Support\Facades\DB;

/** Placing an order must close the customer's open incomplete checkout on the server (no duplicate in Incomplete + Orders). */
class IncompleteConversionTest extends EdgeTestCase
{
    private function order(string $phone): array
    {
        return $this->fn('create-order-secure', [
            'name' => 'Karim Uddin', 'phone' => $phone, 'address' => 'House 12, Road 5, Dhanmondi, Dhaka', 'district' => 'Dhaka', 'area' => 'Dhanmondi',
            'subtotal' => 1500, 'shipping_cost' => 60, 'total' => 1560, 'shipping_zone' => 'inside_dhaka', 'idempotency_key' => 'idem-'.$phone,
            'items' => [['product_id' => $this->product, 'product_name' => 'x', 'product_price' => 1500, 'quantity' => 1]],
            'device_id' => '8a1d2c3e-4f50-4a61-8b72-93a4b5c6d7e8', 'client_signals' => ['fill_ms' => 30000, 'tz' => 'Asia/Dhaka', 'webdriver' => false],
        ])->assertOk()->json();
    }

    public function test_order_marks_open_incomplete_checkout_as_converted_and_blocks_late_save(): void
    {
        $this->fn('abandoned-checkout', ['action' => 'save', 'session_id' => 'sess-12345678', 'phone' => '01711002001', 'name' => 'Karim Uddin',
            'address' => 'House 12, Road 5, Dhanmondi, Dhaka'])->assertOk();
        $this->assertSame(1, DB::table('abandoned_checkouts')->where('phone', '8801711002001')->where('status', 'draft')->count());

        $r = $this->order('01711002001');
        $this->assertTrue($r['success'], json_encode($r));

        $row = DB::table('abandoned_checkouts')->where('phone', '8801711002001')->first();
        $this->assertSame('converted', $row->status);
        $this->assertSame('converted', $row->admin_status);
        $this->assertSame($r['order_id'], $row->converted_order_id);

        // a late debounced save must not bring the lead back
        $s = $this->fn('abandoned-checkout', ['action' => 'save', 'session_id' => 'sess-12345678', 'phone' => '01711002001', 'name' => 'Karim Uddin',
            'address' => 'House 12, Road 5, Dhanmondi, Dhaka'])->assertOk()->json();
        $this->assertSame('order_just_placed', $s['reason'] ?? null);
        $this->assertSame(0, DB::table('abandoned_checkouts')->where('phone', '8801711002001')->whereIn('status', ['draft', 'incomplete'])->count());
    }
}
