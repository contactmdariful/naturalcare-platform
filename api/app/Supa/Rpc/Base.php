<?php

namespace App\Supa\Rpc;

use App\Supa\Casts;
use App\Supa\Ctx;
use App\Supa\Funcs;
use App\Supa\PgError;
use App\Supa\Policies;
use App\Supa\Writer;
use Illuminate\Support\Facades\DB;

/** Shared helpers for the PHP ports of Postgres functions. */
abstract class Base
{
    public static function w(Ctx $ctx): Writer
    {
        // SECURITY DEFINER: runs as the function owner — no RLS, guards see a server action.
        return Writer::as($ctx, false);
    }

    public static function raise(string $msg, string $code = 'P0001'): never
    {
        throw new PgError($code, $msg);
    }

    public static function now(): string
    {
        return Casts::nowUtc();
    }

    /** btrim(coalesce(x,'')) */
    public static function bt(?string $s): string
    {
        return trim((string) $s, " ");
    }

    /** NULLIF(btrim(coalesce(x,'')),'') */
    public static function nb(?string $s): ?string
    {
        $t = self::bt($s);

        return $t === '' ? null : $t;
    }

    public static function canEditOrders(?string $uid): bool
    {
        return Funcs::userHasAnyRole($uid, Policies::EDIT_ROLES);
    }

    public static function isStaff(?string $uid): bool
    {
        return Funcs::userHasAnyRole($uid, Policies::STAFF_ROLES);
    }

    public static function isAdmin(?string $uid): bool
    {
        return Funcs::userHasAnyRole($uid, Policies::ADMIN_ROLES);
    }

    public static function hasRole(?string $uid, string $role): bool
    {
        return Funcs::userHasAnyRole($uid, [$role]);
    }

    public static function orderForUpdate(string $id): ?array
    {
        $o = DB::table('orders')->where('id', $id)->lockForUpdate()->first();

        return $o ? (array) $o : null;
    }

    public static function audit(Ctx $ctx, string $orderId, string $field, ?string $old, ?string $new, ?string $reason, ?string $source): void
    {
        Funcs::orderAudit($ctx, $orderId, $field, $old, $new, $reason, $source);
    }

    public static function updateOrder(Ctx $ctx, string $id, array $changes): void
    {
        self::w($ctx)->updateWhere('orders', ['id' => $id], $changes);
    }

    /** set_config('app.x', v, true) for the rest of this request's transaction. */
    public static function setConfig(Ctx $ctx, string $key, ?string $value): void
    {
        $ctx->settings[$key] = $value ?? '';
    }

    /** jsonb_build_object(...) — jsonb orders keys by length, then bytewise. */
    public static function obj(array $kv): object
    {
        uksort($kv, fn ($a, $b) => strlen($a) <=> strlen($b) ?: strcmp($a, $b));

        return (object) $kv;
    }

    /** Postgres boolean / numeric / json text rendering for audit strings. */
    public static function txt(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }

        return (string) $v;
    }

    /** jsonb -> array decode of a DB json column ({} => []) */
    public static function jdec(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $d = json_decode($json, true);

        return is_array($d) ? $d : [];
    }

    public static function jenc(mixed $v): string
    {
        if (is_array($v) && $v === []) {
            return '{}';
        }

        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** jsonb field access ->> for decoded arrays */
    public static function jtext(array $j, string $k): ?string
    {
        if (! array_key_exists($k, $j) || $j[$k] === null) {
            return null;
        }
        $v = $j[$k];
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_array($v)) {
            return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return (string) $v;
    }

    /** (x->>'k')::int with Postgres cast errors */
    public static function jint(array $j, string $k): ?int
    {
        $t = self::jtext($j, $k);
        if ($t === null) {
            return null;
        }
        if (! preg_match('/^\s*[+-]?\d+\s*$/', $t)) {
            self::raise("invalid input syntax for type integer: \"$t\"", '22P02');
        }

        return (int) $t;
    }

    public static function juuid(array $j, string $k): ?string
    {
        $t = self::jtext($j, $k);
        if ($t === null) {
            return null;
        }
        if (! Casts::isUuid($t)) {
            self::raise("invalid input syntax for type uuid: \"$t\"", '22P02');
        }

        return strtolower($t);
    }

    /** timestamptz::text  ->  '2026-12-07 12:12:21.92696+00' */
    public static function tsText(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }

        return str_replace('T', ' ', substr(Casts::timestamptz($v), 0, -6)).'+00';
    }

    /** to_jsonb(row)->>col for a DB-format value */
    public static function jsonText(string $table, string $col, mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $pg = \App\Supa\Schema::column($table, $col)['pg'] ?? 'text';

        return match ($pg) {
            'numeric' => N::col((string) $raw, $table, $col),
            'timestamptz' => Casts::timestamptz((string) $raw),
            'bool' => ((int) $raw) ? 'true' : 'false',
            'json', 'array_text' => json_encode(json_decode((string) $raw), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            default => (string) $raw,
        };
    }

    public static function bdPhoneNorm(?string $p): string
    {
        $d = preg_replace('/\D/', '', (string) $p);
        if (str_starts_with($d, '880')) {
            return '0'.substr($d, 3);
        }
        if (str_starts_with($d, '0')) {
            return $d;
        }
        if (strlen($d) === 9) {
            return '0'.$d;
        }

        return $d;
    }
}
