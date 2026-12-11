<?php

namespace App\Edge;

/** Small JS-semantics helpers used by the function ports. */
class U
{
    /** Empty JSON object when $a is [] (so json_encode gives {} not []). */
    public static function obj(array $a): array|\stdClass
    {
        return $a === [] ? new \stdClass : $a;
    }

    public static function uuid(): string
    {
        return \App\Supa\Casts::uuid();
    }

    public static function sha256(string $s): string
    {
        return hash('sha256', $s);
    }

    /** new Date().toISOString() */
    public static function iso(?float $ms = null): string
    {
        $ms ??= microtime(true) * 1000;
        $sec = (int) floor($ms / 1000);
        $milli = (int) ($ms - $sec * 1000);

        return gmdate('Y-m-d\TH:i:s', $sec).sprintf('.%03dZ', $milli);
    }

    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /** Date.parse / new Date(x).getTime(); null when unparseable (NaN). */
    public static function ms(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            return (int) $v;
        }
        try {
            $d = new \DateTimeImmutable((string) $v, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }

        return (int) $d->format('U') * 1000 + (int) $d->format('v');
    }

    /** JS Number(x) → float|null(NaN) */
    public static function num(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return $v === null ? 0.0 : 0.0;
        }
        if (is_bool($v)) {
            return $v ? 1.0 : 0.0;
        }
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (is_string($v)) {
            $t = trim($v);

            return is_numeric($t) ? (float) $t : null;
        }

        return null;
    }

    /** Number(x) || 0 */
    public static function n0(mixed $v): float|int
    {
        $n = self::num($v);

        return ($n === null || $n == 0) ? 0 : $n;
    }

    public static function trunc(string $s, int $n): string
    {
        return mb_substr($s, 0, $n);
    }

    /** JS truthiness (differs from PHP for "0"/"0.0"/[]). */
    public static function t(mixed $v): bool
    {
        if ($v === null || $v === false || $v === '' || $v === 0 || $v === 0.0) {
            return false;
        }

        return ! (is_float($v) && is_nan($v));
    }

    /** String(a || b || ... || "") for scalar inputs. */
    public static function s(mixed ...$vals): string
    {
        foreach ($vals as $v) {
            if (self::t($v)) {
                if (is_float($v)) {
                    return \App\Edge\Lib\CheckoutRestrictions::jsNum($v);
                }

                return is_bool($v) ? 'true' : (is_array($v) ? '[object Object]' : (string) $v);
            }
        }

        return '';
    }
}
