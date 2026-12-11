<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** GoTrue-compatible /auth/v1 behaviour that auth-js relies on. */
class SupaAuthTest extends TestCase
{
    use DatabaseTransactions;

    private string $uid = '99999999-9999-4999-8999-999999999999';

    protected function setUp(): void
    {
        parent::setUp();
        // a Supabase-style $2a$ bcrypt hash must keep working unchanged
        $hash = str_replace('$2y$', '$2a$', password_hash('secret-pw', PASSWORD_BCRYPT));
        $now = gmdate('Y-m-d H:i:s');
        DB::table('users')->insert(['id' => $this->uid, 'email' => 'Staff@Shop.test', 'password' => $hash, 'email_verified_at' => $now,
            'user_metadata' => '{"email_verified":true}', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('user_roles')->insert(['id' => '88888888-0000-4000-8000-000000000001', 'user_id' => $this->uid, 'role' => 'staff']);
    }

    private function login(string $pw = 'secret-pw')
    {
        return $this->postJson('/auth/v1/token?grant_type=password', ['email' => 'staff@shop.test', 'password' => $pw], ['apikey' => 'anon']);
    }

    public function test_password_sign_in_returns_a_supabase_session_usable_for_rls(): void
    {
        $this->login('wrong')->assertStatus(400)->assertJson(['code' => 'invalid_credentials', 'msg' => 'Invalid login credentials']);
        $s = $this->login()->assertOk()->json();
        $this->assertSame('bearer', $s['token_type']);
        $this->assertSame($this->uid, $s['user']['id']);
        $this->assertSame(['email_verified' => true], $s['user']['user_metadata']);
        $this->assertNotNull(DB::table('users')->where('id', $this->uid)->value('last_sign_in_at'));
        // the access token works against /rest/v1 as an authenticated staff member
        $this->get('/rest/v1/user_roles?select=role', ['Authorization' => 'Bearer '.$s['access_token'], 'apikey' => 'anon'])
            ->assertOk()->assertExactJson([['role' => 'staff']]);
        $this->get('/auth/v1/user', ['Authorization' => 'Bearer '.$s['access_token']])->assertOk()->assertJson(['id' => $this->uid, 'aud' => 'authenticated']);
    }

    public function test_refresh_token_rotates_and_reuse_is_rejected_after_grace(): void
    {
        $s = $this->login()->json();
        $n = $this->postJson('/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $s['refresh_token']])->assertOk()->json();
        $this->assertNotSame($s['refresh_token'], $n['refresh_token']);
        DB::table('auth_refresh_tokens')->where('token_hash', hash('sha256', $s['refresh_token']))->update(['updated_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->postJson('/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $s['refresh_token']])
            ->assertStatus(400)->assertJson(['code' => 'refresh_token_already_used']);
    }

    public function test_update_password_and_logout(): void
    {
        $s = $this->login()->json();
        $h = ['Authorization' => 'Bearer '.$s['access_token']];
        $this->putJson('/auth/v1/user', ['password' => '123'], $h)->assertStatus(422)->assertJson(['code' => 'weak_password']);
        $this->putJson('/auth/v1/user', ['password' => 'secret-pw'], $h)->assertStatus(422)->assertJson(['code' => 'same_password']);
        $this->putJson('/auth/v1/user', ['password' => 'new-secret-pw'], $h)->assertOk();
        $this->login('new-secret-pw')->assertOk();
        $this->post('/auth/v1/logout?scope=local', [], $h)->assertNoContent();
        $this->get('/auth/v1/user', $h)->assertStatus(403)->assertJson(['code' => 'session_not_found']);
    }

    public function test_recovery_email_and_verify_redirect_carry_a_recovery_session(): void
    {
        Mail::fake();
        config(['app.url' => 'https://staging.naturalcareltd.com/api']);
        $this->postJson('/auth/v1/recover', ['email' => 'staff@shop.test', 'redirect_to' => 'https://staging.naturalcareltd.com/admin/reset-password'])->assertOk();
        $this->postJson('/auth/v1/recover', ['email' => 'nobody@shop.test'])->assertOk();   // no account enumeration
        $token = bin2hex(random_bytes(24));
        DB::table('auth_one_time_tokens')->insert(['token_hash' => hash('sha256', $token), 'user_id' => $this->uid, 'type' => 'recovery',
            'redirect_to' => 'https://staging.naturalcareltd.com/admin/reset-password', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 600), 'created_at' => gmdate('Y-m-d H:i:s')]);
        $r = $this->get('/auth/v1/verify?type=recovery&token='.$token.'&redirect_to=https://evil.example/x');
        $r->assertRedirect();
        $loc = $r->headers->get('Location');
        $this->assertStringStartsWith('https://staging.naturalcareltd.com/admin/reset-password#access_token=', $loc);
        $this->assertStringContainsString('type=recovery', $loc);
        // single use
        $this->assertStringContainsString('error_code=otp_expired', $this->get('/auth/v1/verify?type=recovery&token='.$token)->headers->get('Location'));
    }
}
