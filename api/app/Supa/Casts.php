<?php

namespace App\Supa;

/**
 * MySQL <-> PostgREST JSON value fidelity.
 *
 * The frontend was written against PostgREST's JSON, so these must match it
 * exactly or UI code silently misbehaves:
 *  - booleans are true/false, not 0/1;
 *  - numeric/int are JSON numbers, not strings ("2250.00" + 5 would concatenate);
 *  - json/jsonb come back parsed ({} stays an object);
 *  - timestamptz is "YYYY-MM-DDTHH:MM:SS[.ffffff]+00:00" — without the offset
 *    `new Date()` in the browser would read it as local (Dhaka) time, 6h off.
 */
class Casts
{
    /** Postgres enum types (stored as plain strings in MySQL) and the columns using them. */
    public const ENUMS = [
        'app_role' => ['super_admin', 'admin', 'manager', 'support', 'technical', 'staff'],
        'order_status' => ['pending', 'confirmed', 'shipped', 'delivered', 'cancelled', 'returned', 'abandoned', 'hold', 'processing', 'waiting', 'partial_delivered', 'spam'],
        'payment_status' => ['unpaid', 'partial', 'paid', 'refunded'],
        'permission_override' => ['grant', 'revoke'],
    ];

    public const ENUM_COLUMNS = [
        'orders.status' => 'order_status', 'orders.payment_status' => 'payment_status',
        'user_roles.role' => 'app_role', 'role_permissions.role' => 'app_role',
        'user_permissions.override_type' => 'permission_override',
    ];

    /** Postgres rejects values outside the enum (22P02); MySQL wouldn't, so check here. */
    public static function enumCheck(string $table, array $row): void
    {
        foreach ($row as $col => $v) {
            $type = self::ENUM_COLUMNS["$table.$col"] ?? null;
            if ($type !== null && $v !== null && ! in_array($v, self::ENUMS[$type], true)) {
                throw new PgError('22P02', "invalid input value for enum $type: \"$v\"");
            }
        }
    }

    public static function toJson(string $pg, mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }

        return match ($pg) {
            'bool' => (bool) (int) $v,
            'int' => (int) $v,
            'numeric' => self::number($v),
            'json', 'array_text' => is_string($v) ? json_decode($v) : $v,
            'timestamptz' => self::timestamptz((string) $v),
            default => (string) $v,
        };
    }

    public static function number(mixed $v): int|float
    {
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        $s = (string) $v;
        if (preg_match('/^-?\d+$/', $s)) {
            return (int) $s;
        }
        $f = (float) $s;

        return floor($f) == $f && abs($f) < PHP_INT_MAX ? (int) $f : $f;
    }

    /** "2026-12-07 12:12:21.926960" -> "2026-12-07T12:12:21.92696+00:00" (Postgres trims trailing zeros). */
    public static function timestamptz(string $v): string
    {
        $v = str_replace(' ', 'T', $v);
        if (str_contains($v, '.')) {
            [$base, $frac] = explode('.', $v, 2);
            $frac = rtrim($frac, '0');
            $v = $frac === '' ? $base : "$base.$frac";
        }

        return $v.'+00:00';
    }

    /**
     * JSON request value -> value to bind for MySQL. Throws PgError with the
     * same SQLSTATE Postgres would raise for bad input.
     */
    public static function fromJson(string $pg, mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }

        switch ($pg) {
            case 'bool':
                if (is_bool($v)) {
                    return $v ? 1 : 0;
                }
                $s = strtolower(trim((string) $v));
                if (in_array($s, ['t', 'true', 'y', 'yes', 'on', '1'], true)) {
                    return 1;
                }
                if (in_array($s, ['f', 'false', 'n', 'no', 'off', '0'], true)) {
                    return 0;
                }
                throw new PgError('22P02', "invalid input syntax for type boolean: \"$s\"");

            case 'int':
                if (is_int($v) || (is_string($v) && preg_match('/^\s*-?\d+\s*$/', $v))) {
                    return (int) $v;
                }
                if (is_float($v) && floor($v) == $v) {
                    return (int) $v;
                }
                throw new PgError('22P02', 'invalid input syntax for type integer: "'.self::str($v).'"');

            case 'numeric':
                if (is_int($v) || is_float($v)) {
                    return $v;
                }
                if (is_string($v) && is_numeric(trim($v))) {
                    return trim($v);
                }
                throw new PgError('22P02', 'invalid input syntax for type numeric: "'.self::str($v).'"');

            case 'uuid':
                $s = strtolower(trim((string) $v));
                if (! self::isUuid($s)) {
                    throw new PgError('22P02', 'invalid input syntax for type uuid: "'.self::str($v).'"');
                }

                return $s;

            case 'json':
                return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

            case 'array_text':
                if (is_string($v)) {
                    $v = self::parsePgArrayLiteral($v);
                }
                if (! is_array($v)) {
                    throw new PgError('22P02', 'malformed array literal: "'.self::str($v).'"');
                }

                return json_encode(array_values(array_map(fn ($e) => $e === null ? null : (string) $e, $v)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            case 'timestamptz':
                return self::parseTimestamp($v);

            case 'date':
                $s = trim((string) $v);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
                    return $s;
                }
                try {
                    return (new \DateTimeImmutable($s, new \DateTimeZone('UTC')))->format('Y-m-d');
                } catch (\Exception) {
                    throw new PgError('22007', "invalid input syntax for type date: \"$s\"");
                }

            default: // text, enum
                return is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v) : json_encode($v);
        }
    }

    public static function parseTimestamp(mixed $v): string
    {
        $s = trim((string) $v);
        if ($s === 'now' || $s === 'now()') {
            return self::nowUtc();
        }
        try {
            // Postgres reads a timestamptz without an offset in the session
            // time zone, which on Supabase is UTC.
            $d = new \DateTimeImmutable($s, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw new PgError('22007', "invalid input syntax for type timestamp with time zone: \"$s\"");
        }

        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    public static function nowUtc(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }

    public static function isUuid(string $s): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{12}$/i', $s);
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);
        $h = bin2hex($b);

        return substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20);
    }

    /** '{a,"b c",NULL}' -> ['a','b c',null] */
    public static function parsePgArrayLiteral(string $s): array
    {
        $s = trim($s);
        if ($s === '{}' || $s === '') {
            return [];
        }
        if ($s[0] !== '{' || substr($s, -1) !== '}') {
            throw new PgError('22P02', "malformed array literal: \"$s\"");
        }
        $inner = substr($s, 1, -1);
        $out = [];
        $cur = '';
        $q = false;
        $quoted = false;
        for ($i = 0, $n = strlen($inner); $i < $n; $i++) {
            $c = $inner[$i];
            if ($q) {
                if ($c === '\\' && $i + 1 < $n) {
                    $cur .= $inner[++$i];
                } elseif ($c === '"') {
                    $q = false;
                } else {
                    $cur .= $c;
                }
            } elseif ($c === '"') {
                $q = $quoted = true;
            } elseif ($c === ',') {
                $out[] = (! $quoted && $cur === 'NULL') ? null : $cur;
                $cur = '';
                $quoted = false;
            } else {
                $cur .= $c;
            }
        }
        $out[] = (! $quoted && $cur === 'NULL') ? null : $cur;

        return $out;
    }

    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : json_encode($v);
    }

    /** Evaluate a Postgres column default expression (as recorded in information_schema). */
    public static function pgDefault(?string $expr, string $pg): array
    {
        // returns [hasDefault, value]
        if ($expr === null) {
            return [false, null];
        }
        $e = trim($expr);
        if ($e === 'now()' || $e === 'CURRENT_TIMESTAMP') {
            return [true, self::nowUtc()];
        }
        if ($e === 'CURRENT_DATE') {
            return [true, gmdate('Y-m-d')];
        }
        if ($e === 'gen_random_uuid()') {
            return [true, self::uuid()];
        }
        if ($e === 'auth.uid()') {
            return [true, Ctx::current()->uid];
        }
        if (preg_match("/^\\(now\\(\\) \\+ '([^']+)'::interval\\)$/", $e, $m)) {
            $d = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

            return [true, $d->modify('+'.$m[1])->format('Y-m-d H:i:s.u')];
        }
        if ($e === 'true' || $e === 'false') {
            return [true, $e === 'true' ? 1 : 0];
        }
        if (preg_match('/^-?\d+(\.\d+)?$/', $e)) {
            return [true, $e];
        }
        if (preg_match("/^'(.*)'::([a-z_\\[\\]]+)$/s", $e, $m)) {
            $lit = str_replace("''", "'", $m[1]);
            $type = $m[2];
            if ($type === 'jsonb' || $type === 'json') {
                return [true, json_encode(json_decode($lit), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            }
            if (str_ends_with($type, '[]')) {
                return [true, json_encode(self::parsePgArrayLiteral($lit))];
            }

            return [true, $lit];
        }

        // Unknown expression: let MySQL's own column default apply.
        return [false, null];
    }
}
