<?php

namespace Tests\Feature\Edge;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class CustomerAuthTest extends EdgeTestCase
{
    public function test_otp_disabled_then_full_login_flow_with_session_usable_on_auth_api(): void
    {
        $r = $this->fn('customer-auth', ['action' => 'send-otp', 'phone' => '01712345678'])->json();
        $this->assertFalse($r['success']);
        $this->assertSame('OTP_DISABLED', $r['code']);

        $this->setting('sms_config', ['is_enabled' => true, 'api_key' => 'k', 'sender_id' => 's', 'checkout_otp_enabled' => true]);
        Http::fake(['bulksmsbd.net/*' => Http::response(['response_code' => 202])]);
        $r = $this->fn('customer-auth', ['action' => 'send-otp', 'phone' => '+880 1712345678'])->json();
        $this->assertTrue($r['success'], json_encode($r));
        Http::assertSent(fn ($req) => str_contains($req->url(), 'bulksmsbd.net') && $req['number'] === '8801712345678');

        $code = DB::table('customer_otps')->where('phone', '8801712345678')->value('otp_code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $bad = $this->fn('customer-auth', ['action' => 'verify-otp', 'phone' => '01712345678', 'otp' => '000000']);
        $bad->assertStatus(400);
        $this->assertSame(1, (int) DB::table('customer_otps')->where('phone', '8801712345678')->value('attempts'));

        $ok = $this->fn('customer-auth', ['action' => 'verify-otp', 'phone' => '01712345678', 'otp' => $code])->json();
        $this->assertTrue($ok['success'], json_encode($ok));
        $this->assertTrue($ok['needs_password_setup']);
        $this->assertNotEmpty($ok['otp_token']);
        $this->assertSame(1, DB::table('otp_verifications')->where('token_hash', hash('sha256', $ok['otp_token']))->count());

        // the issued session works against the GoTrue-compatible API
        $access = $ok['session']['access_token'];
        $u = $this->getJson('/auth/v1/user', ['Authorization' => "Bearer $access", 'apikey' => 'x'])->assertOk()->json();
        $this->assertSame('8801712345678@customer.local', $u['email']);

        $h = ['Authorization' => "Bearer $access"];
        $this->fn('customer-auth', ['action' => 'set-password', 'password' => 'abc'], $h)->assertStatus(400);
        $this->fn('customer-auth', ['action' => 'set-password', 'password' => 'secret123'], $h)->assertOk();
        $this->fn('customer-auth', ['action' => 'change-password', 'current_password' => 'wrong', 'new_password' => 'newpass1'], $h)->assertStatus(400);
        $this->fn('customer-auth', ['action' => 'change-password', 'current_password' => 'secret123', 'new_password' => 'newpass1'], $h)->assertOk();
        $this->postJson('/auth/v1/token?grant_type=password', ['email' => '8801712345678@customer.local', 'password' => 'newpass1'], ['apikey' => 'x'])->assertOk();

        // (get-profile/update-profile select customers.auth_user_id/email/city/area which never existed in the source schema; unused by the frontend)
        $this->fn('customer-auth', ['action' => 'get-profile'])->assertStatus(401);
    }

    public function test_reset_password_requires_otp_and_auto_register_is_idempotent(): void
    {
        $a = $this->fn('customer-auth', ['action' => 'auto-register', 'phone' => '01812345678'])->json();
        $this->assertTrue($a['success']);
        $this->assertFalse($a['existing']);
        $b = $this->fn('customer-auth', ['action' => 'auto-register', 'phone' => '01812345678'])->json();
        $this->assertTrue($b['existing']);
        $this->assertSame($a['user_id'], $b['user_id']);

        DB::table('customer_otps')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'phone' => '8801812345678', 'otp_code' => '123456',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 300), 'attempts' => 0]);
        $this->fn('customer-auth', ['action' => 'reset-password', 'phone' => '01812345678', 'otp' => '123456', 'new_password' => 'fresh123'])->assertOk();
        $this->postJson('/auth/v1/token?grant_type=password', ['email' => '8801812345678@customer.local', 'password' => 'fresh123'], ['apikey' => 'x'])->assertOk();
        $this->fn('customer-auth', ['action' => 'nope'])->assertStatus(400);
    }
}
