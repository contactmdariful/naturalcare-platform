<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of manage-team (super_admin / admin): invite, update, update_profile, reset_password, update_email, remove, get_emails. */
class ManageTeam extends EdgeFn
{
    private function rolesOf(Sb $admin, string $uid): array
    {
        return array_column($admin->from('user_roles')->select('role')->eq('user_id', $uid)->get()->data ?? [], 'role');
    }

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
            $admin = Sb::admin();
            $caller = $this->rolesOf($admin, $uid);
            $isSuper = in_array('super_admin', $caller, true);
            if (! $isSuper && ! in_array('admin', $caller, true)) {
                return Out::json(['error' => 'Only Super Admin or Admin can manage team'], 403);
            }
            if (! $req->validJson() || ! is_array($body = $req->json())) {
                return Out::json(['error' => 'Unexpected end of JSON input'], 500);
            }
            $action = $body['action'] ?? null;
            $has = fn (string $k) => array_key_exists($k, $body);

            if ($action === 'invite') {
                $email = $body['email'] ?? null;
                $password = $body['password'] ?? null;
                $role = $body['role'] ?? null;
                if (! $email || ! $password || ! $role) {
                    return Out::json(['error' => 'Email, password, and role are required'], 400);
                }
                if ($role === 'super_admin' && ! $isSuper) {
                    return Out::json(['error' => 'Only Super Admin can create Super Admin users'], 403);
                }
                $c = $auth->createUser(['email' => $email, 'password' => $password, 'email_confirm' => true]);
                if ($c['error']) {
                    return Out::json(['error' => $c['error']['message']], 400);
                }
                $nid = $c['data']['user']['id'];
                $ri = $admin->from('user_roles')->insert([['user_id' => $nid, 'role' => $role]])->get();
                if ($ri->error) {
                    return Out::json(['error' => $ri->error['message']], 400);
                }
                $admin->from('team_profiles')->insert([['user_id' => $nid, 'display_name' => ($body['display_name'] ?? null) ?: explode('@', (string) $email)[0], 'is_active' => true]])->get();

                return Out::json(['success' => true, 'user_id' => $nid]);
            }

            if ($action === 'update') {
                $target = $body['user_id'] ?? null;
                if (! $target) {
                    return Out::json(['error' => 'user_id is required'], 400);
                }
                if (! empty($body['role'])) {
                    $admin->from('user_roles')->delete()->eq('user_id', $target)->neq('role', 'super_admin')->get();
                    $admin->from('user_roles')->insert([['user_id' => $target, 'role' => $body['role']]])->get();
                }
                $upd = [];
                foreach (['is_active', 'display_name'] as $k) {
                    if ($has($k)) {
                        $upd[$k] = $body[$k];
                    }
                }
                if ($upd) {
                    $ex = $admin->from('team_profiles')->select('id')->eq('user_id', $target)->single()->data;
                    if ($ex) {
                        $admin->from('team_profiles')->update($upd)->eq('user_id', $target)->get();
                    } else {
                        $admin->from('team_profiles')->insert([['user_id' => $target] + $upd])->get();
                    }
                }

                return Out::json(['success' => true]);
            }

            if ($action === 'update_profile') {
                $target = $body['user_id'] ?? null;
                if (! $target) {
                    return Out::json(['error' => 'user_id is required'], 400);
                }
                $pu = [];
                foreach (['display_name', 'phone', 'address', 'designation', 'emergency_contact', 'notes', 'avatar_url'] as $k) {
                    if ($has($k)) {
                        $pu[$k] = $body[$k];
                    }
                }
                $pu['updated_at'] = U::iso();
                $ex = $admin->from('team_profiles')->select('id')->eq('user_id', $target)->single()->data;
                $r = $ex ? $admin->from('team_profiles')->update($pu)->eq('user_id', $target)->get()
                    : $admin->from('team_profiles')->insert([['user_id' => $target] + $pu])->get();
                if ($r->error) {
                    return Out::json(['error' => $r->error['message']], 400);
                }

                return Out::json(['success' => true]);
            }

            if ($action === 'reset_password') {
                $target = $body['user_id'] ?? null;
                $np = $body['new_password'] ?? null;
                if (! $target || ! $np) {
                    return Out::json(['error' => 'user_id and new_password are required'], 400);
                }
                if (mb_strlen((string) $np) < 6) {
                    return Out::json(['error' => 'Password must be at least 6 characters'], 400);
                }
                if (in_array('super_admin', $this->rolesOf($admin, $target), true) && ! $isSuper) {
                    return Out::json(['error' => 'Only Super Admin can reset Super Admin password'], 403);
                }
                $r = $auth->updateUserById($target, ['password' => $np]);
                if ($r['error']) {
                    return Out::json(['error' => $r['error']['message']], 400);
                }

                return Out::json(['success' => true]);
            }

            if ($action === 'update_email') {
                $target = $body['user_id'] ?? null;
                $ne = $body['new_email'] ?? null;
                if (! $target || ! $ne) {
                    return Out::json(['error' => 'user_id and new_email are required'], 400);
                }
                if (in_array('super_admin', $this->rolesOf($admin, $target), true) && ! $isSuper) {
                    return Out::json(['error' => 'Only Super Admin can change Super Admin email'], 403);
                }
                $r = $auth->updateUserById($target, ['email' => $ne, 'email_confirm' => true]);
                if ($r['error']) {
                    return Out::json(['error' => $r['error']['message']], 400);
                }

                return Out::json(['success' => true]);
            }

            if ($action === 'remove') {
                $target = $body['user_id'] ?? null;
                if (! $target) {
                    return Out::json(['error' => 'user_id is required'], 400);
                }
                if (in_array('super_admin', $this->rolesOf($admin, $target), true)) {
                    return Out::json(['error' => 'Cannot remove a Super Admin'], 403);
                }
                $admin->from('user_roles')->delete()->eq('user_id', $target)->get();
                $admin->from('team_profiles')->update(['is_active' => false])->eq('user_id', $target)->get();

                return Out::json(['success' => true]);
            }

            if ($action === 'get_emails') {
                $ids = $body['user_ids'] ?? null;
                if (! is_array($ids) || ! array_is_list($ids)) {
                    return Out::json(['error' => 'user_ids array is required'], 400);
                }
                $map = [];
                foreach ($ids as $id) {
                    $e = $auth->getUserById((string) $id)['data']['user']['email'] ?? null;
                    if ($e) {
                        $map[$id] = $e;
                    }
                }

                return Out::json(['emails' => U::obj($map)]);
            }

            return Out::json(['error' => 'Invalid action'], 400);
        } catch (\Throwable $e) {
            return Out::json(['error' => $e->getMessage()], 500);
        }
    }
}
