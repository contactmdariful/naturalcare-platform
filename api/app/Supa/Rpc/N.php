<?php

namespace App\Supa\Rpc;

/**
 * Postgres `numeric` arithmetic on decimal strings (bcmath), keeping
 * Postgres's result scale rules (add/sub: max scale, mul: sum of scales) so
 * money never goes through floats and text renderings (audit "old/new"
 * values) match what Postgres printed.
 */
class N
{
    /** Columns that were unconstrained `numeric` in Postgres (stored as DECIMAL(20,6) here). */
    private const UNCONSTRAINED = [
        'orders.sub_total', 'orders.shipping_charge', 'orders.cod_manual_amount', 'payments.amount',
        'pathao_settings.default_item_weight', 'fraud_check_logs.success_rate', 'fraud_check_logs.threshold',
        'fraud_check_logs.advance_amount', 'abandoned_checkouts.unit_price', 'abandoned_checkouts.discount_amount',
    ];

    public static function of(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            $s = rtrim(rtrim(sprintf('%.10F', $v), '0'), '.');

            return $s === '-0' ? '0' : $s;
        }
        $s = trim((string) $v);
        if (! is_numeric($s)) {
            throw new \App\Supa\PgError('22P02', "invalid input syntax for type numeric: \"$s\"");
        }
        if (str_starts_with($s, '+')) {
            $s = substr($s, 1);
        }

        return $s;
    }

    /** A value read from a DB column, with the Postgres scale it would have had. */
    public static function col(?string $v, string $table, string $col): ?string
    {
        if ($v === null) {
            return null;
        }
        if (in_array("$table.$col", self::UNCONSTRAINED, true) && str_contains($v, '.')) {
            $v = rtrim(rtrim($v, '0'), '.');
        }

        return $v;
    }

    public static function scale(string $s): int
    {
        $p = strpos($s, '.');

        return $p === false ? 0 : strlen($s) - $p - 1;
    }

    public static function add(string $a, string $b): string
    {
        return bcadd($a, $b, max(self::scale($a), self::scale($b)));
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub($a, $b, max(self::scale($a), self::scale($b)));
    }

    public static function mul(string $a, string $b): string
    {
        return bcmul($a, $b, self::scale($a) + self::scale($b));
    }

    public static function cmp(string $a, string $b): int
    {
        return bccomp($a, $b, max(self::scale($a), self::scale($b)));
    }

    /** GREATEST(...) — returns the winning argument unchanged (its own scale). NULLs ignored. */
    public static function greatest(?string ...$xs): ?string
    {
        $best = null;
        foreach ($xs as $x) {
            if ($x !== null && ($best === null || self::cmp($x, $best) > 0)) {
                $best = $x;
            }
        }

        return $best;
    }

    public static function least(?string ...$xs): ?string
    {
        $best = null;
        foreach ($xs as $x) {
            if ($x !== null && ($best === null || self::cmp($x, $best) < 0)) {
                $best = $x;
            }
        }

        return $best;
    }

    public static function coalesce(?string ...$xs): ?string
    {
        foreach ($xs as $x) {
            if ($x !== null) {
                return $x;
            }
        }

        return null;
    }

    /** NULLIF(x, 0) */
    public static function nullIfZero(?string $x): ?string
    {
        return ($x === null || self::cmp($x, '0') === 0) ? null : $x;
    }

    /** Postgres numeric IS DISTINCT FROM (numeric equality ignores scale: 1.50 = 1.5). */
    public static function distinct(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return ($a === null) !== ($b === null);
        }

        return self::cmp($a, $b) !== 0;
    }

    /** JSON number for a numeric value (as PostgREST/jsonb would emit). */
    public static function json(?string $v): int|float|null
    {
        return $v === null ? null : \App\Supa\Casts::number($v);
    }
}
