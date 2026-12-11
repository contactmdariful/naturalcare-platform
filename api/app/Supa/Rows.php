<?php

namespace App\Supa;

/** Value comparison with Postgres `IS DISTINCT FROM` / to_jsonb() semantics over DB-format rows. */
class Rows
{
    public static function norm(string $table, string $col, mixed $v): string
    {
        $def = Schema::column($table, $col);
        $j = Casts::toJson($def['pg'] ?? 'text', $v);
        if (($def['pg'] ?? null) === 'timestamptz' && is_string($j)) {
            // compare instants, not formatting ("…21.926" vs "…21.926000")
            try {
                return (new \DateTimeImmutable($j))->format('U.u');
            } catch (\Exception) {
            }
        }

        return json_encode($j, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function distinct(string $table, string $col, mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return ($a === null) !== ($b === null);
        }

        return self::norm($table, $col, $a) !== self::norm($table, $col, $b);
    }

    /** Column names whose value differs between two rows. */
    public static function changed(string $table, array $old, array $new): array
    {
        $out = [];
        foreach ($new as $k => $v) {
            if (array_key_exists($k, $old) ? self::distinct($table, $k, $old[$k], $v) : true) {
                $out[] = $k;
            }
        }

        return $out;
    }
}
