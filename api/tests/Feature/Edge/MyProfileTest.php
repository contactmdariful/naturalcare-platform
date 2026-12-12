<?php

namespace Tests\Feature\Edge;

use App\Supa\Jwt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MyProfileTest extends EdgeTestCase
{
    private string $me = 'a7777777-7777-4777-8777-777777777777';

    private string $other = 'a8888888-8888-4888-8888-888888888888';

    private function user(string $id, string $email, string $role = 'staff'): array
    {
        $now = gmdate('Y-m-d H:i:s');
        DB::table('users')->insert(['id' => $id, 'email' => $email, 'password' => password_hash('pw123456', PASSWORD_BCRYPT), 'email_verified_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        if ($role) {
            DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'role' => $role]);
        }

        return ['Authorization' => 'Bearer '.Jwt::encode(['role' => 'authenticated', 'sub' => $id, 'aud' => 'authenticated', 'exp' => time() + 600])];
    }

    public function test_staff_manage_their_own_profile_password_and_email(): void
    {
        $h = $this->user($this->me, 'rina@t.test');
        $this->user($this->other, 'taken@t.test');

        $this->fn('my-profile', ['action' => 'get'])->assertStatus(401);
        $p = $this->fn('my-profile', ['action' => 'get'], $h)->assertOk()->json('profile');
        $this->assertSame('rina@t.test', $p['email']);

        // name + phone + picture (only a picture of their own folder is accepted)
        $this->fn('my-profile', ['action' => 'update_profile', 'display_name' => '  '], $h)->assertStatus(400);
        $this->fn('my-profile', ['action' => 'update_profile', 'avatar_url' => "https://x.test/api/storage/v1/object/sign/team-avatars/{$this->other}/avatar.png?token=a"], $h)->assertStatus(400);
        $url = "https://x.test/api/storage/v1/object/sign/team-avatars/{$this->me}/avatar.png?token=a";
        $p = $this->fn('my-profile', ['action' => 'update_profile', 'display_name' => 'Rina Akter', 'phone' => '01711000000', 'avatar_url' => $url], $h)->assertOk()->json('profile');
        $this->assertSame(['Rina Akter', '01711000000', $url], [$p['display_name'], $p['phone'], $p['avatar_url']]);
        $this->assertSame('Rina Akter', \App\Supa\Funcs::staffDisplayName($this->me));  // shows on locks, notes and audit trails
        $this->fn('my-profile', ['action' => 'update_profile', 'display_name' => 'Rina A.'], $h)->assertOk();  // second save updates the same row
        $this->assertSame(1, DB::table('team_profiles')->where('user_id', $this->me)->count());
        $this->assertSame('Rina A.', \App\Supa\Funcs::staffDisplayName($this->me));

        // password: needs the current one
        $this->fn('my-profile', ['action' => 'change_password', 'current_password' => 'wrong', 'new_password' => 'newpass12'], $h)->assertStatus(400);
        $this->fn('my-profile', ['action' => 'change_password', 'current_password' => 'pw123456', 'new_password' => 'abc'], $h)->assertStatus(400);
        $this->fn('my-profile', ['action' => 'change_password', 'current_password' => 'pw123456', 'new_password' => 'pw123456'], $h)->assertStatus(400);
        $this->fn('my-profile', ['action' => 'change_password', 'current_password' => 'pw123456', 'new_password' => 'newpass12'], $h)->assertOk();
        $this->postJson('/auth/v1/token?grant_type=password', ['email' => 'rina@t.test', 'password' => 'newpass12'], ['apikey' => 'x'])->assertOk();
        $this->postJson('/auth/v1/token?grant_type=password', ['email' => 'rina@t.test', 'password' => 'pw123456'], ['apikey' => 'x'])->assertStatus(400);

        // email: needs the password, valid, and not already used
        $this->fn('my-profile', ['action' => 'change_email', 'current_password' => 'newpass12', 'new_email' => 'not-an-email'], $h)->assertStatus(400);
        $this->fn('my-profile', ['action' => 'change_email', 'current_password' => 'newpass12', 'new_email' => 'taken@t.test'], $h)->assertStatus(400);
        $this->fn('my-profile', ['action' => 'change_email', 'current_password' => 'nope', 'new_email' => 'rina2@t.test'], $h)->assertStatus(400);
        $this->fn('my-profile', ['action' => 'change_email', 'current_password' => 'newpass12', 'new_email' => 'Rina2@T.test'], $h)->assertOk();
        $this->postJson('/auth/v1/token?grant_type=password', ['email' => 'rina2@t.test', 'password' => 'newpass12'], ['apikey' => 'x'])->assertOk();
    }

    public function test_wrong_password_attempts_are_limited_and_non_staff_are_refused(): void
    {
        $h = $this->user($this->me, 'rina@t.test');
        for ($i = 0; $i < 5; $i++) {
            $this->fn('my-profile', ['action' => 'change_password', 'current_password' => 'bad', 'new_password' => 'newpass12'], $h)->assertStatus(400);
        }
        $this->fn('my-profile', ['action' => 'change_password', 'current_password' => 'pw123456', 'new_password' => 'newpass12'], $h)->assertStatus(429);

        $cust = $this->user('a9999999-9999-4999-8999-999999999999', 'cust@t.test', '');
        $this->fn('my-profile', ['action' => 'get'], $cust)->assertStatus(403);
    }
}
