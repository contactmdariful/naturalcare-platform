<?php

namespace App\Supa;

/** Minimal HS256 JWT, same claim shape Supabase/GoTrue issues. */
class Jwt
{
    public static function secret(): string
    {
        $s = (string) config('supa.jwt_secret');
        if (strlen($s) < 32) {
            throw new \RuntimeException('SUPA_JWT_SECRET is not configured (min 32 chars)');
        }

        return $s;
    }

    public static function encode(array $claims): string
    {
        $h = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $p = self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES));
        $sig = self::b64(hash_hmac('sha256', "$h.$p", self::secret(), true));

        return "$h.$p.$sig";
    }

    /**
     * @return array|null claims, or null when the token is malformed / bad signature / expired.
     */
    public static function decode(string $token, ?string &$error = null): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            $error = 'malformed';

            return null;
        }
        [$h, $p, $s] = $parts;
        $header = json_decode(self::unb64($h), true);
        if (($header['alg'] ?? null) !== 'HS256') {
            $error = 'alg';

            return null;
        }
        $expected = self::b64(hash_hmac('sha256', "$h.$p", self::secret(), true));
        if (! hash_equals($expected, $s)) {
            $error = 'signature';

            return null;
        }
        $claims = json_decode(self::unb64($p), true);
        if (! is_array($claims)) {
            $error = 'malformed';

            return null;
        }
        if (isset($claims['exp']) && time() >= (int) $claims['exp']) {
            $error = 'expired';

            return null;
        }

        return $claims;
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function unb64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4));
    }
}
