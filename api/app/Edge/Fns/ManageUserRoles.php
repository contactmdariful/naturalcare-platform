<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use Illuminate\Http\Response;

/** Port of manage-user-roles (super_admin only): list / assign / set_password / remove. */
class ManageUserRoles extends EdgeFn
{
    private const ALLOWED_ROLES = ['super_admin', 'admin', 'staff'];

    private function find(AuthAdmin $auth, string $email): ?string
    {
        $m = $auth->findByEmail($email);

        return $m['id'] ?? null;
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
            $roles = array_column($admin->from('user_roles')->select('role')->eq('user_id', $uid)->get()->data ?? [], 'role');
            if (! in_array('super_admin', $roles, true)) {
                return Out::json(['error' => 'Only Super Admin can manage user roles'], 403);
            }
            $body = $req->validJson() ? $req->json() : [];
            $body = is_array($body) ? $body : [];
            $action = $body['action'] ?? null;

            if ($action === 'list') {
                $r = $admin->from('user_roles')->select('id, user_id, role, created_at')->order('created_at', ['ascending' => false])->get();
                if ($r->error) {
                    return Out::json(['error' => $r->error['message']], 400);
                }
                $rows = $r->data ?? [];
                $emails = [];
                foreach (array_unique(array_column($rows, 'user_id')) as $id) {
                    $e = $auth->getUserById($id)['data']['user']['email'] ?? null;
                    if ($e) {
                        $emails[$id] = $e;
                    }
                }
                foreach ($rows as &$row) {
                    $row['email'] = $emails[$row['user_id']] ?? null;
                }

                return Out::json(['roles' => $rows]);
            }

            if ($action === 'assign') {
                $email = $body['email'] ?? null;
                $role = $body['role'] ?? null;
                $password = $body['password'] ?? null;
                if (! $email || ! $role) {
                    return Out::json(['error' => 'email and role required'], 400);
                }
                if (! in_array($role, self::ALLOWED_ROLES, true)) {
                    return Out::json(['error' => 'Invalid role'], 400);
                }
                $foundId = $this->find($auth, (string) $email);
                $created = false;
                if (! $foundId) {
                    $pw = is_string($password) && mb_strlen($password) >= 6 ? $password : bin2hex(random_bytes(16)).'A1!';
                    $c = $auth->createUser(['email' => $email, 'password' => $pw, 'email_confirm' => true]);
                    if ($c['error'] || empty($c['data']['user'])) {
                        return Out::json(['error' => $c['error']['message'] ?? 'Failed to create user'], 400);
                    }
                    $foundId = $c['data']['user']['id'];
                    $created = true;
                }
                $existing = $admin->from('user_roles')->select('id')->eq('user_id', $foundId)->eq('role', $role)->maybeSingle()->data;
                if ($existing) {
                    return Out::json(['success' => true, 'already' => true]);
                }
                $ins = $admin->from('user_roles')->insert([['user_id' => $foundId, 'role' => $role]])->get();
                if ($ins->error) {
                    return Out::json(['error' => $ins->error['message']], 400);
                }

                return Out::json(['success' => true, 'user_id' => $foundId, 'created' => $created]);
            }

            if ($action === 'set_password') {
                $password = $body['password'] ?? null;
                if (! $password || mb_strlen((string) $password) < 6) {
                    return Out::json(['error' => 'Password must be at least 6 characters'], 400);
                }
                if (mb_strlen((string) $password) > 128) {
                    return Out::json(['error' => 'Password too long'], 400);
                }
                $target = $body['user_id'] ?? null;
                if (! $target && ! empty($body['email'])) {
                    $target = $this->find($auth, (string) $body['email']);
                }
                if (! $target) {
                    return Out::json(['error' => 'User not found'], 404);
                }
                $up = $auth->updateUserById($target, ['password' => $password, 'email_confirm' => true]);
                if ($up['error']) {
                    return Out::json(['error' => $up['error']['message']], 400);
                }

                return Out::json(['success' => true, 'user_id' => $target]);
            }

            if ($action === 'remove') {
                $id = $body['id'] ?? null;
                if (! $id) {
                    return Out::json(['error' => 'id required'], 400);
                }
                $target = $admin->from('user_roles')->select('user_id, role')->eq('id', $id)->maybeSingle()->data;
                if (! $target) {
                    return Out::json(['error' => 'Role not found'], 404);
                }
                if ($target['role'] === 'super_admin') {
                    $cnt = $admin->from('user_roles')->select('id', ['count' => 'exact', 'head' => true])->eq('role', 'super_admin')->get()->count ?? 0;
                    if ($cnt <= 1) {
                        return Out::json(['error' => 'Cannot remove the last Super Admin'], 403);
                    }
                }
                $d = $admin->from('user_roles')->delete()->eq('id', $id)->get();
                if ($d->error) {
                    return Out::json(['error' => $d->error['message']], 400);
                }

                return Out::json(['success' => true]);
            }

            return Out::json(['error' => 'Invalid action'], 400);
        } catch (\Throwable $e) {
            return Out::json(['error' => $e->getMessage()], 500);
        }
    }
}
