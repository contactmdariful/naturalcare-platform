<?php

namespace App\Supa\Rpc;

use App\Supa\Casts;
use App\Supa\Ctx;
use Illuminate\Support\Facades\DB;

/**
 * Analytics functions. Two of them fail on the live Supabase project today
 * (they reference columns that don't exist: orders.total_amount,
 * orders.recovered_attribution) — ported with the same error so behaviour
 * doesn't silently change; see docs/KNOWN_ISSUES.md.
 */
class Analytics extends Base
{
    private static function guard(Ctx $ctx): void
    {
        if (! self::isStaff($ctx->uid)) {
            self::raise('not authorized');
        }
    }

    private static function range(?string $start, ?string $end, ?string $from, ?string $to): array
    {
        $s = $start ?? ($from !== null ? Casts::parseTimestamp($from) : gmdate('Y-m-d H:i:s', time() - 30 * 86400).'.000000');
        $e = $end ?? ($to !== null ? Casts::parseTimestamp($to) : Casts::nowUtc());

        return [$s, $e];
    }

    private static function filt(mixed $f, string $k): ?string
    {
        return is_array($f) ? self::jtext($f, $k) : null;
    }

    public static function analyticsCodQuality(Ctx $ctx, ?string $start, ?string $end, mixed $filters): object
    {
        self::guard($ctx);
        [$s, $e] = self::range($start, $end, self::filt($filters, 'from'), self::filt($filters, 'to'));
        $r = DB::selectOne("SELECT COUNT(*) t, SUM(status='confirmed') c, SUM(status='delivered') d, SUM(status='returned') r, SUM(status='cancelled') x
            FROM orders WHERE created_at >= ? AND created_at <= ?", [$s, $e]);
        $d = (int) $r->d;
        $dr = $d + (int) $r->r;

        return self::obj(['total' => (int) $r->t, 'confirmed' => (int) $r->c, 'delivered' => $d, 'returned' => (int) $r->r, 'cancelled' => (int) $r->x,
            'delivery_rate' => $dr === 0 ? 0 : ($d / $dr) * 100]);
    }

    public static function analyticsFunnel(Ctx $ctx, ?string $start, ?string $end, mixed $filters): object
    {
        self::guard($ctx);
        [$s, $e] = self::range($start, $end, self::filt($filters, 'from'), self::filt($filters, 'to'));

        return self::obj([
            'visitors' => (int) DB::selectOne('SELECT COUNT(DISTINCT visitor_id) n FROM visitor_events WHERE created_at >= ? AND created_at <= ?', [$s, $e])->n,
            'orders' => (int) DB::selectOne('SELECT COUNT(*) n FROM orders WHERE created_at >= ? AND created_at <= ?', [$s, $e])->n,
        ]);
    }

    public static function analyticsAttribution(Ctx $ctx, ?string $start, ?string $end, ?string $dimension, ?string $from, ?string $to): array
    {
        self::guard($ctx);
        [$s, $e] = self::range($start, $end, $from, $to);

        return array_map(fn ($r) => ['dimension' => $r->dimension, 'count' => (int) $r->count],
            DB::select('SELECT utm_source AS dimension, COUNT(*) AS count FROM orders WHERE created_at >= ? AND created_at <= ? GROUP BY utm_source', [$s, $e]));
    }

    public static function analyticsDistrictRollup(Ctx $ctx, ?string $start, ?string $end, ?string $from, ?string $to): array
    {
        self::guard($ctx);
        self::range($start, $end, $from, $to);
        self::raise('column "total_amount" does not exist', '42703');
    }

    public static function trackingProviderIntegrity(Ctx $ctx, ?string $from, ?string $to): object
    {
        self::guard($ctx);
        // The live function runs its first queries, then fails on orders.recovered_attribution.
        self::raise('column "recovered_attribution" does not exist', '42703');
    }
}
