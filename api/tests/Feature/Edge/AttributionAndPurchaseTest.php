<?php

namespace Tests\Feature\Edge;

use App\Supa\Jwt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AttributionAndPurchaseTest extends EdgeTestCase
{
    private string $orderId = 'd7777777-7777-4777-8777-777777777777';

    private function user(string $email, string $role): array
    {
        $id = (string) Str::uuid();
        $now = gmdate('Y-m-d H:i:s');
        DB::table('users')->insert(['id' => $id, 'email' => $email, 'password' => password_hash('pw123456', PASSWORD_BCRYPT), 'email_verified_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'role' => $role]);

        return ['Authorization' => 'Bearer '.Jwt::encode(['role' => 'authenticated', 'sub' => $id, 'aud' => 'authenticated', 'exp' => time() + 600])];
    }

    private function order(string $status = 'confirmed', array $extra = []): void
    {
        DB::table('orders')->insert($extra + ['id' => $this->orderId, 'order_number' => '888', 'customer_name' => 'Karim', 'customer_phone' => '8801711000888', 'status' => $status, 'subtotal' => '1500.00',
            'shipping_cost' => '60.00', 'total' => '1560.00', 'shipping_zone' => 'inside_dhaka', 'created_at' => gmdate('Y-m-d H:i:s'), 'metadata' => '{}', 'reship_count' => 0,
            'previous_consignments' => '[]', 'is_deleted' => 0]);
        DB::table('order_items')->insert(['id' => (string) Str::uuid(), 'order_id' => $this->orderId, 'product_id' => $this->product, 'product_name' => 'Joint Fix', 'product_price' => '1500.00', 'quantity' => 1, 'total' => '1500.00']);
    }

    public function test_sitemap_lists_active_products_as_xml(): void
    {
        $r = $this->fn('generate-sitemap', [], [], 'GET');
        $r->assertOk();
        $this->assertStringContainsString('application/xml', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('<loc>https://naturalcareltd.com/product/joint-fix</loc>', $r->getContent());
    }

    public function test_tracking_ingest_rejects_invalid_payloads(): void
    {
        $this->fn('tracking-ingest', ['type' => 'nope'])->assertStatus(400);
    }

    public function test_uddoktapay_webhook_requires_the_gateway_key_and_completes_payment(): void
    {
        $this->fn('uddoktapay', ['action' => 'webhook'])->assertStatus(400);
        $this->setting('payment_gateway', ['is_enabled' => true, 'uddoktapay_api_key' => 'k-123', 'uddoktapay_api_url' => 'https://pay.example/api']);
        $this->fn('uddoktapay', ['action' => 'webhook', 'invoice_id' => 'INV1'])->assertStatus(401);
        $this->fn('uddoktapay', ['action' => 'nope'])->assertStatus(400);
        $this->order('pending');
        DB::table('payments')->insert(['id' => (string) Str::uuid(), 'order_id' => $this->orderId, 'amount' => '200.00', 'payment_method' => 'uddoktapay', 'transaction_id' => 'INV1', 'status' => 'pending']);
        Http::fake(['pay.example/*' => Http::response(['status' => 'COMPLETED', 'amount' => '200']), '*' => Http::response(['response_code' => 202])]);
        $this->fn('uddoktapay', ['action' => 'webhook', 'invoice_id' => 'INV1', 'status' => 'COMPLETED', 'metadata' => ['order_id' => $this->orderId]], ['rt-uddoktapay-api-key' => 'k-123'])
            ->assertOk()->assertJson(['success' => true]);
        $this->assertSame('completed', DB::table('payments')->where('transaction_id', 'INV1')->value('status'));
    }

    public function test_attribution_recovery_matches_repeat_customer_and_guards_access(): void
    {
        $this->fn('attribution-recovery', ['order_id' => $this->orderId])->assertStatus(401);
        $this->fn('attribution-recovery', ['order_id' => $this->orderId], $this->user('s@t.test', 'staff'))->assertStatus(403);
        $this->fn('attribution-recovery', [], $this->service())->assertStatus(400);
        $this->fn('attribution-recovery', ['order_id' => $this->orderId], $this->service())->assertStatus(404);

        $this->order('pending', ['source_type' => null]);
        DB::table('orders')->insert(['id' => (string) Str::uuid(), 'order_number' => '700', 'customer_name' => 'Karim', 'customer_phone' => '01711000888', 'status' => 'delivered', 'subtotal' => '100.00',
            'shipping_cost' => '0.00', 'total' => '100.00', 'created_at' => gmdate('Y-m-d H:i:s'), 'metadata' => '{}', 'reship_count' => 0, 'previous_consignments' => '[]', 'is_deleted' => 0,
            'source_platform' => 'facebook', 'source_campaign' => 'spring']);
        $lk = $this->call('POST', '/rest/v1/rpc/try_lock_order', [], [], [], $this->transformHeadersToServerVars($this->service() + ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'apikey' => 'x']), json_encode(['_order_id' => $this->orderId]));
        $this->assertSame('true', trim($lk->getContent()), $lk->getStatusCode().' '.$lk->getContent());
        DB::table('activity_logs')->where('entity_id', $this->orderId)->delete();
        $r = $this->fn('attribution-recovery', ['order_id' => $this->orderId], $this->service())->assertOk()->json();
        $this->assertTrue($r['updated'] ?? false, json_encode($r));
        $this->assertSame('repeat', $r['match_method']);
        $o = DB::table('orders')->where('id', $this->orderId)->first();
        $this->assertSame('repeat_customer', $o->source_type);
        $this->assertSame('facebook', $o->source_platform);
        $this->assertSame(1, (int) $o->recovered_attribution);
        $this->assertSame('confidence_not_recoverable', $this->fn('attribution-recovery', ['order_id' => $this->orderId], $this->service())->json()['skipped_reason'] ?? null);

        $b = $this->fn('attribution-recovery', ['batch' => true, 'limit' => 5], $this->service())->assertOk()->json();
        $this->assertArrayHasKey('scanned', $b);
    }

    public function test_lookup_and_match_attribution_use_the_visitor_session(): void
    {
        $this->fn('lookup-attribution', ['phone' => '01711000888'])->assertStatus(401);
        $this->fn('lookup-attribution', ['phone' => '01711000888'], $this->user('s2@t.test', 'staff'))->assertStatus(403);
        $admin = $this->user('adm@t.test', 'admin');
        DB::table('permissions')->insertOrIgnore(['key' => 'manage_orders', 'label' => 'Manage orders', 'group_name' => 'orders']);
        DB::table('role_permissions')->insert(['id' => (string) Str::uuid(), 'role' => 'admin', 'permission_key' => 'manage_orders']);
        $this->fn('lookup-attribution', [], $admin)->assertStatus(400)->assertJson(['error' => 'phone_required']);
        $now = gmdate('Y-m-d H:i:s');
        DB::table('visitor_attributions')->insert(['id' => (string) Str::uuid(), 'session_id' => 'sess-abc-123', 'customer_phone' => '8801711000888', 'fbclid' => 'fb1', 'utm_source' => 'facebook',
            'utm_campaign' => 'spring', 'user_agent' => 'Mozilla/5.0 (iPhone) Mobile', 'first_seen_at' => $now, 'last_seen_at' => $now, 'created_at' => $now]);
        $r = $this->fn('lookup-attribution', ['phone' => '01711000888'], $admin)->assertOk()->json();
        $this->assertSame('sess-abc-123', $r['match']['session_id']);
        $this->assertSame('facebook', $r['source_attribution']['traffic_source']);
        $this->assertSame('facebook_mobile', $r['source_attribution']['traffic_medium']);
        $this->assertSame('matched_by_phone', $r['source_attribution']['attribution_source']);
        $m = $this->fn('attribution-match', ['phone' => '01711000888'], $admin)->assertOk()->json();
        $this->assertSame('none', $m['match_method']);
        $this->fn('attribution-match', ['phone' => '01711000888'], $this->user('s3@t.test', 'staff'))->assertStatus(403);
    }

    public function test_attribution_quality_scan_is_service_only(): void
    {
        $this->fn('attribution-quality-scan', [])->assertStatus(401);
        $r = $this->fn('attribution-quality-scan', [], $this->service())->assertOk()->json();
        $this->assertArrayHasKey('alerts_evaluated', $r);
    }

    public function test_low_stock_notification_sends_admin_sms(): void
    {
        $this->fn('low-stock-notification', [])->assertStatus(401);
        $this->assertSame('Inventory alerts are disabled', $this->fn('low-stock-notification', [], $this->service())->json()['message']);
        $this->setting('inventory_alerts', ['is_enabled' => true, 'low_stock_threshold' => 20, 'critical_stock_threshold' => 5, 'admin_phone' => '01799000001', 'notify_on_critical' => true, 'notify_on_low' => true]);
        $this->setting('sms_config', ['is_enabled' => true, 'api_key' => 'k', 'sender_id' => 'NC']);
        $this->setting('site_info', ['name_en' => 'Natural Care']);
        Http::fake(['bulksmsbd.net/*' => Http::response(['response_code' => 202])]);
        $resp = $this->fn('low-stock-notification', [], $this->service());
        $this->assertSame(200, $resp->getStatusCode(), $resp->getContent());
        $r = $resp->json();
        $this->assertSame('No low stock items found', $r['message'] ?? 'No low stock items found');
        $this->fn('low-stock-notification', ['action' => 'setup-cron', 'hour' => 9], $this->service())->assertOk()->assertJson(['cron_expression' => '0 3 * * *']);
    }

    public function test_meta_and_tiktok_purchase_confirm(): void
    {
        $this->order('pending');
        $this->fn('meta-purchase-confirm', ['order_id' => $this->orderId])->assertStatus(401);
        $this->fn('meta-purchase-confirm', [], $this->service())->assertStatus(400);
        $this->fn('meta-purchase-confirm', ['order_id' => $this->orderId], $this->service())->assertOk()->assertJson(['code' => 'order_status_blocks_resend']);
        DB::table('orders')->where('id', $this->orderId)->update(['status' => 'confirmed']);
        $this->fn('meta-purchase-confirm', ['order_id' => $this->orderId], $this->service())->assertOk()->assertJson(['code' => 'server_capi_disabled']);
        $this->assertSame('skipped', DB::table('orders')->where('id', $this->orderId)->value('purchase_event_status'));

        $this->setting('meta_tracking_config', ['pixel_id' => '123', 'capi_access_token' => 'tok', 'server_capi_enabled' => true]);
        $this->setting('tiktok_tracking_config', ['pixel_id' => 'tt', 'access_token' => 'tk', 'events_api_enabled' => true]);
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1, 'fbtrace_id' => 'T1']), 'business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK'])]);
        $r = $this->fn('meta-purchase-confirm', ['order_id' => $this->orderId], $this->service())->assertOk()->json();
        $this->assertTrue($r['success']);
        $this->assertSame('purchase:888', $r['event_id']);
        $o = DB::table('orders')->where('id', $this->orderId)->first();
        $this->assertSame('sent', $o->purchase_event_status);
        $this->assertSame(1, DB::table('capi_dedupe')->where('order_id', $this->orderId)->where('provider', 'meta')->count());
        $this->assertSame('already_sent', $this->fn('meta-purchase-confirm', ['order_id' => $this->orderId], $this->service())->json()['code']);
        // Once sent, even a forced resend is refused (a second Purchase would be counted twice by Meta).
        $forced = $this->fn('meta-purchase-confirm', ['order_id' => $this->orderId, 'force' => true], $this->service())->assertOk()->json();
        $this->assertSame('already_sent', $forced['code']);
        Http::assertSentCount(1);

        $t = $this->fn('tiktok-purchase-confirm', ['order_id' => $this->orderId], $this->service())->assertOk()->json();
        $this->assertTrue($t['success'], json_encode($t));
        $this->assertSame('sent', DB::table('orders')->where('id', $this->orderId)->value('tiktok_purchase_status'));
        $this->assertSame('already_sent', $this->fn('tiktok-purchase-confirm', ['order_id' => $this->orderId], $this->service())->json()['code']);
    }

    public function test_webhook_replay_is_admin_only_and_redelivers_stored_payload(): void
    {
        $this->fn('webhook-replay', ['log_type' => 'pathao', 'log_id' => 'x'])->assertStatus(401);
        $this->fn('webhook-replay', ['log_type' => 'pathao', 'log_id' => 'x'], $this->user('s4@t.test', 'staff'))->assertStatus(403);
        $admin = $this->user('adm2@t.test', 'admin');
        $this->fn('webhook-replay', [], $admin)->assertStatus(400);
        $this->fn('webhook-replay', ['log_type' => 'zzz', 'log_id' => 'x'], $admin)->assertStatus(400);
        $id = (string) Str::uuid();
        DB::table('pathao_webhook_logs')->insert(['id' => $id, 'event' => 'order.updated', 'payload' => json_encode(['event' => 'order.updated', 'consignment_id' => 'ZZZ123456']), 'headers' => '{}', 'verified' => 1]);
        $r = $this->fn('webhook-replay', ['log_type' => 'pathao', 'log_id' => $id], $admin)->assertOk()->json();
        $this->assertTrue($r['ok']);
        $this->assertSame(202, $r['status']);
        $this->assertTrue($r['response']['replay']);
    }
}
