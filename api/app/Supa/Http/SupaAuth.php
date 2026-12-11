<?php

namespace App\Supa\Http;

use App\Supa\Ctx;
use App\Supa\Jwt;
use Closure;
use Illuminate\Http\Request;

/**
 * Resolves the request role / auth.uid() from the Bearer JWT, like PostgREST:
 *  - no token / anon token            -> anon
 *  - valid HS256 token we issued       -> its role + sub
 *  - invalid or expired non-anon token -> 401 (PGRST301 / PGRST303)
 *
 * A token that merely *claims* role=anon is accepted without signature
 * verification: anon is the floor, it grants nothing an unauthenticated
 * request doesn't already have. That keeps the frontend's existing
 * publishable (anon) key working unchanged.
 */
class SupaAuth
{
    public function handle(Request $request, Closure $next)
    {
        $headers = [];
        foreach ($request->headers->all() as $k => $v) {
            $headers[strtolower($k)] = is_array($v) ? implode(', ', $v) : $v;
        }
        // No proxy/CDN sits in front of the cPanel server (direct nameservers), so the
        // TCP peer address is the client IP. Client-supplied forwarding headers are not
        // trusted (they'd let anyone dodge the per-IP rate limits the functions apply).
        $headers['x-forwarded-for'] = (string) $request->server('REMOTE_ADDR');
        unset($headers['cf-connecting-ip'], $headers['x-real-ip']);

        $token = $request->bearerToken() ?: $request->header('apikey');
        $ctx = new Ctx('anon', null, [], $headers);

        // Non-JWT keys (e.g. Supabase "sb_publishable_..." keys) are plain anon API keys.
        if ($token && substr_count($token, '.') !== 2) {
            $token = null;
        }
        if ($token) {
            $err = null;
            $claims = Jwt::decode($token, $err);
            if ($claims === null) {
                $peek = self::peek($token);
                if (($peek['role'] ?? null) !== 'anon') {
                    return Respond::json([
                        'code' => $err === 'expired' ? 'PGRST303' : 'PGRST301',
                        'details' => null, 'hint' => null,
                        'message' => $err === 'expired' ? 'JWT expired' : 'JWT could not be decoded',
                    ], 401, ['WWW-Authenticate' => 'Bearer error="invalid_token"']);
                }
            } else {
                $role = $claims['role'] ?? 'anon';
                if (! in_array($role, ['anon', 'authenticated', 'service_role'], true)) {
                    return Respond::json(['code' => 'PGRST301', 'details' => null, 'hint' => null, 'message' => "role \"$role\" does not exist"], 401);
                }
                $ctx = new Ctx($role, $role === 'authenticated' ? ($claims['sub'] ?? null) : null, $claims, $headers);
            }
        }

        Ctx::set($ctx);

        return $next($request);
    }

    public static function peek(string $token): array
    {
        $p = explode('.', $token)[1] ?? '';
        $json = base64_decode(strtr($p, '-_', '+/').str_repeat('=', (4 - strlen($p) % 4) % 4));

        return is_array($d = json_decode((string) $json, true)) ? $d : [];
    }
}
