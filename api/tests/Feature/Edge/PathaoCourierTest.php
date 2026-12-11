<?php

namespace Tests\Feature\Edge;

use App\Edge\Bg;
use App\Supa\Jwt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PathaoCourierTest extends EdgeTestCase
{
    private string $orderId = 'e6666666-6666-4666-8666-666666666666';

    private function admin(string $role = 'admin'): array
    {
        $id = (string) Str::uuid();
        $now = gmdate('Y-m-d H:i:s');
        DB::table('users')->insert(['id' => $id, 'email' => "$id@t.test", 'password' => 'x', 'email_verified_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'role' => $role]);

        return ['Authorization' => 'Bearer '.Jwt::encode(['role' => 'authenticated', 'sub' => $id, 'aud' => 'authenticated', 'exp' => time() + 600])];
    }

    private function order(string $status = 'processing', array $extra = []): void
    {
        DB::table('orders')->insert($extra + ['id' => $this->orderId, 'order_number' => '9001', 'customer_name' => 'Karim', 'customer_phone' => '8801711000777', 'customer_address' => 'House 4, Road 2, Mirpur 10',
            'shipping_district' => 'Dhaka', 'shipping_thana' => 'Mirpur', 'status' => $status, 'subtotal' => '1500.00', 'shipping_cost' => '60.00', 'total' => '1560.00', 'shipping_zone' => 'inside_dhaka',
            'created_at' => gmdate('Y-m-d H:i:s'), 'metadata' => '{}', 'reship_count' => 0, 'previous_consignments' => '[]', 'is_deleted' => 0]);
    }

    private function pathaoSettings(array $o = []): void
    {
        DB::table('pathao_settings')->delete();
        DB::table('pathao_settings')->insert($o + ['id' => (string) Str::uuid(), 'enabled' => 1, 'mode' => 'production', 'client_id' => 'cid', 'client_secret' => 'csec', 'username' => 'u@x.test', 'password' => 'pw',
            'store_id' => null, 'manual_store_id' => '77', 'webhook_secret' => 'whsec', 'default_item_weight' => 0.5, 'default_item_type' => 2, 'default_delivery_type' => 48, 'created_at' => gmdate('Y-m-d H:i:s')]);
    }

    private function tokenFake(): array
    {
        return ['api-hermes.pathao.com/aladdin/api/v1/issue-token' => Http::response(['access_token' => 'AT', 'refresh_token' => 'RT', 'expires_in' => 432000])];
    }

    public function test_pathao_admin_requires_admin_and_validates_action(): void
    {
        $this->fn('pathao-admin', ['action' => 'diagnostics'])->assertStatus(401);
        $this->fn('pathao-admin', ['action' => 'diagnostics'], $this->admin('staff'))->assertStatus(403); // staff may only ship
        $adm = $this->admin();
        $this->fn('pathao-admin', [], $adm)->assertStatus(400)->assertJson(['error' => 'Missing action']);
        $this->pathaoSettings();
        $this->fn('pathao-admin', ['action' => 'nope'], $adm)->assertStatus(400)->assertJson(['error' => 'Unknown action: nope']);
    }

    public function test_pathao_admin_test_connection_and_sandbox_guard(): void
    {
        Http::fake($this->tokenFake());
        $adm = $this->admin();
        $this->pathaoSettings();
        $r = $this->fn('pathao-admin', ['action' => 'test_connection'], $adm)->assertOk()->json();
        $this->assertTrue($r['success']);
        $this->assertSame('AT', DB::table('pathao_tokens')->where('mode', 'production')->value('access_token'));

        $this->pathaoSettings(['client_id' => '7N1aMJQbWm']);
        $this->fn('pathao-admin', ['action' => 'test_connection'], $adm)->assertStatus(400);
    }

    public function test_pathao_admin_test_connection_reports_auth_failure(): void
    {
        Http::fake(['api-hermes.pathao.com/*' => Http::response(['message' => 'invalid'], 400)]);
        $this->pathaoSettings();
        $e = $this->fn('pathao-admin', ['action' => 'test_connection'], $this->admin())->assertStatus(400)->json();
        $this->assertStringContainsString('Pathao auth failed (HTTP 400)', $e['error']);
    }

    public function test_pathao_admin_sync_cities_and_stores(): void
    {
        Http::fake($this->tokenFake() + [
            'api-hermes.pathao.com/aladdin/api/v1/city-list' => Http::response(['data' => ['data' => [['city_id' => 1, 'city_name' => 'Dhaka'], ['city_id' => 2, 'city_name' => 'Chittagong']]]]),
            'api-hermes.pathao.com/aladdin/api/v1/stores' => Http::response(['data' => ['data' => [['store_id' => 55, 'store_name' => 'Main', 'store_address' => 'Mirpur', 'is_active' => 1, 'city_id' => 1]]]]),
        ]);
        $adm = $this->admin();
        $this->pathaoSettings();
        $this->fn('pathao-admin', ['action' => 'sync_cities'], $adm)->assertOk()->assertJson(['success' => true, 'count' => 2, 'failed' => 0]);
        $this->assertSame(2, DB::table('pathao_cities')->count());
        $this->fn('pathao-admin', ['action' => 'sync_cities'], $adm)->assertOk()->assertJson(['count' => 2]);
        $this->assertSame(2, DB::table('pathao_cities')->count());

        $s = $this->fn('pathao-admin', ['action' => 'sync_stores'], $adm)->assertOk()->json();
        $this->assertSame(1, $s['count']);
        $this->assertSame('55', (string) $s['auto_selected_store']['store_id']);
        $this->assertSame('55', (string) DB::table('pathao_settings')->value('store_id'));

        $a = $this->fn('pathao-admin', ['action' => 'auto_setup'], $adm)->assertOk()->json();
        $this->assertSame('ready', $a['status']);
        $this->fn('pathao-admin', ['action' => 'diagnostics'], $adm)->assertOk()->assertJsonPath('auth.ok', true)->assertJsonPath('store.source', 'synced');
    }

    public function test_pathao_admin_create_delivery_end_to_end(): void
    {
        Http::fake($this->tokenFake() + ['api-hermes.pathao.com/aladdin/api/v1/orders' => Http::response(['code' => 200, 'data' => ['consignment_id' => 'DL123456', 'order_status' => 'Pending']])]);
        $staff = $this->admin('staff');
        $this->pathaoSettings();
        $this->order('pending');
        $this->fn('pathao-admin', ['action' => 'create_delivery', 'order_id' => $this->orderId], $staff)->assertStatus(400)
            ->assertJsonPath('error', 'Move the order to Processing before creating a courier shipment');
        DB::table('orders')->where('id', $this->orderId)->update(['status' => 'processing']);

        $r = $this->fn('pathao-admin', ['action' => 'create_delivery', 'order_id' => '9001'], $staff)->assertOk()->json();
        $this->assertSame('DL123456', $r['consignment_id']);
        $this->assertArrayNotHasKey('warning', $r);
        $o = DB::table('orders')->where('id', $this->orderId)->first();
        $this->assertSame('shipped', $o->status);
        $this->assertSame('DL123456', $o->consignment_id);
        $ship = DB::table('pathao_shipments')->where('order_id', $this->orderId)->first();
        $this->assertSame('DL123456', $ship->pathao_consignment_id);
        $this->assertSame('Pending', $ship->pathao_status);
        $sent = null;
        Http::assertSent(function ($req) use (&$sent) {
            if (str_ends_with($req->url(), '/aladdin/api/v1/orders')) {
                $sent = $req->data();
            }

            return true;
        });
        $this->assertSame(77, $sent['store_id']);
        $this->assertSame('01711000777', $sent['recipient_phone']);
        $this->assertSame(1560, $sent['amount_to_collect']);
        $this->assertSame('House 4, Road 2, Mirpur 10, Dhaka', $sent['recipient_address']);
        $this->assertSame(1, DB::table('courier_api_logs')->where('provider', 'pathao')->where('success', 1)->count());

        // second dispatch is refused (status is no longer processing)
        $this->fn('pathao-admin', ['action' => 'create_delivery', 'order_id' => $this->orderId], $staff)->assertStatus(400);
    }

    public function test_pathao_admin_create_delivery_error_paths(): void
    {
        Http::fake($this->tokenFake() + ['api-hermes.pathao.com/aladdin/api/v1/orders' => Http::response(['message' => 'Invalid', 'errors' => ['recipient_phone' => ['bad']]], 422)]);
        $staff = $this->admin('staff');
        $this->pathaoSettings();
        $this->order();
        $e = $this->fn('pathao-admin', ['action' => 'create_delivery', 'order_id' => $this->orderId], $staff)->assertStatus(400)->json();
        $this->assertStringStartsWith('PATHAO_API_422', $e['error']);
        $this->assertStringContainsString('recipient_phone: bad', $e['error']);
        $this->assertSame('processing', DB::table('orders')->where('id', $this->orderId)->value('status'));
        $this->assertSame(1, DB::table('courier_api_logs')->where('success', 0)->count());

        DB::table('orders')->where('id', $this->orderId)->update(['customer_phone' => '123']);
        $this->fn('pathao-admin', ['action' => 'create_delivery', 'order_id' => $this->orderId], $staff)->assertStatus(400)->assertJsonPath('error', 'Invalid recipient phone');
        DB::table('pathao_settings')->update(['manual_store_id' => null]);
        $this->fn('pathao-admin', ['action' => 'create_delivery', 'order_id' => $this->orderId], $staff)->assertStatus(400);
        DB::table('courier_settings')->delete();
        DB::table('courier_settings')->insert(['id' => (string) Str::uuid(), 'enabled' => 0, 'created_at' => gmdate('Y-m-d H:i:s')]);
        $this->fn('pathao-admin', ['action' => 'create_delivery', 'order_id' => $this->orderId], $staff)->assertStatus(403)->assertJsonPath('code', 'COURIER_INTEGRATION_DISABLED');
    }

    public function test_sync_courier_status_requires_service_role_and_applies_changes(): void
    {
        $this->fn('sync-courier-status', [])->assertStatus(401);
        $this->fn('sync-courier-status', [], $this->admin())->assertStatus(401);
        $cid = (string) Str::uuid();
        DB::table('couriers')->insert(['id' => $cid, 'name' => 'Steadfast', 'slug' => 'steadfast', 'code' => 'steadfast', 'api_key' => 'k', 'api_secret' => 's', 'is_active' => 1]);
        $this->order('shipped', ['consignment_id' => '12345', 'courier_id' => $cid, 'tracking_code' => 'TRK1']);
        Http::fake(['portal.packzy.com/*' => Http::response(['status' => 200, 'delivery_status' => 'delivered'])]);
        $r = $this->fn('sync-courier-status', [], $this->service())->assertOk()->json();
        $this->assertTrue($r['success']);
        $this->assertSame(1, $r['updated']);
        $this->assertSame('delivered', DB::table('orders')->where('id', $this->orderId)->value('status'));
        $r2 = $this->fn('sync-courier-status', [], $this->service())->assertOk()->json();
        $this->assertSame('No orders to sync', $r2['message']);
    }

    public function test_courier_webhook_signature_and_status_update(): void
    {
        DB::table('couriers')->insert(['id' => (string) Str::uuid(), 'name' => 'Pathao', 'slug' => 'pathao', 'code' => 'pathao', 'api_key' => 'k', 'api_secret' => 'whs3cret', 'is_active' => 1]);
        $this->order('shipped', ['consignment_id' => 'DL777777']);
        $body = json_encode(['consignment_id' => 'DL777777', 'merchant_order_id' => '9001', 'status' => 'Delivered']);
        $call = fn (array $h) => $this->call('POST', '/functions/v1/courier-webhook/pathao', [], [], [], $this->transformHeadersToServerVars($h + ['Content-Type' => 'application/json']), $body);

        $call([])->assertStatus(401);
        $call(['X-Pathao-Signature' => 'sha256=deadbeef'])->assertStatus(401);
        $this->assertSame('shipped', DB::table('orders')->where('id', $this->orderId)->value('status'));
        $sig = hash_hmac('sha256', $body, 'whs3cret');
        $r = $call(['X-Pathao-Signature' => 'sha256='.$sig])->assertOk()->json();
        $this->assertSame('delivered', $r['new_status']);
        $this->assertSame('delivered', DB::table('orders')->where('id', $this->orderId)->value('status'));
        $this->assertGreaterThanOrEqual(3, DB::table('webhook_logs')->count());
        $this->assertSame(0, DB::table('webhook_logs')->where('request_headers', 'like', '%authorization%')->count());
    }

    public function test_pathao_webhook_verifies_secret_and_processes_in_background(): void
    {
        $this->pathaoSettings();
        $this->order('shipped', ['consignment_id' => 'DL888888']);
        $payload = ['event' => 'order.delivered', 'consignment_id' => 'DL888888', 'order_status' => 'Delivered'];
        $r = $this->fn('pathao-webhook', $payload, ['X-PATHAO-Merchant-Webhook-Integration-Secret' => 'wrong'])->assertStatus(202)->assertJson(['accepted' => true, 'verified' => false]);
        Bg::flush();
        $this->assertSame('shipped', DB::table('orders')->where('id', $this->orderId)->value('status'));

        $this->fn('pathao-webhook', ['event' => 'webhook_integration'], ['X-PATHAO-Merchant-Webhook-Integration-Secret' => 'whsec'])
            ->assertStatus(202)->assertHeader('X-Pathao-Merchant-Webhook-Integration-Secret', 'whsec');
        $this->fn('pathao-webhook', $payload, ['X-PATHAO-Merchant-Webhook-Integration-Secret' => 'whsec'])->assertStatus(202)->assertJson(['verified' => true]);
        Bg::flush();
        $this->assertSame('delivered', DB::table('orders')->where('id', $this->orderId)->value('status'));
        $this->assertSame(1, DB::table('pathao_webhook_logs')->where('verified', 1)->where('processed', 1)->where('consignment_id', 'DL888888')->count());
    }
}
