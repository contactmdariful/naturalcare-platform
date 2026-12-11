<?php

namespace App\Supa\Triggers;

use App\Supa\Casts;
use App\Supa\Ctx;
use App\Supa\Funcs;
use App\Supa\PgError;
use App\Supa\Rows;
use App\Supa\Writer;
use Illuminate\Support\Facades\DB;

/**
 * Ports of the 35 live row-level triggers on the public schema
 * (pg_get_triggerdef, captured 2026-12-11). Same timing, same events, fired
 * in Postgres order: per timing, alphabetical by trigger name.
 *
 * `$client` is the equivalent of `current_user IN ('authenticated','anon')`:
 * true for direct REST writes by the browser, false inside SECURITY DEFINER
 * function ports and service_role (edge function) writes — the same way the
 * guards only ever applied to direct client writes in Postgres.
 */
class Triggers
{
    /** table => list of [name, timing, events, handler(op, old, new, Ctx, client): ?array] */
    private static function map(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $touch = fn ($op, $old, $new) => ['updated_at' => Casts::nowUtc()] + $new;
        $wg = fn (string $ins, string $del, string $spec) => fn ($op, $old, $new, $ctx, $client, $table) => self::writeGuard($table, $op, $old, $new, $client, $ins, $del, $spec);
        $lock = fn ($op, $old, $new, $ctx, $client, $table) => self::orderClientLockGuard($table, $op, $old, $new, $ctx, $client);

        return $map = [
            'abandoned_checkouts' => [
                ['trg_abandoned_conversion_guard', 'BEFORE', ['UPDATE'], function ($op, $old, $new) {
                    if ($old['converted_order_id'] !== null && $new['converted_order_id'] !== null && $new['converted_order_id'] !== $old['converted_order_id']) {
                        Funcs::raise('This incomplete checkout is already converted to another order');
                    }

                    return $new;
                }],
                ['trg_abandoned_converted_status_guard', 'BEFORE', ['UPDATE'], function ($op, $old, $new, $ctx, $client) {
                    if ($client && ((($new['admin_status'] ?? null) === 'converted' && Rows::distinct('abandoned_checkouts', 'admin_status', $new['admin_status'], $old['admin_status']))
                        || (($new['status'] ?? null) === 'converted' && Rows::distinct('abandoned_checkouts', 'status', $new['status'], $old['status'])))) {
                        Funcs::raise('An incomplete checkout can only be marked converted by converting it to an order', '42501');
                    }

                    return $new;
                }],
                ['trg_write_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $wg('n', 'n', 'allow:admin_status,call_attempt_count,lead_called_at,recovery_notes,contacted_at,contacted_by,is_deleted,deleted_at,deleted_by')],
            ],
            'courier_logs' => [['trg_write_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $wg('n', 'n', 'allow:')]],
            'customer_reviews' => [['customer_reviews_updated_at', 'BEFORE', ['UPDATE'], $touch]],
            'customers' => [['trg_write_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $wg('n', 'n', 'allow:name,phone,address,notes,is_blocked,blocked_reason,blocked_at')]],
            'order_items' => [
                ['order_item_client_lock_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $lock],
                ['trg_write_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $wg('n', 'n', 'allow:')],
            ],
            'order_notes' => [
                ['order_notes_append_guard', 'BEFORE', ['UPDATE', 'DELETE'], function ($op, $old, $new, $ctx, $client) {
                    if ($client) {
                        Funcs::raise('Order notes are append-only');
                    }

                    return $op === 'DELETE' ? $old : $new;
                }],
                ['trg_order_notes_validate', 'BEFORE', ['INSERT'], function ($op, $old, $new, Ctx $ctx) {
                    if (! in_array($new['note_type'] ?? null, ['internal', 'production'], true)) {
                        Funcs::raise('Invalid note type');
                    }
                    if (trim((string) ($new['note'] ?? '')) === '') {
                        Funcs::raise('Note cannot be empty');
                    }
                    if ($ctx->uid !== null && $ctx->role === 'authenticated') {
                        Funcs::assertOrderEditable($ctx, $new['order_id']);
                        $new['created_by'] = $ctx->uid;
                        $new['author_name'] = Funcs::staffDisplayName($ctx->uid);
                        $new['created_at'] = Casts::nowUtc();
                    }

                    return $new;
                }],
                ['trg_write_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $wg('y', 'n', 'allow:')],
            ],
            'orders' => [
                ['order_client_lock_guard', 'BEFORE', ['UPDATE'], $lock],
                ['trg_orders_assign_number', 'BEFORE', ['INSERT'], function ($op, $old, $new) {
                    $num = $new['order_number'] ?? null;
                    if ($num === null || ! preg_match('/^[0-9]+$/', $num)) {
                        if ($num !== null) {
                            $new['legacy_order_number'] = $new['legacy_order_number'] ?? $num;
                        }
                        $new['order_number'] = Funcs::nextOrderNumber();
                    }

                    return $new;
                }],
                ['trg_orders_status_guard', 'BEFORE', ['UPDATE'], fn ($op, $old, $new, $ctx) => self::ordersStatusGuard($old, $new, $ctx)],
                ['trg_orders_status_history', 'AFTER', ['UPDATE'], function ($op, $old, $new, Ctx $ctx) {
                    // AFTER UPDATE OF status
                    if (Rows::distinct('orders', 'status', $old['status'], $new['status'])) {
                        $src = $ctx->setting('app.change_source');
                        Funcs::orderAudit($ctx, $new['id'], 'status', $old['status'], $new['status'], $ctx->setting('app.status_reason'),
                            ($src !== null && $src !== '') ? $src : ($ctx->uid === null ? 'system' : 'direct'));
                    }

                    return $new;
                }],
                ['trg_write_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $wg('n', 'n', 'allow:')],
            ],
            'pathao_areas' => [['trg_pathao_areas_fill', 'BEFORE', ['INSERT'], function ($op, $old, $new) {
                $new['area_id'] = $new['area_id'] ?? $new['pathao_area_id'] ?? null;
                $new['zone_id'] = $new['zone_id'] ?? DB::table('pathao_zones')->where('pathao_zone_id', $new['pathao_zone_id'] ?? null)->value('zone_id');

                return $new;
            }]],
            'pathao_cities' => [['trg_pathao_cities_fill', 'BEFORE', ['INSERT'], function ($op, $old, $new) {
                $new['city_id'] = $new['city_id'] ?? $new['pathao_city_id'] ?? null;

                return $new;
            }]],
            'pathao_zones' => [['trg_pathao_zones_fill', 'BEFORE', ['INSERT'], function ($op, $old, $new) {
                $new['zone_id'] = $new['zone_id'] ?? $new['pathao_zone_id'] ?? null;
                $new['city_id'] = $new['city_id'] ?? DB::table('pathao_cities')->where('pathao_city_id', $new['pathao_city_id'] ?? null)->value('city_id');

                return $new;
            }]],
            'pathao_shipments' => [['trg_write_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $wg('n', 'n', 'allow:')]],
            'payments' => [
                ['payments_updated_at', 'BEFORE', ['UPDATE'], $touch],
                ['trg_write_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $wg('n', 'n', 'allow:')],
            ],
            'product_variants' => [
                ['trg_variants_stock_guard', 'BEFORE', ['INSERT', 'UPDATE'], fn ($op, $old, $new, $ctx, $client) => self::stockGuard('stock', $op, $old, $new, $client)],
                ['trg_write_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $wg('y', 'n', 'deny:stock,stock_quantity')],
            ],
            'products' => [
                ['trg_products_stock_guard', 'BEFORE', ['INSERT', 'UPDATE'], fn ($op, $old, $new, $ctx, $client) => self::stockGuard('stock_quantity', $op, $old, $new, $client)],
                ['trg_write_guard', 'BEFORE', ['INSERT', 'UPDATE', 'DELETE'], $wg('y', 'n', 'deny:stock_quantity')],
            ],
            'spin_funnels' => [['validate_spin_funnel', 'BEFORE', ['INSERT', 'UPDATE'], function ($op, $old, $new) {
                if (! preg_match('/^[a-z0-9][a-z0-9-]{1,59}$/', (string) ($new['slug'] ?? '')) || mb_strlen(trim((string) ($new['title'] ?? ''))) < 2) {
                    Funcs::raise('Enter a valid title and URL name');
                }
                $op_ = (float) ($new['original_price'] ?? 0);
                $of = (float) ($new['offer_price'] ?? 0);
                if ($op_ <= 0 || $op_ > 10000000 || $of <= 0 || $of > $op_ || ! in_array((int) ($new['wheel_result'] ?? -1), [10, 20, 30, 40, 50, 60, 70, 80, 90, 100], true)) {
                    Funcs::raise('Invalid spin offer prices or wheel result');
                }
                $new['updated_at'] = Casts::nowUtc();

                return $new;
            }]],
            'tracking_event_queue' => [['trg_tracking_event_queue_updated', 'BEFORE', ['UPDATE'], $touch]],
            'tracking_sessions' => [['trg_tracking_sessions_updated', 'BEFORE', ['UPDATE'], $touch]],
            'tracking_visitors' => [['trg_tracking_visitors_updated', 'BEFORE', ['UPDATE'], $touch]],
            'video_funnel_comments' => [
                ['trg_video_funnel_comments_audit', 'AFTER', ['UPDATE', 'DELETE'], function ($op, $old, $new, Ctx $ctx) {
                    if ($op === 'UPDATE' && ! Rows::distinct('video_funnel_comments', 'status', $new['status'], $old['status'])) {
                        return $new;
                    }
                    $row = $new ?? $old;
                    self::activityLog($ctx, $op === 'DELETE' ? 'delete' : 'comment_'.$new['status'], 'video_funnel_comment', $row['id'],
                        ['funnel_id' => $row['funnel_id'], 'name' => $row['name'], 'from' => $op === 'UPDATE' ? $old['status'] : null]);

                    return $row;
                }],
                ['trg_video_funnel_comments_review', 'BEFORE', ['UPDATE'], function ($op, $old, $new, Ctx $ctx) {
                    foreach (['funnel_id', 'name', 'body', 'avatar', 'avatar_mime', 'created_at', 'ip_hash', 'device_id'] as $c) {
                        if (Rows::distinct('video_funnel_comments', $c, $new[$c] ?? null, $old[$c] ?? null)) {
                            Funcs::raise('Only the comment status can be changed');
                        }
                    }
                    if (Rows::distinct('video_funnel_comments', 'status', $new['status'], $old['status'])) {
                        $new['reviewed_at'] = Casts::nowUtc();
                        $new['reviewed_by'] = $ctx->uid;
                    } else {
                        $new['reviewed_at'] = $old['reviewed_at'];
                        $new['reviewed_by'] = $old['reviewed_by'];
                    }

                    return $new;
                }],
            ],
            'video_funnel_reviews' => [['video_funnel_reviews_touch', 'BEFORE', ['UPDATE'], $touch]],
            'video_funnels' => [
                ['trg_video_funnels_audit', 'AFTER', ['INSERT', 'UPDATE', 'DELETE'], fn ($op, $old, $new, $ctx) => self::videoFunnelsAudit($op, $old, $new, $ctx)],
                ['trg_video_funnels_touch', 'BEFORE', ['UPDATE'], function ($op, $old, $new, Ctx $ctx) {
                    $new['updated_at'] = Casts::nowUtc();
                    $new['updated_by'] = $ctx->uid;

                    return $new;
                }],
            ],
        ];
    }

    public static function before(string $op, string $table, ?array $old, ?array $new, Ctx $ctx, bool $client): ?array
    {
        $row = $op === 'DELETE' ? $old : $new;
        foreach (self::list($table, 'BEFORE', $op) as $h) {
            $row = $h($op, $old, $op === 'DELETE' ? null : $row, $ctx, $client, $table);
            if ($row === null) {
                return null;   // BEFORE trigger returned NULL: row skipped
            }
            if ($op === 'DELETE') {
                $old = $row;
            }
        }

        return $row;
    }

    public static function after(string $op, string $table, ?array $old, ?array $new, Ctx $ctx, bool $client): void
    {
        foreach (self::list($table, 'AFTER', $op) as $h) {
            $h($op, $old, $new, $ctx, $client, $table);
        }
    }

    private static function list(string $table, string $timing, string $op): array
    {
        $out = [];
        $defs = self::map()[$table] ?? [];
        usort($defs, fn ($a, $b) => strcmp($a[0], $b[0]));
        foreach ($defs as [$name, $t, $events, $h]) {
            if ($t === $timing && in_array($op, $events, true)) {
                $out[] = $h;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ trigger bodies

    /** public.write_guard(insert_ok, delete_ok, 'allow:cols' | 'deny:cols') */
    private static function writeGuard(string $table, string $op, ?array $old, ?array $new, bool $client, string $insOk, string $delOk, string $spec): ?array
    {
        if (! $client || ! (bool) DB::table('write_guard_config')->where('id', 1)->value('enabled')) {
            return $op === 'DELETE' ? $old : $new;
        }
        if ($op === 'INSERT') {
            if ($insOk !== 'y') {
                Funcs::raise("Write Guard: direct inserts into $table are not allowed", '42501');
            }

            return $new;
        }
        if ($op === 'DELETE') {
            if ($delOk !== 'y') {
                Funcs::raise("Write Guard: direct deletes from $table are not allowed", '42501');
            }

            return $old;
        }
        [$mode, $list] = explode(':', $spec, 2) + [1 => ''];
        $cols = array_values(array_filter(explode(',', $list), fn ($c) => $c !== ''));
        $changed = [];
        foreach (Rows::changed($table, $old, $new) as $k) {
            if ($k === 'updated_at') {
                continue;
            }
            $listed = in_array($k, $cols, true);
            if ($mode === 'deny' ? $listed : ! $listed) {
                $changed[] = $k;
            }
        }
        if ($changed) {
            Funcs::raise("Write Guard: $table fields {".implode(',', $changed).'} must be changed through an approved server action', '42501');
        }

        return $new;
    }

    /** public.stock_direct_write_guard(col) */
    private static function stockGuard(string $col, string $op, ?array $old, array $new, bool $client): array
    {
        if (! $client) {
            return $new;
        }
        $n = isset($new[$col]) ? (int) $new[$col] : null;
        if ($op === 'INSERT') {
            if (($n ?? 0) !== 0) {
                Funcs::raise('Stock must be set through a stock adjustment');
            }
        } else {
            $o = isset($old[$col]) ? (int) $old[$col] : null;
            if ($n !== $o) {
                Funcs::raise('Stock must be changed through a stock adjustment');
            }
        }

        return $new;
    }

    /** public.order_client_lock_guard() */
    private static function orderClientLockGuard(string $table, string $op, ?array $old, ?array $new, Ctx $ctx, bool $client): ?array
    {
        if ($client) {
            $oid = $table === 'orders' ? $old['id'] : ($op === 'DELETE' ? $old['order_id'] : $new['order_id']);
            if (! Funcs::userHasAnyRole($ctx->uid, \App\Supa\Policies::EDIT_ROLES)) {
                Funcs::raise('not authorized');
            }
            $o = DB::table('orders')->where('id', $oid)->lockForUpdate()->first(['locked_by', 'locked_at']);
            if (! $o || $o->locked_by !== $ctx->uid || $o->locked_at === null || Funcs::olderThan($o->locked_at, 300)) {
                Funcs::raise('An active lock owned by you is required');
            }
        }

        return $op === 'DELETE' ? $old : $new;
    }

    /** public.orders_status_guard() */
    private static function ordersStatusGuard(array $old, array $new, Ctx $ctx): array
    {
        $statusChanged = Rows::distinct('orders', 'status', $new['status'], $old['status']);
        $src = $ctx->setting('app.change_source');
        if ($statusChanged && $ctx->uid === null && ($src ?? '') === '') {
            if ($old['status'] === 'delivered') {
                $new['status'] = $old['status'];

                return $new;
            }
            if ($old['status'] === 'processing' && (int) $old['reship_count'] > 0
                && ($new['consignment_id'] ?? '') === '' && ($new['pathao_consignment_id'] ?? '') === '') {
                $new['status'] = $old['status'];

                return $new;
            }
            if ($new['status'] === 'cancelled' && $old['status'] === 'shipped' && $new['cancel_source'] === null) {
                $new['cancel_source'] = 'courier';
            }
        }
        if (Rows::distinct('orders', 'status', $new['status'], $old['status'])) {
            $new['status_changed_at'] = Casts::nowUtc();
        }

        return $new;
    }

    private static function videoFunnelsAudit(string $op, ?array $old, ?array $new, Ctx $ctx): void
    {
        $changed = [];
        if ($op === 'UPDATE') {
            foreach (['slug', 'title', 'product_id', 'status', 'is_active', 'youtube_url', 'youtube_id'] as $k) {
                if (Rows::distinct('video_funnels', $k, $old[$k] ?? null, $new[$k] ?? null)) {
                    $changed[] = $k;
                }
            }
            $oc = json_decode((string) ($old['content'] ?? 'null'), true) ?? [];
            $nc = json_decode((string) ($new['content'] ?? 'null'), true) ?? [];
            $keys = array_unique(array_merge(array_keys(is_array($nc) ? $nc : []), array_keys(is_array($oc) ? $oc : [])));
            sort($keys);
            foreach ($keys as $ck) {
                if (json_encode($oc[$ck] ?? null) !== json_encode($nc[$ck] ?? null) || (array_key_exists($ck, $oc) !== array_key_exists($ck, $nc))) {
                    $changed[] = 'content.'.$ck;
                }
            }
            if (! $changed) {
                return;
            }
        }
        $row = $new ?? $old;
        self::activityLog($ctx, strtolower($op), 'video_funnel', $row['id'], [
            'slug' => $row['slug'] ?? null, 'title' => $row['title'] ?? null, 'status' => $row['status'] ?? null,
            'is_active' => isset($row['is_active']) ? (bool) (int) $row['is_active'] : null, 'changed' => $changed,
        ]);
    }

    private static function activityLog(Ctx $ctx, string $action, string $entityType, string $entityId, array $details): void
    {
        Writer::as($ctx, false)->insertRow('activity_logs', [
            'user_id' => $ctx->uid, 'action' => $action, 'entity_type' => $entityType, 'entity_id' => $entityId,
            'details' => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }
}
