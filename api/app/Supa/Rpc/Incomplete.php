<?php

namespace App\Supa\Rpc;

use App\Supa\Casts;
use App\Supa\Ctx;
use App\Supa\Funcs;
use Illuminate\Support\Facades\DB;

/** Incomplete (abandoned) checkout handling: locks, edits, notes, hold, conversion. */
class Incomplete extends Base
{
    public static function _incAudit(Ctx $ctx, ?string $id, ?string $f, ?string $o, ?string $n, ?string $r, ?string $s): void
    {
        self::w($ctx)->insertRow('incomplete_checkout_audit', ['checkout_id' => $id, 'field' => $f, 'old_value' => $o, 'new_value' => $n,
            'reason' => $r, 'source' => $s, 'actor_id' => $ctx->uid, 'actor_name' => $ctx->uid === null ? 'System' : Funcs::staffDisplayName($ctx->uid)]);
    }

    public static function _assertIncompleteEditable(Ctx $ctx, ?string $id): void
    {
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        $c = DB::table('abandoned_checkouts')->where('id', $id)->lockForUpdate()->first(['locked_by', 'locked_at']);
        if (! $c) {
            self::raise('incomplete order not found');
        }
        if ($c->locked_by !== $ctx->uid || ($c->locked_at !== null && Funcs::olderThan($c->locked_at, 300))) {
            self::raise('You must hold the live edit lock for this incomplete order');
        }
    }

    private static function fresh(?string $ts): bool
    {
        return $ts !== null && ! Funcs::olderThan($ts, 300);
    }

    private static function upd(Ctx $ctx, string $id, array $changes): void
    {
        self::w($ctx)->updateWhere('abandoned_checkouts', ['id' => $id], $changes);
    }

    public static function claimIncompleteLock(Ctx $ctx, ?string $id, ?bool $force, ?string $reason): object
    {
        $me = $ctx->uid;
        $r = self::nb($reason);
        if (! self::canEditOrders($me)) {
            self::raise('not authorized');
        }
        if ($force && (! Locks::canForceUnlock($ctx, $me) || $r === null)) {
            self::raise('Management permission and a reason are required for force unlock');
        }
        $c = DB::table('abandoned_checkouts')->where('id', $id)->lockForUpdate()->first();
        $ts = Casts::nowUtc();
        if (! $c) {
            return self::obj(['ok' => false, 'reason' => 'not_found']);
        }
        $mine = $c->locked_by === $me && self::fresh($c->locked_at);
        if ($c->locked_by !== null && $c->locked_by !== $me && self::fresh($c->locked_at) && ! $force) {
            return self::obj(['ok' => false, 'reason' => 'locked', 'locked_by' => $c->locked_by, 'locked_by_name' => $c->locked_by_name,
                'locked_at' => $c->locked_at === null ? null : Casts::timestamptz($c->locked_at), 'assigned_to_name' => $c->assigned_to_name]);
        }
        $nm = Funcs::staffDisplayName($me);
        if ($force) {
            self::_incAudit($ctx, $id, 'lock', $c->locked_by_name, $nm, $r, 'force_unlock');
        }
        self::upd($ctx, $id, ['locked_by' => $me, 'locked_by_name' => $nm, 'locked_at' => $ts,
            'lock_started_at' => $mine ? ($c->lock_started_at ?? $c->locked_at) : $ts, 'assigned_to' => $me, 'assigned_to_name' => $nm]);
        if (! $mine) {
            self::_incAudit($ctx, $id, 'lock', $c->locked_by_name, $nm, 'Editing started', 'lock');
        }
        if ($c->assigned_to !== $me) {
            self::_incAudit($ctx, $id, 'assigned_to', $c->assigned_to_name, $nm, 'Assigned automatically when editing started', 'edit');
        }

        return self::obj(['ok' => true, 'locked_by' => $me, 'locked_by_name' => $nm, 'locked_at' => Casts::timestamptz($ts), 'assigned_to_name' => $nm]);
    }

    public static function incompleteLockHeartbeat(Ctx $ctx, ?string $id): object
    {
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        $c = DB::table('abandoned_checkouts')->where('id', $id)->lockForUpdate()->first(['locked_by', 'locked_at']);
        $ts = Casts::nowUtc();
        if (! $c) {
            return self::obj(['ok' => false, 'reason' => 'not_found']);
        }
        if ($c->locked_by !== $ctx->uid) {
            return self::obj(['ok' => false, 'reason' => 'not_owner']);
        }
        if ($c->locked_at !== null && Funcs::olderThan($c->locked_at, 300)) {
            return self::obj(['ok' => false, 'reason' => 'expired']);
        }
        self::upd($ctx, $id, ['locked_at' => $ts]);

        return self::obj(['ok' => true, 'locked_at' => Casts::timestamptz($ts)]);
    }

    public static function releaseIncompleteLock(Ctx $ctx, ?string $id, ?bool $force, ?string $reason): object
    {
        $r = self::nb($reason);
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        $c = DB::table('abandoned_checkouts')->where('id', $id)->lockForUpdate()->first(['locked_by', 'locked_by_name']);
        if (! $c || $c->locked_by === null) {
            return self::obj(['ok' => true]);
        }
        if ($c->locked_by !== $ctx->uid) {
            if (! $force || ! Locks::canForceUnlock($ctx, $ctx->uid) || $r === null) {
                self::raise('Management permission and a reason are required for force release');
            }
            self::_incAudit($ctx, $id, 'lock', $c->locked_by_name, null, $r, 'force_release');
        } else {
            self::_incAudit($ctx, $id, 'lock', $c->locked_by_name, null, 'Editing finished', 'unlock');
        }
        self::upd($ctx, $id, ['locked_by' => null, 'locked_by_name' => null, 'locked_at' => null, 'lock_started_at' => null]);

        return self::obj(['ok' => true]);
    }

    public static function updateIncompleteCheckout(Ctx $ctx, ?string $id, mixed $patch, ?string $reason): object
    {
        $r = self::nb($reason);
        $allowed = ['name', 'phone', 'address', 'district', 'city', 'thana', 'product_id', 'quantity', 'shipping_cost', 'unit_price', 'discount_amount',
            'discount_reason', 'customer_note', 'follow_up_at', 'requested_delivery_date'];
        self::_assertIncompleteEditable($ctx, $id);
        $c = (array) DB::table('abandoned_checkouts')->where('id', $id)->lockForUpdate()->first();
        if ($c['converted_order_id'] !== null || $c['status'] === 'converted') {
            self::raise('Converted incomplete orders cannot be edited');
        }
        if (! is_array($patch) || array_is_list($patch) && $patch !== []) {
            self::raise('cannot call jsonb_object_keys on a non-object', '22023');
        }
        foreach (array_keys($patch) as $k) {
            if (! in_array($k, $allowed, true)) {
                self::raise("Field $k cannot be edited");
            }
        }
        $has = fn ($k) => array_key_exists($k, $patch);
        $t = fn ($k) => self::jtext($patch, $k);
        $num = fn ($k) => ($v = $t($k)) === null ? null : N::of($v);
        $pidRaw = $t('product_id');
        $pid = ($pidRaw === null || $pidRaw === '') ? $c['product_id'] : Rpc::cast('uuid', $pidRaw);
        $qty = self::jint($patch, 'quantity') ?? ($c['quantity'] !== null ? (int) $c['quantity'] : 1);
        $ship = N::coalesce($num('shipping_cost'), $c['shipping_cost'], '0');
        if ($qty < 1 || $qty > 1000) {
            self::raise('Quantity must be between 1 and 1000');
        }
        if (N::cmp($ship, '0') < 0 || N::cmp($ship, '100000') > 0) {
            self::raise('Invalid delivery charge');
        }
        if ($has('phone') && ! preg_match('/^01[3-9][0-9]{8}$/', self::bdPhoneNorm($t('phone')))) {
            self::raise('Enter a valid Bangladesh mobile number (01XXXXXXXXX or 8801XXXXXXXXX)');
        }
        if (mb_strlen((string) $t('customer_note')) > 500) {
            self::raise('Customer note must be 500 characters or less');
        }
        $catalog = $pid === null ? null : DB::table('products')->where('id', $pid)->value('price');
        if ($pid !== null && $catalog === null) {
            self::raise('Product not found');
        }
        $unitOld = N::col($c['unit_price'], 'abandoned_checkouts', 'unit_price');
        $price = $has('unit_price') ? (($t('unit_price') === null || $t('unit_price') === '') ? null : N::of($t('unit_price')))
            : (($has('product_id') && $pid !== $c['product_id']) ? null : $unitOld);
        if ($price !== null && (N::cmp($price, '0') < 0 || N::cmp($price, '10000000') > 0)) {
            self::raise('Invalid unit price');
        }
        $base = N::coalesce($price, $catalog);
        $sub = $base === null ? N::coalesce($c['subtotal'], '0') : N::mul($base, (string) $qty);
        $discRaw = $t('discount_amount');
        $disc = N::coalesce(($discRaw === null || $discRaw === '') ? null : N::of($discRaw), N::col($c['discount_amount'], 'abandoned_checkouts', 'discount_amount'), '0');
        if (N::cmp($disc, '0') < 0) {
            self::raise('Discount cannot be negative');
        }
        $disc = N::least($disc, N::add($sub, $ship));
        if (N::cmp($disc, '0') > 0 && self::nb($has('discount_reason') ? $t('discount_reason') : $c['discount_reason']) === null) {
            self::raise('A reason is required for the discount');
        }
        $tot = N::greatest(N::sub(N::add($sub, $ship), $disc), '0');
        foreach (array_keys($patch) as $k) {
            $nv = $t($k);
            $ov = self::jsonText('abandoned_checkouts', $k, $c[$k] ?? null);
            if ($nv !== $ov) {
                self::_incAudit($ctx, $id, $k, $ov, $nv, $r, 'edit');
            }
        }
        $trimNull = fn ($k, $cur) => $has($k) ? self::nb($t($k)) : $cur;
        $ch = [
            'name' => $has('name') ? (trim((string) $t('name'), ' ') === '' ? null : trim((string) $t('name'), ' ')) : $c['name'],
            'phone' => $has('phone') ? '88'.self::bdPhoneNorm($t('phone')) : $c['phone'],
            'address' => $trimNull('address', $c['address']), 'district' => $trimNull('district', $c['district']),
            'city' => $trimNull('city', $c['city']), 'thana' => $trimNull('thana', $c['thana']),
            'customer_note' => $trimNull('customer_note', $c['customer_note']), 'discount_reason' => $trimNull('discount_reason', $c['discount_reason']),
            'follow_up_at' => $has('follow_up_at') ? (($t('follow_up_at') ?? '') === '' ? null : Casts::parseTimestamp($t('follow_up_at'))) : $c['follow_up_at'],
            'requested_delivery_date' => $has('requested_delivery_date') ? (($t('requested_delivery_date') ?? '') === '' ? null : Casts::fromJson('date', $t('requested_delivery_date'))) : $c['requested_delivery_date'],
            'product_id' => $pid, 'quantity' => $qty, 'shipping_cost' => $ship, 'unit_price' => $price, 'discount_amount' => $disc,
            'subtotal' => $sub, 'total' => $tot, 'updated_at' => self::now(),
        ];
        self::upd($ctx, $id, $ch);

        return self::obj(['ok' => true, 'subtotal' => N::json($sub), 'discount' => N::json($disc), 'total' => N::json($tot)]);
    }

    public static function addIncompleteNote(Ctx $ctx, ?string $id, ?string $note): object
    {
        $n = self::bt($note);
        self::_assertIncompleteEditable($ctx, $id);
        if ($n === '' || mb_strlen($n) > 2000) {
            self::raise('Note must be 1-2000 characters');
        }
        $e = self::obj(['note' => $n, 'admin_id' => $ctx->uid, 'admin_name' => Funcs::staffDisplayName($ctx->uid), 'at' => Casts::timestamptz(self::now())]);
        $cur = DB::table('abandoned_checkouts')->where('id', $id)->value('recovery_notes');
        $arr = json_decode((string) ($cur ?? '[]'), false);
        // jsonb || object: array -> append; non-array -> [old, new]
        $arr = is_array($arr) ? array_merge($arr, [$e]) : [$arr, $e];
        self::upd($ctx, $id, ['recovery_notes' => json_encode($arr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        self::_incAudit($ctx, $id, 'note', null, $n, null, 'note');

        return self::obj(['ok' => true]);
    }

    public static function setIncompleteHold(Ctx $ctx, ?string $id, ?string $until, ?string $reason): object
    {
        $r = self::nb($reason);
        self::_assertIncompleteEditable($ctx, $id);
        $c = DB::table('abandoned_checkouts')->where('id', $id)->first(['hold_until']);
        if ($until !== null) {
            if ($r === null) {
                self::raise('A reason is required to put on hold');
            }
            $u = (new \DateTimeImmutable($until, new \DateTimeZone('UTC')))->getTimestamp();
            if ($u <= time()) {
                self::raise('Hold date must be in the future');
            }
            if ($u > time() + 180 * 86400) {
                self::raise('Hold date must be within 180 days');
            }
        }
        self::upd($ctx, $id, ['hold_until' => $until, 'hold_reason' => $until === null ? null : $r,
            'hold_by_name' => $until === null ? null : Funcs::staffDisplayName($ctx->uid)]);
        self::_incAudit($ctx, $id, 'hold_until', self::tsText($c->hold_until ?? null), self::tsText($until), $r ?? 'Hold cleared', 'hold');

        return self::obj(['ok' => true]);
    }

    public static function convertIncompleteCheckout(Ctx $ctx, ?string $checkoutId, ?string $orderId): object
    {
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        if (! DB::table('orders')->where('id', $orderId)->whereRaw('COALESCE(is_deleted,0) = 0')->exists()) {
            self::raise('Linked order not found');
        }
        $c = DB::table('abandoned_checkouts')->where('id', $checkoutId)->lockForUpdate()->first(['converted_order_id']);
        if (! $c) {
            self::raise('Incomplete checkout not found');
        }
        if ($c->converted_order_id !== null && $c->converted_order_id !== $orderId) {
            self::raise('Already converted to another order');
        }
        self::upd($ctx, $checkoutId, ['converted_order_id' => $orderId, 'status' => 'converted', 'admin_status' => 'converted']);
        self::audit($ctx, $orderId, 'incomplete_conversion', null, $checkoutId, null, 'incomplete');

        return self::obj(['ok' => true]);
    }

    /** Admin "Delete permanently" on an incomplete (abandoned) checkout: admins only, rows only, audited. */
    public static function permanentDeleteAbandoned(Ctx $ctx, ?string $id): mixed
    {
        if ($ctx->uid === null || ! self::isAdmin($ctx->uid)) {
            self::raise('Only an admin can permanently delete incomplete orders');
        }
        $row = DB::table('abandoned_checkouts')->where('id', $id)->first(['id']);
        if (! $row) {
            self::raise('incomplete order not found');
        }
        self::_incAudit($ctx, $id, 'deleted', null, null, 'permanent delete', 'admin');
        self::w($ctx)->deleteWhere('abandoned_checkouts', ['id' => $id]);

        return null;
    }
}
