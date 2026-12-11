<?php

namespace App\Supa\Http;

use App\Supa\Casts;
use App\Supa\Ctx;
use App\Supa\Jwt;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * GoTrue-compatible /auth/v1 for supabase-js (auth-js 2.x, implicit flow):
 * password sign-in, rotating refresh tokens, get/update user, sign-out,
 * password recovery e-mail + /verify redirect with the session in the URL
 * fragment (auth-js turns that into the PASSWORD_RECOVERY event).
 *
 * Existing Supabase accounts keep their bcrypt ($2a$) password hashes, so
 * every staff member signs in with the same email + password as before.
 */
class AuthController
{
    private const API_VERSION = '2024-01-01';

    private function err(int $status, string $code, string $msg): Response
    {
        return Respond::json(['code' => $code, 'error_code' => $code, 'msg' => $msg, 'message' => $msg], $status, ['X-Supabase-Api-Version' => self::API_VERSION]);
    }

    private function ok(mixed $data, int $status = 200): Response
    {
        return Respond::json($data, $status, ['X-Supabase-Api-Version' => self::API_VERSION]);
    }

    private function body(Request $r): array
    {
        $b = json_decode($r->getContent() ?: '{}', true);

        return is_array($b) ? $b : [];
    }

    private static function ts(?string $v): ?string
    {
        return $v === null ? null : Casts::timestamptz($v);
    }

    public static function userJson(object $u): array
    {
        $meta = json_decode((string) ($u->user_metadata ?? '{}'), true);
        $app = json_decode((string) ($u->app_metadata ?? '{}'), true);

        return [
            'id' => $u->id, 'aud' => 'authenticated', 'role' => 'authenticated', 'email' => $u->email,
            'email_confirmed_at' => self::ts($u->email_verified_at), 'phone' => '', 'confirmed_at' => self::ts($u->email_verified_at),
            'last_sign_in_at' => self::ts($u->last_sign_in_at ?? null),
            'app_metadata' => (object) (is_array($app) && $app ? $app : ['provider' => 'email', 'providers' => ['email']]),
            'user_metadata' => (object) (is_array($meta) ? $meta : []),
            'identities' => [], 'created_at' => self::ts($u->created_at), 'updated_at' => self::ts($u->updated_at), 'is_anonymous' => false,
        ];
    }

    private function issueSession(object $u, Request $r, ?string $sessionId = null, string $amrMethod = 'password'): array
    {
        return self::createSession($u, (string) $r->server('REMOTE_ADDR'), (string) $r->userAgent(), $sessionId, $amrMethod);
    }

    /** Creates (or refreshes) a session row and returns the GoTrue-shaped session payload. */
    public static function createSession(object $u, ?string $ip, ?string $userAgent, ?string $sessionId = null, string $amrMethod = 'password'): array
    {
        $now = time();
        $exp = $now + (int) config('supa.jwt_exp', 3600);
        if ($sessionId === null) {
            $sessionId = Casts::uuid();
            DB::table('auth_sessions')->insert(['id' => $sessionId, 'user_id' => $u->id, 'user_agent' => mb_substr((string) $userAgent, 0, 500),
                'ip' => $ip, 'created_at' => Casts::nowUtc(), 'refreshed_at' => Casts::nowUtc()]);
        } else {
            DB::table('auth_sessions')->where('id', $sessionId)->update(['refreshed_at' => Casts::nowUtc()]);
        }
        $refresh = bin2hex(random_bytes(16));
        DB::table('auth_refresh_tokens')->insert(['token_hash' => hash('sha256', $refresh), 'user_id' => $u->id, 'session_id' => $sessionId,
            'revoked' => 0, 'created_at' => Casts::nowUtc(), 'updated_at' => Casts::nowUtc()]);
        $user = self::userJson($u);
        $claims = [
            'iss' => rtrim((string) config('app.url'), '/').'/auth/v1', 'sub' => $u->id, 'aud' => 'authenticated', 'exp' => $exp, 'iat' => $now,
            'email' => $u->email, 'phone' => '', 'app_metadata' => $user['app_metadata'], 'user_metadata' => $user['user_metadata'],
            'role' => 'authenticated', 'aal' => 'aal1', 'amr' => [['method' => $amrMethod, 'timestamp' => $now]],
            'session_id' => $sessionId, 'is_anonymous' => false,
        ];

        return ['access_token' => Jwt::encode($claims), 'token_type' => 'bearer', 'expires_in' => $exp - $now, 'expires_at' => $exp,
            'refresh_token' => $refresh, 'user' => $user];
    }

    public function token(Request $r): Response
    {
        $grant = $r->query('grant_type');
        $b = $this->body($r);
        try {
            return match ($grant) {
                'password' => $this->passwordGrant($r, $b),
                'refresh_token' => $this->refreshGrant($r, $b),
                default => $this->err(400, 'validation_failed', 'Unsupported grant type'),
            };
        } catch (\Throwable $e) {
            report($e);

            return $this->err(500, 'unexpected_failure', 'Unexpected failure, please check server logs for more information');
        }
    }

    private function passwordGrant(Request $r, array $b): Response
    {
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        $password = (string) ($b['password'] ?? '');
        if ($email === '' || $password === '') {
            return $this->err(400, 'validation_failed', 'missing email or phone');
        }
        $key = 'auth-login:'.$r->server('REMOTE_ADDR');
        if (RateLimiter::tooManyAttempts($key, 30)) {
            return $this->err(429, 'over_request_rate_limit', 'Request rate limit reached');
        }
        RateLimiter::hit($key, 300);

        $u = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $u || ! password_verify($password, $u->password)) {
            return $this->err(400, 'invalid_credentials', 'Invalid login credentials');
        }
        if ($u->email_verified_at === null) {
            return $this->err(400, 'email_not_confirmed', 'Email not confirmed');
        }
        if ($u->banned_until !== null && strtotime($u->banned_until.' UTC') > time()) {
            return $this->err(400, 'user_banned', 'User is banned');
        }
        DB::table('users')->where('id', $u->id)->update(['last_sign_in_at' => Casts::nowUtc()]);
        $u = DB::table('users')->where('id', $u->id)->first();

        return $this->ok(DB::transaction(fn () => $this->issueSession($u, $r)));
    }

    private function refreshGrant(Request $r, array $b): Response
    {
        $token = (string) ($b['refresh_token'] ?? '');
        if ($token === '') {
            return $this->err(400, 'validation_failed', 'Refresh token is required');
        }

        return DB::transaction(function () use ($token, $r) {
            $row = DB::table('auth_refresh_tokens')->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (! $row) {
                return $this->err(400, 'refresh_token_not_found', 'Invalid Refresh Token: Refresh Token Not Found');
            }
            $u = DB::table('users')->where('id', $row->user_id)->first();
            $session = DB::table('auth_sessions')->where('id', $row->session_id)->first();
            if (! $u || ! $session) {
                return $this->err(400, 'session_not_found', 'Invalid Refresh Token: Session Not Found');
            }
            if ($row->revoked) {
                // GoTrue reuse interval: a token used again within 10s returns the session again
                if (strtotime($row->updated_at.' UTC') + 10 < time()) {
                    DB::table('auth_refresh_tokens')->where('session_id', $row->session_id)->update(['revoked' => 1]);

                    return $this->err(400, 'refresh_token_already_used', 'Invalid Refresh Token: Already Used');
                }
            }
            DB::table('auth_refresh_tokens')->where('id', $row->id)->update(['revoked' => 1, 'updated_at' => Casts::nowUtc()]);
            $s = $this->issueSession($u, $r, $row->session_id);
            DB::table('auth_refresh_tokens')->where('token_hash', hash('sha256', $s['refresh_token']))->update(['parent_hash' => $row->token_hash]);

            return $this->ok($s);
        });
    }

    private function currentUser(): ?object
    {
        $ctx = Ctx::current();
        if ($ctx->role !== 'authenticated' || ! $ctx->uid) {
            return null;
        }

        return DB::table('users')->where('id', $ctx->uid)->first();
    }

    public function getUser(Request $r): Response
    {
        $ctx = Ctx::current();
        if ($ctx->role === 'authenticated') {
            $sid = $ctx->claims['session_id'] ?? null;
            if ($sid && ! DB::table('auth_sessions')->where('id', $sid)->exists()) {
                return $this->err(403, 'session_not_found', 'Session from session_id claim in JWT does not exist');
            }
        }
        $u = $this->currentUser();
        if (! $u) {
            return $this->err(401, 'no_authorization', 'This endpoint requires a valid Bearer token');
        }

        return $this->ok(self::userJson($u));
    }

    public function updateUser(Request $r): Response
    {
        $u = $this->currentUser();
        if (! $u) {
            return $this->err(401, 'no_authorization', 'This endpoint requires a valid Bearer token');
        }
        $b = $this->body($r);
        $set = [];
        if (array_key_exists('password', $b)) {
            $pw = (string) $b['password'];
            if (mb_strlen($pw) < 6) {
                return Respond::json(['code' => 'weak_password', 'error_code' => 'weak_password', 'msg' => 'Password should be at least 6 characters.',
                    'message' => 'Password should be at least 6 characters.', 'weak_password' => ['reasons' => ['length'], 'message' => 'Password should be at least 6 characters.']],
                    422, ['X-Supabase-Api-Version' => self::API_VERSION]);
            }
            if (password_verify($pw, $u->password)) {
                return $this->err(422, 'same_password', 'New password should be different from the old password.');
            }
            $set['password'] = password_hash($pw, PASSWORD_BCRYPT);
        }
        if (array_key_exists('data', $b) && is_array($b['data'])) {
            $meta = json_decode((string) ($u->user_metadata ?? '{}'), true) ?: [];
            $set['user_metadata'] = json_encode(array_replace($meta, $b['data']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('email', $b) && strtolower((string) $b['email']) !== strtolower($u->email)) {
            return $this->err(422, 'email_change_not_supported', 'Email changes are handled by an administrator');
        }
        if ($set) {
            $set['updated_at'] = Casts::nowUtc();
            DB::table('users')->where('id', $u->id)->update($set);
        }

        return $this->ok(self::userJson(DB::table('users')->where('id', $u->id)->first()));
    }

    public function logout(Request $r): Response
    {
        $ctx = Ctx::current();
        if ($ctx->role !== 'authenticated' || ! $ctx->uid) {
            return $this->err(401, 'no_authorization', 'This endpoint requires a valid Bearer token');
        }
        $scope = $r->query('scope', 'global');
        $sid = $ctx->claims['session_id'] ?? null;
        $q = DB::table('auth_sessions')->where('user_id', $ctx->uid);
        match ($scope) {
            'local' => $q->where('id', $sid),
            'others' => $q->where('id', '<>', (string) $sid),
            default => null,
        };
        $q->delete();

        return new Response('', 204);
    }

    public function recover(Request $r): Response
    {
        $b = $this->body($r);
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        $key = 'auth-recover:'.$r->server('REMOTE_ADDR');
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return $this->err(429, 'over_email_send_rate_limit', 'For security purposes, you can only request this after 60 seconds.');
        }
        RateLimiter::hit($key, 300);
        $u = $email === '' ? null : DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->first();
        // Like GoTrue: same response whether or not the account exists.
        if ($u) {
            $token = bin2hex(random_bytes(24));
            $redirect = self::safeRedirect((string) ($b['redirect_to'] ?? $r->query('redirect_to', '')));
            DB::table('auth_one_time_tokens')->insert(['token_hash' => hash('sha256', $token), 'user_id' => $u->id, 'type' => 'recovery',
                'redirect_to' => $redirect, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'created_at' => Casts::nowUtc()]);
            $link = rtrim((string) config('app.url'), '/').'/auth/v1/verify?'.http_build_query(['token' => $token, 'type' => 'recovery', 'redirect_to' => $redirect]);
            try {
                Mail::raw("Reset your password\n\nFollow this link to reset the password for your account:\n$link\n\nIf you didn't ask for this, ignore this email.",
                    fn ($m) => $m->to($u->email)->subject('Reset Your Password'));
            } catch (\Throwable $e) {
                report($e);

                return $this->err(500, 'unexpected_failure', 'Error sending recovery email');
            }
        }

        return $this->ok(new \stdClass);
    }

    public function verify(Request $r)
    {
        $type = $r->query('type');
        $token = (string) $r->query('token', '');
        $redirect = self::safeRedirect((string) $r->query('redirect_to', ''));
        $fail = fn (string $code, string $desc) => redirect()->away($redirect.'#'.http_build_query(['error' => 'access_denied', 'error_code' => $code, 'error_description' => $desc]));
        if ($type !== 'recovery' || $token === '') {
            return $fail('validation_failed', 'Unsupported verification type');
        }

        return DB::transaction(function () use ($token, $r, $fail, $redirect) {
            $row = DB::table('auth_one_time_tokens')->where('token_hash', hash('sha256', $token))->where('type', 'recovery')->lockForUpdate()->first();
            if (! $row || $row->used_at !== null || strtotime($row->expires_at.' UTC') < time()) {
                return $fail('otp_expired', 'Email link is invalid or has expired');
            }
            DB::table('auth_one_time_tokens')->where('token_hash', $row->token_hash)->update(['used_at' => Casts::nowUtc()]);
            $u = DB::table('users')->where('id', $row->user_id)->first();
            $s = $this->issueSession($u, $r, null, 'otp');
            $target = $row->redirect_to ?: $redirect;

            return redirect()->away($target.'#'.http_build_query(['access_token' => $s['access_token'], 'expires_at' => $s['expires_at'],
                'expires_in' => $s['expires_in'], 'refresh_token' => $s['refresh_token'], 'token_type' => 'bearer', 'type' => 'recovery']));
        });
    }

    /** Only redirect back to our own site (GoTrue's "redirect URL allow list"). */
    private static function safeRedirect(string $url): string
    {
        $site = rtrim(preg_replace('#/api$#', '', rtrim((string) config('app.url'), '/')), '/');
        $host = parse_url($site, PHP_URL_HOST);
        $h = parse_url($url, PHP_URL_HOST);
        if ($url !== '' && $h !== null && ($h === $host || $h === 'www.'.$host || 'www.'.$h === $host)) {
            return $url;
        }

        return $site;
    }

    public function settings(): Response
    {
        return $this->ok(['external' => ['email' => true, 'phone' => false], 'disable_signup' => true, 'mailer_autoconfirm' => false,
            'phone_autoconfirm' => false, 'sms_provider' => '', 'saml_enabled' => false]);
    }
}
