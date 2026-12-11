<?php

namespace App\Edge;

use App\Supa\Casts;
use App\Supa\Http\AuthController;
use App\Supa\Jwt;
use Illuminate\Support\Facades\DB;

/**
 * GoTrue admin API equivalents (supabase.auth.admin.* and auth.getUser) over the `users` table.
 * Every method returns ['data' => ..., 'error' => null|['message'=>..,'status'=>..,'code'=>..]] like supabase-js.
 */
class AuthAdmin
{
    private static function err(string $msg, int $status = 400, string $code = 'unexpected_failure'): array
    {
        return ['data' => null, 'error' => ['message' => $msg, 'status' => $status, 'code' => $code]];
    }

    private static function row(?object $u): ?array
    {
        return $u ? AuthController::userJson($u) : null;
    }

    /** supabase.auth.getUser(jwt): validates signature, expiry and that the session still exists. */
    public function getUser(?string $token): array
    {
        if (! $token) {
            return self::err('Auth session missing!', 400, 'session_missing');
        }
        $claims = Jwt::decode($token);
        if ($claims === null || ($claims['role'] ?? null) !== 'authenticated' || empty($claims['sub'])) {
            return self::err('invalid JWT: unable to parse or verify signature', 401, 'bad_jwt');
        }
        $sid = $claims['session_id'] ?? null;
        if ($sid && ! DB::table('auth_sessions')->where('id', $sid)->exists()) {
            return self::err('Session from session_id claim in JWT does not exist', 403, 'session_not_found');
        }
        $u = DB::table('users')->where('id', $claims['sub'])->first();
        if (! $u) {
            return self::err('User from sub claim in JWT does not exist', 403, 'user_not_found');
        }

        return ['data' => ['user' => self::row($u)], 'error' => null];
    }

    public function getUserById(string $id): array
    {
        $u = DB::table('users')->where('id', $id)->first();

        return $u ? ['data' => ['user' => self::row($u)], 'error' => null] : self::err('User not found', 404, 'user_not_found');
    }

    public function listUsers(array $o = []): array
    {
        $page = max(1, (int) ($o['page'] ?? 1));
        $per = max(1, min(1000, (int) ($o['perPage'] ?? 50)));
        $rows = DB::table('users')->orderBy('created_at')->orderBy('id')->offset(($page - 1) * $per)->limit($per)->get();
        $total = DB::table('users')->count();

        return ['data' => ['users' => $rows->map(fn ($u) => self::row($u))->all(), 'aud' => 'authenticated', 'total' => $total], 'error' => null];
    }

    /** Case-insensitive lookup by e-mail. */
    public function findByEmail(string $email): ?array
    {
        $u = DB::table('users')->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();

        return self::row($u);
    }

    /** @param array{email?:string,password?:string,email_confirm?:bool,user_metadata?:array,app_metadata?:array,id?:string} $a */
    public function createUser(array $a): array
    {
        $email = strtolower(trim((string) ($a['email'] ?? '')));
        if ($email === '') {
            return self::err('To create a user, either email or phone must be provided', 422, 'validation_failed');
        }
        if (DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return self::err('A user with this email address has already been registered', 422, 'email_exists');
        }
        $pw = (string) ($a['password'] ?? bin2hex(random_bytes(16)));
        $now = Casts::nowUtc();
        $id = $a['id'] ?? Casts::uuid();
        $app = ($a['app_metadata'] ?? []) + ['provider' => 'email', 'providers' => ['email']];
        DB::table('users')->insert([
            'id' => $id, 'name' => null, 'email' => $email,
            'email_verified_at' => ! empty($a['email_confirm']) ? $now : null,
            'password' => password_hash($pw, PASSWORD_BCRYPT),
            'user_metadata' => json_encode(U::obj($a['user_metadata'] ?? []), Out::JSON_FLAGS),
            'app_metadata' => json_encode($app, Out::JSON_FLAGS),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return ['data' => ['user' => self::row(DB::table('users')->where('id', $id)->first())], 'error' => null];
    }

    /** @param array{email?:string,password?:string,email_confirm?:bool,user_metadata?:array,app_metadata?:array,ban_duration?:string} $a */
    public function updateUserById(string $id, array $a): array
    {
        $u = DB::table('users')->where('id', $id)->first();
        if (! $u) {
            return self::err('User not found', 404, 'user_not_found');
        }
        $set = [];
        if (array_key_exists('password', $a) && $a['password'] !== null) {
            $set['password'] = password_hash((string) $a['password'], PASSWORD_BCRYPT);
        }
        if (array_key_exists('email', $a) && $a['email'] !== null) {
            $email = strtolower(trim((string) $a['email']));
            if (DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->where('id', '<>', $id)->exists()) {
                return self::err('A user with this email address has already been registered', 422, 'email_exists');
            }
            $set['email'] = $email;
        }
        if (! empty($a['email_confirm']) && $u->email_verified_at === null) {
            $set['email_verified_at'] = Casts::nowUtc();
        }
        if (array_key_exists('user_metadata', $a) && is_array($a['user_metadata'])) {
            $cur = json_decode((string) ($u->user_metadata ?? '{}'), true) ?: [];
            $set['user_metadata'] = json_encode(U::obj(array_replace($cur, $a['user_metadata'])), Out::JSON_FLAGS);
        }
        if (array_key_exists('app_metadata', $a) && is_array($a['app_metadata'])) {
            $cur = json_decode((string) ($u->app_metadata ?? '{}'), true) ?: [];
            $set['app_metadata'] = json_encode(U::obj(array_replace($cur, $a['app_metadata'])), Out::JSON_FLAGS);
        }
        if (array_key_exists('ban_duration', $a)) {
            $d = (string) $a['ban_duration'];
            if ($d === 'none') {
                $set['banned_until'] = null;
            } elseif (preg_match('/^(\d+)(h|m|s)$/', $d, $m)) {
                $sec = (int) $m[1] * ['h' => 3600, 'm' => 60, 's' => 1][$m[2]];
                $set['banned_until'] = gmdate('Y-m-d H:i:s', time() + $sec).'.000000';
            }
        }
        if ($set) {
            $set['updated_at'] = Casts::nowUtc();
            DB::table('users')->where('id', $id)->update($set);
        }

        return ['data' => ['user' => self::row(DB::table('users')->where('id', $id)->first())], 'error' => null];
    }

    public function deleteUser(string $id): array
    {
        DB::table('auth_sessions')->where('user_id', $id)->delete();
        DB::table('users')->where('id', $id)->delete();

        return ['data' => null, 'error' => null];
    }
}
