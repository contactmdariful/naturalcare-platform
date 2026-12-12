<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Self-service profile for any signed-in staff member (new in the Laravel build; the Supabase app only had manager-side editing):
 * get / update_profile (name, phone, picture) / change_password / change_email. Password and e-mail changes need the current password.
 */
class MyProfile extends EdgeFn
{
    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        try {
            if (! $req->header('authorization')) {
                return Out::json(['error' => 'No authorization header'], 401);
            }
            $auth = new AuthAdmin;
            $u = $auth->getUser($req->bearer());
            $uid = $u['data']['user']['id'] ?? null;
            if ($u['error'] || ! $uid) {
                return Out::json(['error' => 'Unauthorized'], 401);
            }
            if (! DB::table('user_roles')->where('user_id', $uid)->exists()) {
                return Out::json(['error' => 'Staff only'], 403);
            }
            if (! $req->validJson() || ! is_array($body = $req->json())) {
                return Out::json(['error' => 'Invalid request'], 400);
            }
            $action = $body['action'] ?? null;
            $admin = Sb::admin();
            $user = DB::table('users')->where('id', $uid)->first();

            if ($action === 'get') {
                return Out::json(['success' => true, 'profile' => $this->profile($uid, $user->email)]);
            }

            if ($action === 'update_profile') {
                $set = ['updated_at' => gmdate('Y-m-d H:i:s').'.000000'];
                if (array_key_exists('display_name', $body)) {
                    $n = trim((string) $body['display_name']);
                    if ($n === '' || mb_strlen($n) > 80) {
                        return Out::json(['error' => 'Name is required (max 80 characters)'], 400);
                    }
                    $set['display_name'] = $n;
                    $set['full_name'] = $n;  // the name shown on locks, notes and audit trails
                }
                if (array_key_exists('phone', $body)) {
                    $ph = trim((string) $body['phone']);
                    if (mb_strlen($ph) > 30) {
                        return Out::json(['error' => 'Phone is too long'], 400);
                    }
                    $set['phone'] = $ph === '' ? null : $ph;
                }
                if (array_key_exists('avatar_url', $body)) {
                    $a = (string) $body['avatar_url'];
                    if ($a !== '' && ! preg_match('#/storage/v1/object/(sign|public)/team-avatars/'.preg_quote($uid, '#').'/[^/?]+#', $a)) {
                        return Out::json(['error' => 'Invalid picture'], 400);
                    }
                    $set['avatar_url'] = $a === '' ? null : $a;
                }
                $exists = DB::table('team_profiles')->where('user_id', $uid)->exists();
                if ($exists) {
                    DB::table('team_profiles')->where('user_id', $uid)->update($set);
                } else {
                    $admin->from('team_profiles')->insert([['user_id' => $uid] + $set])->get();
                }

                return Out::json(['success' => true, 'profile' => $this->profile($uid, $user->email)]);
            }

            if ($action === 'change_password' || $action === 'change_email') {
                $key = 'my-profile:'.$uid;
                if (RateLimiter::tooManyAttempts($key, 5)) {
                    return Out::json(['error' => 'Too many attempts. Try again in a few minutes.'], 429);
                }
                if (! password_verify((string) ($body['current_password'] ?? ''), (string) $user->password)) {
                    RateLimiter::hit($key, 900);

                    return Out::json(['error' => 'Current password is incorrect'], 400);
                }
                RateLimiter::clear($key);
                if ($action === 'change_password') {
                    $np = (string) ($body['new_password'] ?? '');
                    if (mb_strlen($np) < 6) {
                        return Out::json(['error' => 'Password must be at least 6 characters'], 400);
                    }
                    if ($np === (string) $body['current_password']) {
                        return Out::json(['error' => 'New password must be different from the current one'], 400);
                    }
                    $r = $auth->updateUserById($uid, ['password' => $np]);
                    if ($r['error']) {
                        return Out::json(['error' => $r['error']['message']], 400);
                    }
                    // sign out every other device, keep this one
                    $sid = $req->ctx()->claims['session_id'] ?? null;
                    $q = DB::table('auth_sessions')->where('user_id', $uid);
                    if ($sid) {
                        $q->where('id', '<>', (string) $sid);
                    }
                    $q->delete();

                    return Out::json(['success' => true]);
                }
                $ne = strtolower(trim((string) ($body['new_email'] ?? '')));
                if (! filter_var($ne, FILTER_VALIDATE_EMAIL) || mb_strlen($ne) > 190) {
                    return Out::json(['error' => 'Enter a valid email address'], 400);
                }
                $r = $auth->updateUserById($uid, ['email' => $ne, 'email_confirm' => true]);
                if ($r['error']) {
                    return Out::json(['error' => $r['error']['message']], 400);
                }

                return Out::json(['success' => true, 'profile' => $this->profile($uid, $ne)]);
            }

            return Out::json(['error' => 'Invalid action'], 400);
        } catch (\Throwable $e) {
            report($e);

            return Out::json(['error' => 'Something went wrong'], 500);
        }
    }

    private function profile(string $uid, string $email): array
    {
        $p = DB::table('team_profiles')->where('user_id', $uid)->first();

        return ['email' => $email, 'display_name' => $p->display_name ?? $p->full_name ?? null, 'phone' => $p->phone ?? null, 'avatar_url' => $p->avatar_url ?? null];
    }
}
