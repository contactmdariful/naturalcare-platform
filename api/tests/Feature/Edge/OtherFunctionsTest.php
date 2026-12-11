<?php

namespace Tests\Feature\Edge;

use Illuminate\Support\Facades\DB;

class OtherFunctionsTest extends EdgeTestCase
{
    public function test_check_courier_history_requires_service_role_and_upserts_customers(): void
    {
        $this->fn('check-courier-history', ['phone' => '01711000111', 'action' => 'upsert'])->assertStatus(401);
        $r = $this->fn('check-courier-history', ['phone' => '01711000111', 'action' => 'upsert', 'name' => 'Rafi', 'address' => 'Dhaka'], $this->service())->json();
        $this->assertTrue($r['success']);
        $this->assertSame('Rafi', DB::table('customers')->where('phone', '8801711000111')->value('name'));
        $again = $this->fn('check-courier-history', ['phone' => '8801711000111', 'action' => 'upsert', 'name' => 'Rafi U'], $this->service())->json();
        $this->assertSame($r['customerId'], $again['customerId']);
        // fraud check off → neutral answer, no external calls
        $n = $this->fn('check-courier-history', ['phone' => '01711000111'], $this->service())->json();
        $this->assertSame('fraud_check_disabled', $n['decisionReason']);
    }

    public function test_checkout_guard_reports_pending_order_and_track_order_whitelists_fields(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        DB::table('orders')->insert(['id' => 'd4444444-4444-4444-8444-444444444444', 'order_number' => '555', 'customer_name' => 'Karim', 'customer_phone' => '8801711000999',
            'status' => 'pending', 'subtotal' => '1500.00', 'shipping_cost' => '60.00', 'total' => '1560.00', 'created_at' => $now, 'metadata' => '{}',
            'reship_count' => 0, 'previous_consignments' => '[]', 'is_deleted' => 0, 'device_id' => 'secret-device', 'ip_address' => '1.2.3.4']);
        DB::table('order_items')->insert(['id' => 'f6666666-6666-4666-8666-666666666666', 'order_id' => 'd4444444-4444-4444-8444-444444444444', 'product_id' => $this->product,
            'product_name' => 'Joint Fix', 'product_price' => '1500.00', 'quantity' => 1, 'total' => '1500.00']);

        $g = $this->fn('checkout-guard', ['phone' => '01711000999'])->json();
        $this->assertTrue($g['success']);
        $this->assertFalse($g['restriction']['allowed']);
        $this->assertSame('DUPLICATE_PENDING_ORDER', $g['restriction']['code']);
        $this->assertSame(['order_number', 'status', 'created_at'], array_keys($g['restriction']['orders'][0]));
        $this->assertTrue($this->fn('checkout-guard', ['phone' => '01711000998'])->json()['restriction']['allowed']);

        $t = $this->fn('track-order', ['order_number' => '555'])->json();
        $this->assertCount(1, $t['orders']);
        $o = $t['orders'][0];
        $this->assertArrayNotHasKey('device_id', $o);
        $this->assertArrayNotHasKey('ip_address', $o);
        $this->assertSame('Joint Fix', $o['items'][0]['product_name']);
        $this->assertSame([], $this->fn('track-order', ['order_number' => 'nope'])->json()['orders']);
        $this->fn('track-order', ['order_number' => ''])->assertStatus(400);
    }

    public function test_log_access_event_records_and_ignores_unknown_actions(): void
    {
        $this->assertTrue($this->fn('log-access-event', ['action' => 'login_failed', 'email' => 'a@b.c'])->json()['ok']);
        $this->assertSame(1, DB::table('activity_logs')->where('action', 'login_failed')->count());
        $this->assertFalse($this->fn('log-access-event', ['action' => 'drop table'])->json()['ok']);
    }
}
