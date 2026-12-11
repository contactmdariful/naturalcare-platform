<?php

namespace Tests\Feature\Edge;

use Illuminate\Support\Facades\DB;

class CreateOrderSecureTest extends EdgeTestCase
{
    private function payload(array $over = []): array
    {
        return $over + [
            'name' => 'Karim Uddin', 'phone' => '01711000111', 'address' => 'House 12, Road 5, Dhanmondi, Dhaka',
            'district' => 'Dhaka', 'area' => 'Dhanmondi', 'subtotal' => 1, 'shipping_cost' => 0, 'total' => 1, 'shipping_zone' => 'inside_dhaka',
            'items' => [['product_id' => $this->product, 'product_name' => 'x', 'product_price' => 1, 'quantity' => 2]],
            'device_id' => '8a1d2c3e-4f50-4a61-8b72-93a4b5c6d7e8', 'idempotency_key' => 'idem-0001',
            'attribution' => ['utm_source' => 'facebook', 'fbp' => 'fb.1.123'],
        ];
    }

    public function test_creates_order_with_server_side_prices_and_background_bookkeeping(): void
    {
        $res = $this->fn('create-order-secure', $this->payload(), ['User-Agent' => 'Mozilla/5.0 (iPhone)']);
        $res->assertOk();
        $j = $res->json();
        $this->assertTrue($j['success'], $res->getContent());
        // client claimed total=1; server recomputes 2 × 1500 + 60 shipping
        $this->assertEquals(3060, $j['order_total']);
        $this->assertSame('new', $j['customer_type']);
        $this->assertNotEmpty($j['access_token']);

        $o = DB::table('orders')->where('id', $j['order_id'])->first();
        $this->assertSame('8801711000111', $o->customer_phone);
        $this->assertEquals(3060, $o->total);
        $this->assertEquals(60, $o->shipping_cost);
        $this->assertSame('facebook', $o->traffic_source);
        $this->assertSame('facebook_mobile', $o->traffic_medium);
        $this->assertSame('cod', $o->payment_method);
        $item = DB::table('order_items')->where('order_id', $j['order_id'])->first();
        $this->assertEquals(1500, $item->product_price);
        $this->assertEquals(3000, $item->total);

        // background work (stock, device link, decision log) ran after the response
        $this->assertSame(8, (int) DB::table('products')->where('id', $this->product)->value('stock_quantity'));
        $this->assertSame(1, DB::table('customer_devices')->where('phone', '8801711000111')->count());
        $this->assertSame('allowed', DB::table('fraud_check_logs')->where('order_id', $j['order_id'])->value('action_taken'));
    }

    public function test_same_idempotency_key_returns_the_same_order(): void
    {
        $a = $this->fn('create-order-secure', $this->payload())->json();
        $b = $this->fn('create-order-secure', $this->payload())->json();
        $this->assertTrue($a['success'] && $b['success']);
        $this->assertSame($a['order_id'], $b['order_id']);
        $this->assertTrue($b['deduped'] ?? false);
        $this->assertSame(1, DB::table('orders')->where('customer_phone', '8801711000111')->count());
    }

    public function test_database_rejects_a_second_order_with_the_same_idempotency_key(): void
    {
        $this->fn('create-order-secure', $this->payload())->assertOk();
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('orders')->insert(['id' => '11111111-1111-4111-8111-111111111111', 'order_number' => 'X9', 'customer_name' => 'a', 'customer_phone' => '8801700000000',
            'status' => 'pending', 'subtotal' => 1, 'shipping_cost' => 0, 'total' => 1, 'metadata' => json_encode(['idempotency_key' => 'idem-0001']),
            'reship_count' => 0, 'previous_consignments' => '[]', 'is_deleted' => 0, 'created_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function test_business_errors_are_http_200_with_codes(): void
    {
        $r = $this->fn('create-order-secure', $this->payload(['phone' => '123']))->assertOk()->json();
        $this->assertFalse($r['success']);
        $this->assertSame('INVALID_PHONE', $r['code']);
        $this->assertSame('INVALID_ADDRESS', $this->fn('create-order-secure', $this->payload(['address' => 'short', 'idempotency_key' => 'k2']))->json()['code']);
        $this->assertSame('NO_ITEMS', $this->fn('create-order-secure', $this->payload(['items' => [], 'idempotency_key' => 'k3']))->json()['code']);
        $this->assertSame('INVALID_SELECTED_PRODUCT', $this->fn('create-order-secure', $this->payload([
            'items' => [['product_id' => '99999999-9999-4999-8999-999999999999', 'quantity' => 1]], 'idempotency_key' => 'k4']))->json()['code']);
    }

    public function test_active_pending_order_blocks_a_second_order_and_blocked_phone_is_refused(): void
    {
        $this->fn('create-order-secure', $this->payload())->assertOk();
        $r = $this->fn('create-order-secure', $this->payload(['idempotency_key' => 'idem-0002']))->json();
        $this->assertFalse($r['success']);
        $this->assertSame('DUPLICATE_PENDING_ORDER', $r['code']);
        $this->assertCount(1, $r['existing_orders']);

        DB::table('blocked_entries')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'phone', 'value' => '8801722000222', 'reason' => 'fraud']);
        $r2 = $this->fn('create-order-secure', $this->payload(['phone' => '01722000222', 'idempotency_key' => 'idem-0003']))->json();
        $this->assertSame('BLOCKED', $r2['code']);
        $this->assertSame('BLOCKED_PERMANENT', $r2['restriction_code']);
        $this->assertSame(0, DB::table('orders')->where('customer_phone', '8801722000222')->count());
    }

    public function test_free_shipping_product_and_cors_preflight(): void
    {
        DB::table('products')->where('id', $this->product)->update(['free_shipping' => 1]);
        $r = $this->fn('create-order-secure', $this->payload(['shipping_zone' => 'outside_dhaka', 'items' => [['product_id' => $this->product, 'quantity' => 1]]]))->json();
        $this->assertEquals(1500, $r['order_total']);
        $this->assertSame('inside_dhaka', DB::table('orders')->where('id', $r['order_id'])->value('shipping_zone'));

        $o = $this->call('OPTIONS', '/functions/v1/create-order-secure');
        $o->assertOk();
        $this->assertSame('*', $o->headers->get('Access-Control-Allow-Origin'));
    }
}
