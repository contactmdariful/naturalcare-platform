<?php

namespace Tests\Feature\Edge;

use App\Supa\Jwt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AdminAndNotifyTest extends EdgeTestCase
{
    private string $sa = 'a1111111-1111-4111-8111-111111111111';

    private string $orderId = 'd5555555-5555-4555-8555-555555555555';

    private function user(string $id, string $email, string $role): array
    {
        $now = gmdate('Y-m-d H:i:s');
        DB::table('users')->insert(['id' => $id, 'email' => $email, 'password' => password_hash('pw123456', PASSWORD_BCRYPT), 'email_verified_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'role' => $role]);

        return ['Authorization' => 'Bearer '.Jwt::encode(['role' => 'authenticated', 'sub' => $id, 'aud' => 'authenticated', 'exp' => time() + 600])];
    }

    private function order(): void
    {
        DB::table('orders')->insert(['id' => $this->orderId, 'order_number' => '777', 'customer_name' => 'Karim', 'customer_phone' => '8801711000777', 'status' => 'pending', 'subtotal' => '1500.00',
            'shipping_cost' => '60.00', 'total' => '1560.00', 'shipping_zone' => 'inside_dhaka', 'created_at' => gmdate('Y-m-d H:i:s'), 'metadata' => '{}', 'reship_count' => 0,
            'previous_consignments' => '[]', 'is_deleted' => 0]);
    }

    public function test_manage_user_roles_is_super_admin_only_and_protects_last_super_admin(): void
    {
        $staff = $this->user('a2222222-2222-4222-8222-222222222222', 'staff@t.test', 'staff');
        $this->fn('manage-user-roles', ['action' => 'list'], $staff)->assertStatus(403);
        $this->fn('manage-user-roles', ['action' => 'list'])->assertStatus(401);

        $sa = $this->user($this->sa, 'sa@t.test', 'super_admin');
        $list = $this->fn('manage-user-roles', ['action' => 'list'], $sa)->assertOk()->json();
        $emails = array_column($list['roles'], 'email');
        $this->assertContains('sa@t.test', $emails);

        $a = $this->fn('manage-user-roles', ['action' => 'assign', 'email' => 'New@T.test', 'role' => 'admin', 'password' => 'abcdef1'], $sa)->assertOk()->json();
        $this->assertTrue($a['created']);
        $this->fn('manage-user-roles', ['action' => 'assign', 'email' => 'new@t.test', 'role' => 'admin'], $sa)->assertOk()->assertJson(['already' => true]);
        $this->fn('manage-user-roles', ['action' => 'assign', 'email' => 'x@t.test', 'role' => 'owner'], $sa)->assertStatus(400);
        $this->postJson('/auth/v1/token?grant_type=password', ['email' => 'new@t.test', 'password' => 'abcdef1'], ['apikey' => 'x'])->assertOk();
        $this->fn('manage-user-roles', ['action' => 'set_password', 'email' => 'new@t.test', 'password' => 'zzzzzz9'], $sa)->assertOk();
        $this->postJson('/auth/v1/token?grant_type=password', ['email' => 'new@t.test', 'password' => 'zzzzzz9'], ['apikey' => 'x'])->assertOk();

        $roleId = DB::table('user_roles')->where('user_id', $this->sa)->where('role', 'super_admin')->value('id');
        $this->fn('manage-user-roles', ['action' => 'remove', 'id' => $roleId], $sa)->assertStatus(403)->assertJson(['error' => 'Cannot remove the last Super Admin']);
    }

    public function test_manage_team_invite_update_reset_remove(): void
    {
        $admin = $this->user('a3333333-3333-4333-8333-333333333333', 'admin@t.test', 'admin');
        $i = $this->fn('manage-team', ['action' => 'invite', 'email' => 'mate@t.test', 'password' => 'secret12', 'role' => 'staff', 'display_name' => 'Mate'], $admin)->assertOk()->json();
        $this->assertSame('Mate', DB::table('team_profiles')->where('user_id', $i['user_id'])->value('display_name'));
        $this->fn('manage-team', ['action' => 'invite', 'email' => 'boss@t.test', 'password' => 'secret12', 'role' => 'super_admin'], $admin)->assertStatus(403);
        $this->fn('manage-team', ['action' => 'update_profile', 'user_id' => $i['user_id'], 'phone' => '0171'], $admin)->assertOk();
        $this->assertSame('0171', DB::table('team_profiles')->where('user_id', $i['user_id'])->value('phone'));
        $this->fn('manage-team', ['action' => 'reset_password', 'user_id' => $i['user_id'], 'new_password' => 'abc'], $admin)->assertStatus(400);
        $this->fn('manage-team', ['action' => 'reset_password', 'user_id' => $i['user_id'], 'new_password' => 'brandnew1'], $admin)->assertOk();
        $this->postJson('/auth/v1/token?grant_type=password', ['email' => 'mate@t.test', 'password' => 'brandnew1'], ['apikey' => 'x'])->assertOk();
        $e = $this->fn('manage-team', ['action' => 'get_emails', 'user_ids' => [$i['user_id']]], $admin)->assertOk()->json();
        $this->assertSame('mate@t.test', $e['emails'][$i['user_id']]);
        $this->fn('manage-team', ['action' => 'remove', 'user_id' => $i['user_id']], $admin)->assertOk();
        $this->assertSame(0, DB::table('user_roles')->where('user_id', $i['user_id'])->count());
        $this->assertSame(0, (int) DB::table('team_profiles')->where('user_id', $i['user_id'])->value('is_active'));
    }

    public function test_abandoned_checkout_lifecycle(): void
    {
        $save = ['action' => 'save', 'session_id' => 'sess-12345678', 'phone' => '01711222333', 'name' => 'Rahim', 'address' => 'Mirpur 10, Dhaka', 'district' => 'Dhaka', 'quantity' => 2, 'total' => 3000];
        $this->fn('abandoned-checkout', ['action' => 'save', 'phone' => '123'] + $save)->assertStatus(400);
        $r = $this->fn('abandoned-checkout', $save)->assertOk()->json();
        $this->assertTrue($r['created']);
        $row = DB::table('abandoned_checkouts')->where('id', $r['id'])->first();
        $this->assertSame('8801711222333', $row->phone);
        $this->assertSame('draft', $row->status);
        $this->assertSame(2, (int) $row->quantity);
        $this->assertTrue($this->fn('abandoned-checkout', $save)->json()['rateLimited']);
        $this->fn('abandoned-checkout', ['action' => 'abandon', 'phone' => '01711222333'])->assertOk();
        $this->assertSame('incomplete', DB::table('abandoned_checkouts')->where('id', $r['id'])->value('status'));
        $this->fn('abandoned-checkout', ['action' => 'cleanup', 'phone' => '01711222333', 'order_id' => $this->orderId])->assertOk();
        $this->assertSame('converted', DB::table('abandoned_checkouts')->where('id', $r['id'])->value('status'));
        $this->assertSame($this->orderId, DB::table('abandoned_checkouts')->where('id', $r['id'])->value('converted_order_id'));
        $this->assertSame(0, $this->fn('abandoned-checkout', ['action' => 'expire'])->json()['expired']);
    }

    public function test_send_sms_and_retry_worker(): void
    {
        $this->setting('sms_config', ['is_enabled' => true, 'api_key' => 'k', 'sender_id' => 's']);
        Http::fake(['bulksmsbd.net/*' => Http::sequence()->push(['response_code' => 202])->push(['response_code' => 1007, 'error_message' => 'low balance'])->push(['response_code' => 202])]);
        $this->fn('send-sms', ['phone' => '01711000001', 'message' => 'hi'])->assertStatus(401);
        $this->fn('send-sms', ['phone' => '01711000001', 'message' => 'hi'], $this->service())->assertOk()->assertJson(['success' => true]);
        $this->assertSame('sent', DB::table('sms_logs')->where('phone_number', '01711000001')->value('status'));
        $this->fn('send-sms', ['phone' => '01711000002', 'message' => 'yo'], $this->service())->assertStatus(500);
        $failed = DB::table('sms_logs')->where('phone_number', '01711000002')->first();
        $this->assertSame('failed', $failed->status);
        $this->assertSame('low balance', $failed->error_message);

        $this->fn('sms-retry', [], ['Authorization' => 'Bearer nope'])->assertStatus(401);
        $out = $this->fn('sms-retry', [], $this->service())->assertOk()->json();
        $this->assertSame(1, $out['sent']);
        $this->assertSame('sent', DB::table('sms_logs')->where('id', $failed->id)->value('status'));
        $this->assertSame(1, (int) DB::table('sms_logs')->where('id', $failed->id)->value('retry_count'));
    }

    public function test_order_status_notification_sms_dedupe_auth_and_tracking_fanout(): void
    {
        $this->order();
        $this->setting('sms_config', ['is_enabled' => true, 'api_key' => 'k', 'sender_id' => 's', 'language' => 'en', 'notify_on' => ['pending', 'confirmed'],
            'admin_notify_enabled' => true, 'admin_notify_phones' => '01799000001, 01799000002']);
        $this->setting('site_info', ['name_en' => 'Natural Care', 'domain' => 'naturalcareltd.com']);
        Http::fake(['bulksmsbd.net/*' => Http::response(['response_code' => 202]), 'graph.facebook.com/*' => Http::response(['events_received' => 1, 'fbtrace_id' => 'T1']),
            'business-api.tiktok.com/*' => Http::response(['code' => 0])]);

        $r = $this->fn('order-status-notification', ['order_id' => $this->orderId, 'new_status' => 'pending'])->assertOk()->json();
        $this->assertTrue($r['customer_sms']);
        $this->assertCount(2, $r['admin_sms']);
        $msg = DB::table('sms_logs')->where('type', 'customer')->value('message');
        $this->assertStringContainsString('Karim', $msg);
        $this->assertStringContainsString('#777', $msg);
        $this->assertStringNotContainsString('{', $msg);
        $again = $this->fn('order-status-notification', ['order_number' => '777', 'new_status' => 'pending'])->assertOk()->json();
        $this->assertFalse($again['customer_sms']);
        $this->fn('order-status-notification', ['order_id' => $this->orderId, 'new_status' => 'confirmed'])->assertStatus(401);

        $this->setting('meta_tracking_config', ['pixel_id' => '123', 'capi_access_token' => 'tok', 'server_capi_enabled' => true]);
        $this->setting('tiktok_tracking_config', ['pixel_id' => 'tt', 'access_token' => 'tk', 'events_api_enabled' => true]);
        $c = $this->fn('order-status-notification', ['order_id' => $this->orderId, 'new_status' => 'confirmed'], $this->service())->assertOk()->json();
        $this->assertTrue($c['customer_sms']);
        $this->assertTrue($c['meta_capi']['sent']);
        $this->assertSame('ok', $c['meta_capi']['validation']);
        $this->assertSame(1560, $c['meta_capi']['value_sent']);
        $this->assertTrue($c['tiktok_eapi']['sent']);
        Http::assertSent(fn ($q) => str_contains($q->url(), 'graph.facebook.com') && $q['data'][0]['event_name'] === 'OrderConfirmed'
            && $q['data'][0]['event_id'] === 'order_confirmed:'.$this->orderId && $q['data'][0]['custom_data']['value'] == 1560 && isset($q['data'][0]['user_data']['ph'][0]));
        $this->assertSame(1, DB::table('tracking_event_logs')->where('status', 'success')->count());
        $this->assertSame('sent', DB::table('meta_status_events')->where('order_id', $this->orderId)->value('status'));
        $again = $this->fn('order-status-notification', ['order_id' => $this->orderId, 'new_status' => 'confirmed'], $this->service())->json();
        $this->assertSame('already_sent', $again['meta_capi']['skipped']);
    }

    public function test_meta_capi_guards(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'bad token']], 400)]);
        $ev = ['event_name' => 'Purchase', 'event_id' => 'purchase_1', 'event_source_url' => 'https://evil.example/x', 'custom_data' => ['value' => 100]];
        $this->fn('meta-capi', $ev)->assertOk()->assertJson(['skipped' => true, 'reason' => 'non_production_host']);
        $ev['event_source_url'] = 'https://naturalcareltd.com/p';
        $this->fn('meta-capi', $ev)->assertStatus(404);
        $this->setting('meta_tracking_config', ['pixel_id' => '123', 'capi_access_token' => 'tok', 'server_capi_enabled' => true]);
        $bad = $ev;
        $bad['custom_data'] = ['value' => 'abc'];
        $this->fn('meta-capi', $bad)->assertOk()->assertJson(['skipped' => true, 'reason' => 'invalid_value']);
        $this->assertSame(1, DB::table('tracking_alerts')->where('kind', 'tracking_payload_invalid')->count());
        $this->fn('meta-capi', ['event_name' => 'Purchase', 'event_id' => 'purchase_2', 'event_source_url' => 'https://naturalcareltd.com/p', 'custom_data' => ['value' => '৳1,250']])
            ->assertStatus(502)->assertJson(['success' => false]);
        $this->assertSame(1, DB::table('tracking_event_queue')->where('event_id', 'purchase_2')->count());
    }
}
