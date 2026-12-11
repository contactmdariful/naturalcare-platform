<?php

namespace App\Supa\Rpc;

use App\Supa\Casts;
use App\Supa\Ctx;
use App\Supa\Funcs;
use App\Supa\Schema;
use Illuminate\Support\Facades\DB;

/**
 * Order-domain function ports. Source: live pg_proc of the Supabase project
 * (pg_get_functiondef / md5-verified migration text), 2026-12-11. Each method
 * mirrors its SQL body statement for statement; comments only where the
 * translation is not obvious.
 */
class Orders extends Base
{
    public const STATUSES = ['pending', 'waiting', 'confirmed', 'processing', 'shipped', 'delivered', 'partial_delivered', 'returned', 'hold', 'spam', 'cancelled'];

    /** to_jsonb(row) for a table row */
    public static function rowJson(string $table, array $row): object
    {
        $o = [];
        foreach (Schema::columns($table) as $name => $def) {
            $o[$name] = Casts::toJson($def['pg'], $row[$name] ?? null);
        }

        return (object) $o;
    }

    // ------------------------------------------------------------------ helpers exposed as functions

    public static function _assertOrderEditable(Ctx $ctx, string $id): void
    {
        Funcs::assertOrderEditable($ctx, $id);
    }

    public static function _assertOrderNotLockedByOther(Ctx $ctx, string $id): void
    {
        $o = DB::table('orders')->where('id', $id)->first(['locked_by', 'locked_by_name', 'locked_at']);
        if (! $o) {
            self::raise('Order not found');
        }
        if ($o->locked_by !== null && $o->locked_by !== $ctx->uid && $o->locked_at !== null && ! Funcs::olderThan($o->locked_at, 300)) {
            self::raise('Locked by '.($o->locked_by_name ?? 'another staff member'));
        }
    }

    public static function _orderAudit(Ctx $ctx, string $id, ?string $field, ?string $old, ?string $new, ?string $reason, ?string $source): void
    {
        self::audit($ctx, $id, $field, $old, $new, $reason, $source);
    }

    public static function nextOrderNumber(Ctx $ctx): string
    {
        return Funcs::nextOrderNumber();
    }

    public static function orderTransitionAllowed(Ctx $ctx, ?string $from, ?string $to, ?string $holdPrev, ?string $cancelSource): ?bool
    {
        if ($from === null) {
            return false;            // CASE NULL WHEN ... -> ELSE false
        }
        if ($to === null) {
            return null;             // _to IN (...) with NULL -> NULL
        }

        return Funcs::orderTransitionAllowed($from, $to, $holdPrev, $cancelSource);
    }

    public static function bdPhoneNormFn(Ctx $ctx, ?string $p): string
    {
        return self::bdPhoneNorm($p);
    }

    public static function staffDisplayName(Ctx $ctx, ?string $uid): string
    {
        return Funcs::staffDisplayName($uid);
    }

    /** public.order_cod_amount(order_id) */
    public static function orderCodAmount(Ctx $ctx, ?string $id): ?string
    {
        if ($ctx->uid !== null && ! self::isStaff($ctx->uid)) {
            return null;
        }
        $o = DB::table('orders')->where('id', $id)->first(['cod_manual', 'cod_manual_amount', 'total', 'advance_payment_status', 'advance_payment_amount', 'advance_payment']);
        if (! $o) {
            return null;
        }
        if ((bool) $o->cod_manual && $o->cod_manual_amount !== null) {
            return N::col($o->cod_manual_amount, 'orders', 'cod_manual_amount');
        }
        $adv = $o->advance_payment_status === 'paid'
            ? N::coalesce(N::nullIfZero($o->advance_payment_amount), $o->advance_payment, '0')
            : '0';

        return N::greatest(N::sub(N::coalesce($o->total, '0'), $adv), '0');
    }

    // ------------------------------------------------------------------ status

    public static function changeOrderStatus(Ctx $ctx, ?string $id, ?string $new, ?string $reason, ?string $followUpAt, ?bool $override): object
    {
        $me = $ctx->uid;
        $r = self::nb($reason);
        $src = 'staff';
        if (! self::canEditOrders($me)) {
            self::raise('not authorized');
        }
        if (! in_array($new, self::STATUSES, true)) {
            self::raise("Unknown status $new");
        }
        Funcs::assertOrderEditable($ctx, $id);
        $o = self::orderForUpdate($id);
        $old = $o['status'];
        if ($old === $new && $old !== 'waiting') {
            return self::obj(['ok' => true, 'status' => $old, 'unchanged' => true]);
        }
        if (! Funcs::orderTransitionAllowed($old, $new, $o['hold_previous_status'], $o['cancel_source'])) {
            if ($override && self::hasRole($me, 'super_admin')) {
                if ($r === null) {
                    self::raise('A reason is required for an override');
                }
                $src = 'override';
            } else {
                self::raise("Cannot move order from $old to $new");
            }
        }
        if (in_array($new, ['waiting', 'hold', 'spam', 'cancelled'], true) && $r === null) {
            self::raise('A reason is required for this status');
        }
        if ($new === 'waiting' && $followUpAt === null) {
            self::raise('A follow-up date and time is required for Waiting');
        }
        if ($new === 'shipped' && $src !== 'override' && ($o['consignment_id'] ?? '') === '' && ($o['pathao_consignment_id'] ?? '') === '' && $r === null) {
            self::raise('Shipping needs a courier consignment, or a reason for manual handover');
        }
        if ($new === 'partial_delivered') {
            $c = DB::selectOne('SELECT SUM(COALESCE(delivered_quantity,0) > 0) AS d, SUM(COALESCE(delivered_quantity,0) < quantity) AS t FROM order_items WHERE order_id = ?', [$id]);
            if ((int) $c->d === 0 || (int) $c->t === 0) {
                self::raise('Record delivered and returned quantities first (some, but not all, items must be delivered)');
            }
        }
        if ($old === 'cancelled' && $new === 'processing') {
            $src = 'reship';
        }

        self::setConfig($ctx, 'app.status_reason', $r ?? '');
        self::setConfig($ctx, 'app.change_source', $src);
        $now = self::now();
        $reship = $src === 'reship';
        $changes = [
            'status' => $new,
            'status_reason' => $r,
            'follow_up_at' => in_array($new, ['waiting', 'hold'], true) ? $followUpAt : null,
            'hold_previous_status' => $new === 'hold' ? $old : ($old === 'hold' ? null : $o['hold_previous_status']),
            'cancel_source' => $new === 'cancelled' ? 'staff'
                : (($old === 'cancelled' && $new === 'returned') ? $o['cancel_source']
                : (($new === 'processing' && $old === 'cancelled') ? null : $o['cancel_source'])),
            'cancelled_at' => $new === 'cancelled' ? $now : $o['cancelled_at'],
            'delivered_at' => $new === 'delivered' ? $now : $o['delivered_at'],
            'shipped_at' => $new === 'shipped' ? ($o['shipped_at'] ?? $now) : $o['shipped_at'],
            'reship_count' => $reship ? ((int) $o['reship_count']) + 1 : $o['reship_count'],
        ];
        if ($reship) {
            $prev = json_decode((string) ($o['previous_consignments'] ?? '[]'), true);
            $prev = is_array($prev) ? $prev : [];
            $prev[] = self::obj([
                'consignment_id' => $o['consignment_id'], 'pathao_consignment_id' => $o['pathao_consignment_id'],
                'tracking_number' => $o['tracking_number'], 'courier_name' => $o['courier_name'],
                'delivery_status' => $o['delivery_status'], 'archived_at' => Casts::timestamptz($now),
            ]);
            $changes += ['previous_consignments' => self::jenc(array_values($prev)), 'consignment_id' => null, 'pathao_consignment_id' => null,
                'tracking_number' => null, 'pathao_status' => null, 'delivery_status' => null];
        }
        self::updateOrder($ctx, $id, $changes);
        self::setConfig($ctx, 'app.status_reason', '');
        self::setConfig($ctx, 'app.change_source', '');

        return self::obj(['ok' => true, 'old_status' => $old, 'status' => $new, 'source' => $src]);
    }

    public static function prepareReship(Ctx $ctx, ?string $id, ?string $reason): object
    {
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        Funcs::assertOrderEditable($ctx, $id);
        if (self::nb($reason) === null) {
            self::raise('A reason is required to reship');
        }
        $o = DB::table('orders')->where('id', $id)->first(['status', 'cancel_source']);
        if (! $o) {
            self::raise('Order not found');
        }
        if ($o->status !== 'cancelled' || ($o->cancel_source ?? '') !== 'courier') {
            self::raise('Only courier-cancelled orders can be reshipped');
        }

        return self::changeOrderStatus($ctx, $id, 'processing', $reason, null, false);
    }

    // ------------------------------------------------------------------ stock / trash / delete

    public static function restoreOrderStock(Ctx $ctx, ?string $id, ?string $reason): object
    {
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        Funcs::assertOrderEditable($ctx, $id);
        $o = self::orderForUpdate($id);
        if (! $o) {
            self::raise('Order not found');
        }
        $meta = self::jdec($o['metadata']);
        if ((self::jtext($meta, 'stock_restored') ?? '') === 'true') {
            return self::obj(['ok' => true, 'already_restored' => true]);
        }
        if (! (in_array($o['status'], ['returned', 'partial_delivered', 'abandoned'], true)
            || ($o['status'] === 'cancelled' && ($o['cancel_source'] ?? '') !== 'courier'))) {
            self::raise('Stock is restored only when goods are physically back (Returned or Partial)');
        }
        $n = 0;
        foreach (DB::table('order_items')->where('order_id', $id)->lockForUpdate()->get() as $it) {
            $q = $o['status'] === 'partial_delivered' ? (int) ($it->returned_quantity ?? 0) : max((int) $it->quantity - (int) ($it->delivered_quantity ?? 0), 0);
            if ($it->product_id !== null && $q > 0) {
                Stock::bumpProductStock($ctx, $it->product_id, $q);
                self::audit($ctx, $id, 'stock_restore:'.$it->product_name, null, '+'.$q,
                    self::nb($reason) ?? 'Goods received back ('.$o['status'].')', 'stock');
                $n += $q;
            }
        }
        $meta['stock_restored'] = true;
        $meta['stock_restored_at'] = Casts::timestamptz(self::now());
        $meta['stock_restored_reason'] = $o['status'];
        $meta['stock_restored_units'] = $n;
        self::updateOrder($ctx, $id, ['metadata' => self::jenc($meta)]);

        return self::obj(['ok' => true, 'units' => $n]);
    }

    public static function setOrdersTrashed(Ctx $ctx, ?array $ids, ?bool $trashed, ?string $reason): object
    {
        $r = self::bt($reason);
        if ($ctx->uid === null || ! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        if (mb_strlen($r) < 3) {
            self::raise('A reason is required');
        }
        if ($trashed === null || ! $ids || count($ids) > 200) {
            self::raise('Select 1–200 orders');
        }
        $n = 0;
        foreach ($ids as $oid) {
            self::_assertOrderNotLockedByOther($ctx, $oid);
            $o = self::orderForUpdate($oid);
            if ((bool) ($o['is_deleted'] ?? false) === $trashed) {
                self::raise('Order '.($o['order_number'] ?? '').' is already '.($trashed ? 'in Trash' : 'active'));
            }
            self::updateOrder($ctx, $oid, ['is_deleted' => $trashed ? 1 : 0, 'deleted_at' => $trashed ? self::now() : null]);
            self::audit($ctx, $oid, 'trash', $trashed ? 'active' : 'trash', $trashed ? 'trash' : 'active', $r, $trashed ? 'soft_delete' : 'restore');
            $n++;
        }

        return self::obj(['ok' => true, 'count' => $n]);
    }

    public static function setCustomersTrashed(Ctx $ctx, ?array $ids, ?bool $trashed, ?string $reason): object
    {
        $r = self::bt($reason);
        $nC = 0;
        $nO = 0;
        if ($ctx->uid === null || ! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        if (mb_strlen($r) < 3) {
            self::raise('A reason is required');
        }
        if ($trashed === null || ! $ids || count($ids) > 100) {
            self::raise('Select 1–100 customers');
        }
        foreach ($ids as $cid) {
            $c = DB::table('customers')->where('id', $cid)->lockForUpdate()->first(['id', 'name', 'is_deleted']);
            if (! $c) {
                self::raise('Customer not found');
            }
            if ((bool) $c->is_deleted === $trashed) {
                self::raise('Customer '.$c->name.' is already '.($trashed ? 'in Trash' : 'active'));
            }
            $moved = [];
            foreach (DB::table('orders')->where('customer_id', $cid)->orderBy('id')->lockForUpdate()->get(['id', 'is_deleted']) as $o) {
                if ((bool) ($o->is_deleted ?? false) !== $trashed) {
                    self::_assertOrderNotLockedByOther($ctx, $o->id);
                    self::updateOrder($ctx, $o->id, ['is_deleted' => $trashed ? 1 : 0, 'deleted_at' => $trashed ? self::now() : null]);
                    self::audit($ctx, $o->id, 'trash', $trashed ? 'active' : 'trash', $trashed ? 'trash' : 'active', $r, $trashed ? 'customer_soft_delete' : 'customer_restore');
                    $moved[] = $o->id;
                    $nO++;
                }
            }
            self::w($ctx)->updateWhere('customers', ['id' => $cid], ['is_deleted' => $trashed ? 1 : 0, 'deleted_at' => $trashed ? self::now() : null]);
            self::w($ctx)->insertRow('customer_audit_history', [
                'customer_id' => $cid, 'field' => 'trash', 'old_value' => $trashed ? 'active' : 'trash', 'new_value' => $trashed ? 'trash' : 'active',
                'reason' => $r, 'details' => json_encode(['orders' => $moved]), 'actor_id' => $ctx->uid, 'actor_name' => Funcs::staffDisplayName($ctx->uid),
            ]);
            $nC++;
        }

        return self::obj(['ok' => true, 'customers' => $nC, 'orders' => $nO]);
    }

    public static function _permanentDeleteOrderInternal(Ctx $ctx, ?string $id, ?string $reason): void
    {
        $o = self::orderForUpdate($id);
        if (! $o) {
            self::raise('Order not found');
        }
        if ($o['order_number'] === '338') {
            self::raise('Order #338 is protected and cannot be permanently deleted');
        }
        $rows = fn (string $t, string $col) => array_map(fn ($r) => self::rowJson($t, (array) $r), DB::table($t)->where($col, $id)->get()->all());
        $snap = self::obj([
            'order' => self::rowJson('orders', $o),
            'items' => $rows('order_items', 'order_id'),
            'payments' => $rows('payments', 'order_id'),
            'incomplete_checkouts' => array_map(fn ($a) => ['id' => $a], DB::table('abandoned_checkouts')->where('converted_order_id', $id)->pluck('id')->all()),
            'audit_history' => $rows('order_audit_history', 'order_id'),
        ]);
        self::w($ctx)->insertRow('order_deletion_log', [
            'order_id' => $id, 'order_number' => $o['order_number'], 'customer_id' => $o['customer_id'], 'reason' => $reason,
            'actor_id' => $ctx->uid, 'actor_name' => Funcs::staffDisplayName($ctx->uid), 'snapshot' => self::jenc($snap),
        ]);
        self::w($ctx)->updateWhere('abandoned_checkouts', ['converted_order_id' => $id], ['converted_order_id' => null]);
        self::w($ctx)->deleteWhere('webhook_logs', ['order_id' => $id]);
        self::w($ctx)->deleteWhere('courier_logs', ['order_id' => $id]);
        self::w($ctx)->deleteWhere('orders', ['id' => $id]);
    }

    public static function permanentDeleteOrders(Ctx $ctx, ?array $ids, ?string $reason): object
    {
        if ($ctx->uid === null || ! self::hasRole($ctx->uid, 'super_admin')) {
            self::raise('Only a Super Admin can permanently delete orders');
        }
        if (mb_strlen(self::bt($reason)) < 3) {
            self::raise('A reason is required');
        }
        if (! $ids || count($ids) > 200) {
            self::raise('Select 1–200 orders');
        }
        $n = 0;
        foreach ($ids as $oid) {
            if (! DB::table('orders')->where('id', $oid)->where('is_deleted', 1)->exists()) {
                self::raise("Order $oid must be moved to Trash before permanent deletion");
            }
            self::_permanentDeleteOrderInternal($ctx, $oid, self::bt($reason));
            $n++;
        }

        return self::obj(['ok' => true, 'deleted' => $n]);
    }

    public static function permanentDeleteCustomers(Ctx $ctx, ?array $ids, ?string $reason): object
    {
        if ($ctx->uid === null || ! self::hasRole($ctx->uid, 'super_admin')) {
            self::raise('Only a Super Admin can permanently delete customers');
        }
        if (mb_strlen(self::bt($reason)) < 3) {
            self::raise('A reason is required');
        }
        if (! $ids || count($ids) > 100) {
            self::raise('Select 1–100 customers');
        }
        $nC = 0;
        $nO = 0;
        foreach ($ids as $cid) {
            if (! DB::table('customers')->where('id', $cid)->lockForUpdate()->exists()) {
                self::raise("Customer $cid not found");
            }
            foreach (DB::table('orders')->where('customer_id', $cid)->pluck('id') as $oid) {
                self::_permanentDeleteOrderInternal($ctx, $oid, self::bt($reason));
                $nO++;
            }
            self::w($ctx)->deleteWhere('payments', ['customer_id' => $cid]);
            self::w($ctx)->deleteWhere('customers', ['id' => $cid]);
            $nC++;
        }

        return self::obj(['ok' => true, 'customers' => $nC, 'orders' => $nO]);
    }

    // ------------------------------------------------------------------ edits

    public static function setDispatchLocation(Ctx $ctx, ?string $id, ?int $cityId, ?int $zoneId, ?string $district, ?string $thana): object
    {
        $d = self::nb($district);
        $t = self::nb($thana);
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        Funcs::assertOrderEditable($ctx, $id);
        if ($cityId !== null || $zoneId !== null) {
            if ($cityId === null || $zoneId === null) {
                self::raise('Pathao needs both City and Zone');
            }
            if (! DB::table('pathao_zones')->where('pathao_zone_id', $zoneId)->where('pathao_city_id', $cityId)->exists()) {
                self::raise('Unknown Pathao City/Zone');
            }
        } elseif ($d === null || $t === null) {
            self::raise('District and Thana are required');
        }
        $o = DB::table('orders')->where('id', $id)->first(['shipping_city_id', 'shipping_zone_id', 'shipping_district', 'shipping_thana']);
        self::updateOrder($ctx, $id, ['shipping_city_id' => $cityId, 'shipping_zone_id' => $zoneId,
            'shipping_district' => $d ?? $o->shipping_district, 'shipping_thana' => $t ?? $o->shipping_thana]);
        $ws = fn (...$xs) => implode(' / ', array_filter(array_map(fn ($x) => $x === null ? null : (string) $x, $xs), fn ($x) => $x !== null));
        self::audit($ctx, $id, 'dispatch_location', $ws($o->shipping_city_id, $o->shipping_zone_id, $o->shipping_district, $o->shipping_thana),
            $ws($cityId, $zoneId, $d, $t), null, 'dispatch');

        return self::obj(['ok' => true]);
    }

    public static function updateOrderCustomer(Ctx $ctx, ?string $id, ?string $name, ?string $phone, ?string $email, ?string $gender, ?string $note, ?string $courierId, ?string $reason): object
    {
        $g = self::nb($gender);
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        Funcs::assertOrderEditable($ctx, $id);
        if (self::bt($name) === '') {
            self::raise('Customer name is required');
        }
        if (! preg_match('/^01[3-9][0-9]{8}$/', self::bdPhoneNorm($phone))) {
            self::raise('Enter a valid Bangladesh mobile number (01XXXXXXXXX or 8801XXXXXXXXX)');
        }
        if ($g !== null && ! in_array($g, ['male', 'female', 'other'], true)) {
            self::raise('Invalid gender');
        }
        $o = self::orderForUpdate($id);
        $nm = self::bt($name);
        if ($o['customer_name'] !== $nm) {
            self::audit($ctx, $id, 'customer_name', $o['customer_name'], $nm, $reason, 'edit');
        }
        if (self::bdPhoneNorm($o['customer_phone']) !== self::bdPhoneNorm($phone)) {
            self::audit($ctx, $id, 'customer_phone', $o['customer_phone'], self::bdPhoneNorm($phone), $reason, 'edit');
        }
        if (($o['customer_email'] ?? '') !== ($email === null ? '' : self::bt($email))) {
            self::audit($ctx, $id, 'customer_email', $o['customer_email'], self::nb($email), $reason, 'edit');
        }
        if ($o['customer_gender'] !== $g) {
            self::audit($ctx, $id, 'customer_gender', $o['customer_gender'], $g, $reason, 'edit');
        }
        if (($o['notes'] ?? '') !== ($note ?? '')) {
            self::audit($ctx, $id, 'customer_note', $o['notes'], ($note === '' ? null : $note), $reason, 'edit');
        }
        if ($o['courier_id'] !== $courierId) {
            self::audit($ctx, $id, 'courier', $o['courier_id'], $courierId, $reason, 'edit');
        }
        self::updateOrder($ctx, $id, [
            'customer_name' => $nm,
            'customer_phone' => self::bdPhoneNorm($o['customer_phone']) === self::bdPhoneNorm($phone) ? $o['customer_phone'] : '88'.self::bdPhoneNorm($phone),
            'customer_email' => self::nb($email), 'customer_gender' => $g,
            'notes' => ($note === '' ? null : $note), 'courier_id' => $courierId,
        ]);

        return self::obj(['ok' => true]);
    }

    public static function updateOrderAddress(Ctx $ctx, ?string $id, ?string $address, ?string $zone, ?string $reason): object
    {
        $a = self::bt($address);
        $z = self::bt($zone);
        $changed = false;
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        Funcs::assertOrderEditable($ctx, $id);
        if (mb_strlen($a) < 5 || mb_strlen($a) > 500) {
            self::raise('Enter a valid address (5–500 characters)');
        }
        if (! in_array($z, ['inside_dhaka', 'outside_dhaka'], true)) {
            self::raise('Invalid delivery zone');
        }
        $o = self::orderForUpdate($id);
        if ((bool) ($o['is_deleted'] ?? false)) {
            self::raise('Order is deleted');
        }
        if (in_array($o['status'], ['shipped', 'delivered', 'partial_delivered', 'returned', 'cancelled', 'spam'], true)) {
            self::raise('Address cannot be changed in status '.$o['status']);
        }
        if ($o['customer_address'] !== $a) {
            self::audit($ctx, $id, 'customer_address', $o['customer_address'], $a, $reason, 'edit');
            $changed = true;
        }
        if ($o['shipping_zone'] !== $z) {
            self::audit($ctx, $id, 'shipping_zone', $o['shipping_zone'], $z, $reason, 'edit');
            $changed = true;
        }
        if ($changed) {
            self::updateOrder($ctx, $id, ['customer_address' => $a, 'shipping_zone' => $z]);
            if ($o['customer_id'] !== null) {
                self::w($ctx)->updateWhere('customers', ['id' => $o['customer_id']], ['address' => $a]);
            }
        }

        return self::obj(['ok' => true, 'changed' => $changed]);
    }

    public static function updateOrderPricing(Ctx $ctx, ?string $id, mixed $items, ?string $discount, ?string $shipping, ?string $reason): object
    {
        $r = self::nb($reason);
        $changed = false;
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        Funcs::assertOrderEditable($ctx, $id);
        $o = self::orderForUpdate($id);
        foreach ((is_array($items) ? $items : []) as $it) {
            $it = is_array($it) ? $it : [];
            $itemId = self::juuid($it, 'id');
            $cur = DB::table('order_items')->where('id', $itemId)->where('order_id', $id)->lockForUpdate()->first();
            if (! $cur) {
                self::raise('Item does not belong to this order');
            }
            $q = self::jint($it, 'quantity') ?? (int) $cur->quantity;
            if ($q !== (int) $cur->quantity) {
                self::raise('Change quantities with the product edit step so stock stays correct');
            }
            $p = self::jtext($it, 'unit_price') !== null ? N::of(self::jtext($it, 'unit_price')) : $cur->product_price;
            if ($p !== null && N::cmp($p, '0') < 0) {
                self::raise('Price cannot be negative');
            }
            if (N::distinct($p, $cur->product_price)) {
                self::audit($ctx, $id, 'unit_price:'.$cur->product_name, $cur->product_price, $p, $r, 'pricing');
                $changed = true;
            }
            self::w($ctx)->updateWhere('order_items', ['id' => $cur->id], ['product_price' => $p, 'total' => $p === null ? null : N::mul((string) $q, $p)]);
        }
        $sub = '0';
        foreach (DB::table('order_items')->where('order_id', $id)->get(['product_price', 'quantity']) as $row) {
            $sub = N::add($sub, N::mul(N::coalesce($row->product_price, '0'), (string) $row->quantity));
        }
        $ship = N::greatest(N::coalesce($shipping, $o['shipping_cost'], '0'), '0');
        $disc = N::least(N::greatest(N::coalesce($discount, $o['discount_amount'], '0'), '0'), N::add($sub, $ship));
        $oldDisc = N::coalesce($o['discount_amount'], '0');
        $oldShip = N::coalesce($o['shipping_cost'], '0');
        $oldTot = N::coalesce($o['total'], '0');
        if (N::distinct($disc, $oldDisc)) {
            if ($r === null) {
                self::raise('A reason is required to change the discount');
            }
            self::audit($ctx, $id, 'discount', $oldDisc, $disc, $r, 'pricing');
            $changed = true;
        }
        if (N::distinct($ship, $oldShip)) {
            self::audit($ctx, $id, 'delivery_charge', $oldShip, $ship, $r, 'pricing');
            $changed = true;
        }
        $tot = N::greatest(N::sub(N::add($sub, $ship), $disc), '0');
        if (N::distinct($tot, $oldTot)) {
            self::audit($ctx, $id, 'total', $oldTot, $tot, $r, 'pricing');
            $changed = true;
        }
        if ($changed && (bool) $o['cod_manual']) {
            self::audit($ctx, $id, 'cod', N::col($o['cod_manual_amount'], 'orders', 'cod_manual_amount'), 'auto', 'Manual COD cleared after price change', 'pricing');
        }
        self::updateOrder($ctx, $id, [
            'subtotal' => $sub, 'shipping_cost' => $ship, 'discount_amount' => $disc, 'total' => $tot,
            'discount_note' => N::distinct($disc, $oldDisc) ? $r : $o['discount_note'],
            'cod_manual' => $changed ? 0 : $o['cod_manual'],
            'cod_manual_amount' => $changed ? null : $o['cod_manual_amount'],
            'cod_manual_reason' => $changed ? null : $o['cod_manual_reason'],
        ]);

        return self::obj(['ok' => true, 'subtotal' => N::json($sub), 'shipping' => N::json($ship), 'discount' => N::json($disc),
            'total' => N::json($tot), 'cod' => N::json(self::orderCodAmount($ctx, $id)), 'changed' => $changed]);
    }

    public static function setManualCod(Ctx $ctx, ?string $id, ?string $amount, ?string $reason): object
    {
        $r = self::nb($reason);
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        Funcs::assertOrderEditable($ctx, $id);
        $o = self::orderForUpdate($id);
        if ($amount === null) {
            self::updateOrder($ctx, $id, ['cod_manual' => 0, 'cod_manual_amount' => null, 'cod_manual_reason' => null]);
            self::audit($ctx, $id, 'cod', N::col($o['cod_manual_amount'], 'orders', 'cod_manual_amount'), 'auto', $r, 'cod');
        } else {
            if (N::cmp($amount, '0') < 0) {
                self::raise('COD cannot be negative');
            }
            if ($r === null) {
                self::raise('A reason is required for a manual COD amount');
            }
            self::audit($ctx, $id, 'cod', N::coalesce(self::orderCodAmount($ctx, $id), '0'), $amount, $r, 'cod');
            self::updateOrder($ctx, $id, ['cod_manual' => 1, 'cod_manual_amount' => $amount, 'cod_manual_reason' => $r]);
        }

        return self::obj(['ok' => true, 'cod' => N::json(self::orderCodAmount($ctx, $id))]);
    }

    public static function clearAdvancePayment(Ctx $ctx, ?string $id, ?string $reason): object
    {
        $r = self::nb($reason);
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        if ($r === null) {
            self::raise('A reason is required to clear an advance payment');
        }
        Funcs::assertOrderEditable($ctx, $id);
        $o = self::orderForUpdate($id);
        if (! $o) {
            self::raise('Order not found');
        }
        if ($o['payment_status'] === 'paid') {
            self::raise('This order was paid online; the payment cannot be cleared here');
        }
        if (($o['advance_payment_status'] ?? '') !== 'paid') {
            return self::obj(['ok' => true, 'unchanged' => true]);
        }
        self::updateOrder($ctx, $id, ['advance_payment_status' => 'not_required', 'advance_payment_amount' => null, 'advance_payment_method' => null,
            'advance_payment_notes' => null, 'advance_payment_collected_at' => null, 'advance_payment_collected_by' => null]);
        self::audit($ctx, $id, 'advance_payment', 'paid '.N::coalesce($o['advance_payment_amount'], '0'), 'cleared', $r, 'payment_staff');

        return self::obj(['ok' => true, 'cod' => N::json(self::orderCodAmount($ctx, $id))]);
    }

    public static function confirmAdvancePayment(Ctx $ctx, ?string $id, ?string $txn, ?string $source, ?string $amount, ?string $method, ?string $notes, ?string $reason): object
    {
        $me = $ctx->uid;
        $r = self::nb($reason);
        $gateway = $me === null && str_starts_with((string) $source, 'uddoktapay');
        if ($me === null && ! $ctx->isPrivileged()) {
            self::raise('not authorized');
        }
        if ($me !== null && ! self::canEditOrders($me)) {
            self::raise('not authorized');
        }
        if ($me !== null) {
            Funcs::assertOrderEditable($ctx, $id);
        }
        $o = self::orderForUpdate($id);
        if (! $o) {
            return self::obj(['ok' => false, 'reason' => 'not_found']);
        }
        $old = $o['status'];
        $already = $o['advance_payment_status'] === 'paid';
        $amt = N::coalesce($amount, N::nullIfZero($o['advance_payment_amount']), N::nullIfZero($o['advance_payment']));
        if ($me !== null) {
            if ($amount === null || N::cmp($amount, '0') <= 0) {
                self::raise('Enter a valid advance amount');
            }
            if (N::cmp($amount, N::coalesce($o['total'], '0')) > 0) {
                self::raise('Advance cannot be more than the order total ('.N::coalesce($o['total'], '0').')');
            }
            if ($already && N::cmp($amount, N::coalesce($o['advance_payment_amount'], '0')) === 0 && ($method ?? '') === ($o['advance_payment_method'] ?? '')
                && ($txn ?? '') === ($o['payment_transaction_id'] ?? '') && ($notes ?? '') === ($o['advance_payment_notes'] ?? '')) {
                return self::obj(['ok' => true, 'already_paid' => true, 'unchanged' => true, 'status' => $old]);
            }
            if ($already && $r === null) {
                self::raise('This advance is already recorded. A reason is required to correct it');
            }
        } elseif ($already) {
            return self::obj(['ok' => true, 'already_paid' => true, 'status' => $old]);
        }
        $newst = in_array($old, ['pending', 'waiting'], true) ? 'confirmed' : $old;
        self::setConfig($ctx, 'app.status_reason', 'Advance payment confirmed'.($txn === null ? '' : ' '.$txn));
        self::setConfig($ctx, 'app.change_source', $me === null ? ($source ?? 'payment') : 'payment_staff');
        $now = self::now();
        $paymentStatus = $o['payment_status'];
        if ($gateway && in_array($paymentStatus, ['unpaid', 'partial'], true)) {
            $tot = N::coalesce($o['total'], '0');
            $paymentStatus = (N::cmp(N::coalesce($amt, '0'), $tot) >= 0 && N::cmp($tot, '0') > 0) ? 'paid' : 'partial';
        }
        self::updateOrder($ctx, $id, [
            'advance_payment_status' => 'paid', 'advance_payment_amount' => $amt,
            'advance_payment_method' => $me === null ? ($o['advance_payment_method'] ?? 'Gateway') : self::nb($method),
            'advance_payment_notes' => $me === null ? $o['advance_payment_notes'] : self::nb($notes),
            'advance_payment_collected_at' => $already ? ($o['advance_payment_collected_at'] ?? $now) : $now,
            'advance_payment_collected_by' => $me === null ? $o['advance_payment_collected_by'] : $me,
            'payment_status' => $paymentStatus,
            'payment_transaction_id' => self::nb($txn) ?? $o['payment_transaction_id'],
            'status' => $newst,
        ]);
        self::setConfig($ctx, 'app.status_reason', '');
        self::setConfig($ctx, 'app.change_source', '');
        self::audit($ctx, $id, 'advance_payment',
            $already ? 'paid '.N::coalesce($o['advance_payment_amount'], '0') : ($o['advance_payment_status'] ?? 'none'),
            'paid '.N::coalesce($amt, '0').(($method === null || $method === '') ? '' : ' via '.$method), $r ?? $txn,
            $me === null ? ($source ?? 'payment') : ($already ? 'payment_correction' : 'payment_staff'));

        return self::obj(['ok' => true, 'already_paid' => $already, 'old_status' => $old, 'status' => $newst, 'amount' => N::json($amt),
            'cod' => N::json(self::orderCodAmount($ctx, $id))]);
    }

    public static function recordItemDelivery(Ctx $ctx, ?string $id, mixed $items, ?string $reason): object
    {
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        Funcs::assertOrderEditable($ctx, $id);
        foreach ((is_array($items) ? $items : []) as $it) {
            $it = is_array($it) ? $it : [];
            $cur = DB::table('order_items')->where('id', self::juuid($it, 'id'))->where('order_id', $id)->lockForUpdate()->first();
            if (! $cur) {
                self::raise('Item does not belong to this order');
            }
            $d = self::jint($it, 'delivered') ?? 0;
            $rt = self::jint($it, 'returned') ?? 0;
            if ($d < 0 || $rt < 0 || $d + $rt > (int) $cur->quantity) {
                self::raise("Delivered + returned for {$cur->product_name} cannot exceed ordered quantity {$cur->quantity}");
            }
            self::audit($ctx, $id, 'delivery_qty:'.$cur->product_name, ((int) ($cur->delivered_quantity ?? 0)).'/'.((int) ($cur->returned_quantity ?? 0)), "$d/$rt", $reason, 'partial');
            self::w($ctx)->updateWhere('order_items', ['id' => $cur->id], ['delivered_quantity' => $d, 'returned_quantity' => $rt]);
        }

        return self::obj(['ok' => true]);
    }

    public static function assignOrder(Ctx $ctx, ?string $id, ?string $userId): object
    {
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        if ($userId !== null && ! self::canEditOrders($userId)) {
            self::raise('target cannot edit orders');
        }
        $o = DB::table('orders')->where('id', $id)->lockForUpdate()->first(['assigned_to', 'assigned_to_name']);
        if (! $o) {
            self::raise('Order not found');
        }
        Funcs::assertOrderEditable($ctx, $id);
        $nm = $userId === null ? null : Funcs::staffDisplayName($userId);
        self::updateOrder($ctx, $id, ['assigned_to' => $userId, 'assigned_to_name' => $nm]);
        if ($o->assigned_to !== $userId) {
            self::audit($ctx, $id, 'assigned_to', $o->assigned_to_name, $nm, 'Assigned manually', 'edit');
        }

        return self::obj(['ok' => true, 'assigned_to_name' => $nm]);
    }

    public static function setManualReview(Ctx $ctx, ?string $id, ?string $status, ?string $note): object
    {
        $n = mb_substr(preg_replace('/\s+/u', ' ', self::bt($note)), 0, 500);
        if ($ctx->uid === null || ! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        if (! in_array($status, ['reviewed_safe', 'advance_required', 'confirmed_no_advance', 'advance_collected'], true)) {
            self::raise('Invalid review status');
        }
        Funcs::assertOrderEditable($ctx, $id);
        $o = DB::table('orders')->where('id', $id)->lockForUpdate()->first(['id', 'manual_review_status', 'admin_review_notes']);
        $stamp = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Dhaka')))->format('Y-m-d H:i');
        $entry = '['.$stamp.' '.Funcs::staffDisplayName($ctx->uid).'] '.($n !== '' ? $n : $status);
        $merged = mb_substr(($o->admin_review_notes === null ? '' : $o->admin_review_notes."\n").$entry, -8000);
        self::updateOrder($ctx, $id, ['manual_review_status' => $status, 'admin_review_notes' => $merged]);
        self::audit($ctx, $id, 'manual_review', $o->manual_review_status ?? 'none', $status, $n === '' ? null : $n, 'staff');

        return self::obj(['ok' => true, 'old_status' => $o->manual_review_status ?? 'none', 'status' => $status]);
    }

    // ------------------------------------------------------------------ items / manual order

    public static function modifyOrderItems(Ctx $ctx, ?string $id, mixed $add, ?array $removeIds, ?string $reason, mixed $quantities): object
    {
        $r = self::nb($reason);
        $touched = false;
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        Funcs::assertOrderEditable($ctx, $id);
        $o = self::orderForUpdate($id);
        if (! $o) {
            self::raise('Order not found');
        }
        if (! in_array($o['status'], ['pending', 'waiting', 'confirmed', 'processing', 'hold', 'abandoned'], true)) {
            self::raise('Products cannot be changed once an order is '.$o['status']);
        }
        if ((self::jtext(self::jdec($o['metadata']), 'stock_restored') ?? '') === 'true') {
            self::raise('Stock for this order was already returned');
        }
        $nBefore = DB::table('order_items')->where('order_id', $id)->count();
        $removeIds = $removeIds ?? [];
        foreach ($removeIds ? DB::table('order_items')->whereIn('id', $removeIds)->lockForUpdate()->get() : [] as $cur) {
            if ($cur->order_id !== $id) {
                self::raise('Item does not belong to this order');
            }
            if ($cur->product_id !== null && (int) $cur->quantity > 0) {
                Stock::bumpProductStock($ctx, $cur->product_id, (int) $cur->quantity);
            }
            self::w($ctx)->deleteWhere('order_items', ['id' => $cur->id]);
            self::audit($ctx, $id, 'item_removed:'.$cur->product_name, $cur->quantity.' × '.$cur->product_price, null, $r, 'items');
            $touched = true;
        }
        if (count($removeIds) > 0 && count(array_unique($removeIds)) !== ($nBefore - DB::table('order_items')->where('order_id', $id)->count())) {
            self::raise('Item does not belong to this order');
        }
        foreach ((is_array($quantities) ? $quantities : []) as $it) {
            $it = is_array($it) ? $it : [];
            $cur = DB::table('order_items')->where('id', self::juuid($it, 'id'))->where('order_id', $id)->lockForUpdate()->first();
            if (! $cur) {
                self::raise('Item does not belong to this order');
            }
            $q = self::jint($it, 'quantity');
            if ($q === null || $q < 1 || $q > 999) {
                self::raise('Quantity must be between 1 and 999');
            }
            $d = $q - (int) $cur->quantity;
            if ($d === 0) {
                continue;
            }
            if ($cur->product_id !== null) {
                $stk = DB::table('products')->where('id', $cur->product_id)->lockForUpdate()->value('stock_quantity');
                if ($d > 0 && $stk !== null && (int) $stk < $d) {
                    self::raise("Not enough stock for \"{$cur->product_name}\" (available: $stk, extra requested: $d)");
                }
                if ($stk !== null) {
                    self::w($ctx)->updateWhere('products', ['id' => $cur->product_id], ['stock_quantity' => max(0, (int) $stk - $d)]);
                }
            }
            self::w($ctx)->updateWhere('order_items', ['id' => $cur->id], ['quantity' => $q, 'total' => N::mul((string) $q, N::coalesce($cur->product_price, '0'))]);
            self::audit($ctx, $id, 'quantity:'.$cur->product_name, (string) $cur->quantity, (string) $q, $r, 'items');
            $touched = true;
        }
        foreach ((is_array($add) ? $add : []) as $it) {
            $it = is_array($it) ? $it : [];
            $q = self::jint($it, 'quantity') ?? 0;
            if ($q < 1 || $q > 999) {
                self::raise('Quantity must be between 1 and 999');
            }
            $p = DB::table('products')->where('id', self::juuid($it, 'product_id'))->lockForUpdate()->first(['id', 'name_en', 'price', 'cost_price', 'stock_quantity']);
            if (! $p) {
                self::raise('Product not found');
            }
            if ($p->stock_quantity !== null && (int) $p->stock_quantity < $q) {
                self::raise("Not enough stock for \"{$p->name_en}\" (available: {$p->stock_quantity}, requested: $q)");
            }
            $price = N::coalesce($p->price, '0');
            $color = self::jtext($it, 'color');
            self::w($ctx)->insertRow('order_items', [
                'order_id' => $id, 'product_id' => $p->id, 'product_name' => $p->name_en, 'product_price' => $price,
                'cost_price' => N::coalesce($p->cost_price, '0'), 'color' => ($color === '' ? null : $color), 'quantity' => $q, 'total' => N::mul($price, (string) $q),
            ]);
            if ($p->stock_quantity !== null) {
                self::w($ctx)->updateWhere('products', ['id' => $p->id], ['stock_quantity' => (int) $p->stock_quantity - $q]);
            }
            self::audit($ctx, $id, 'item_added:'.$p->name_en, null, $q.' × '.$price, $r, 'items');
            $touched = true;
        }
        $nAfter = DB::table('order_items')->where('order_id', $id)->count();
        if ($nAfter === 0) {
            self::raise('Order must have at least one item');
        }
        if (! $touched) {
            return self::obj(['ok' => true, 'unchanged' => true, 'items' => $nAfter]);
        }
        if ((bool) $o['cod_manual']) {
            self::updateOrder($ctx, $id, ['cod_manual' => 0, 'cod_manual_amount' => null, 'cod_manual_reason' => null]);
            self::audit($ctx, $id, 'cod', N::col($o['cod_manual_amount'], 'orders', 'cod_manual_amount'), 'auto', 'Manual COD cleared after product change', 'items');
        }
        $res = (array) self::updateOrderPricing($ctx, $id, [], null, null, $r ?? 'Products changed');
        $res['items'] = $nAfter;

        return self::obj($res);
    }

    public static function createManualOrder(Ctx $ctx, mixed $customer, mixed $items, mixed $attribution, ?string $clientRef): object
    {
        $customer = is_array($customer) ? $customer : [];
        $attribution = is_array($attribution) ? $attribution : [];
        $nm = self::bt(self::jtext($customer, 'name'));
        $ph = preg_replace('/\D/', '', (string) self::jtext($customer, 'phone'));
        $addr = self::bt(self::jtext($customer, 'address'));
        $zone = (string) (self::jtext($customer, 'shipping_zone') ?? '');
        $nts = self::nb(self::jtext($customer, 'notes'));
        $ref = self::nb($clientRef);
        $isNew = false;
        $allowed = ['traffic_source', 'traffic_medium', 'campaign_name', 'fbp', 'fbc', 'utm_source', 'utm_medium', 'utm_campaign', 'ip_address', 'user_agent',
            'source_type', 'source_platform', 'source_campaign', 'source_adset', 'source_ad', 'source_session_id', 'attribution_confidence', 'attribution_match_method'];
        if ($ctx->uid === null || ! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        if ($ref !== null) {
            // pg_advisory_xact_lock(hashtext('manual_order:'||ref)) — released at commit like the xact lock
            DB::selectOne('SELECT GET_LOCK(?, 10) AS l', ['manual_order:'.substr(sha1($ref), 0, 40)]);
            DB::afterCommit(fn () => DB::selectOne('SELECT RELEASE_LOCK(?)', ['manual_order:'.substr(sha1($ref), 0, 40)]));
            $existing = DB::table('orders')->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.client_ref')) = ?", [$ref])
                ->where('created_at', '>', gmdate('Y-m-d H:i:s', time() - 86400))->value('id');
            if ($existing !== null) {
                return self::obj(['ok' => true, 'duplicate' => true, 'order_id' => $existing, 'order_number' => DB::table('orders')->where('id', $existing)->value('order_number')]);
            }
        }
        if ($nm === '' || mb_strlen($nm) > 120) {
            self::raise('Customer name is required');
        }
        if (preg_match('/^01[3-9][0-9]{8}$/', $ph)) {
            $ph = '88'.$ph;
        }
        if (! preg_match('/^8801[3-9][0-9]{8}$/', $ph)) {
            self::raise('Invalid phone number');
        }
        if (mb_strlen($addr) < 5 || mb_strlen($addr) > 500) {
            self::raise('Address is required');
        }
        if (! in_array($zone, ['inside_dhaka', 'outside_dhaka'], true)) {
            self::raise('Please select a shipping zone');
        }
        if (! is_array($items) || ! array_is_list($items) || count($items) === 0 || count($items) > 50) {
            self::raise('Add at least one product');
        }
        foreach ($items as $it) {
            if (! DB::table('products')->where('id', self::juuid(is_array($it) ? $it : [], 'product_id'))->exists()) {
                self::raise('Product not found');
            }
        }
        $rates = self::jdec(DB::table('site_settings')->where('key', 'shipping_rates')->value('value'));
        $num = fn ($k, $dflt) => (isset($rates[$k]) && (is_int($rates[$k]) || is_float($rates[$k]))) ? N::greatest('0', N::of($rates[$k])) : $dflt;
        $ship = $zone === 'inside_dhaka' ? $num('inside_dhaka', '60') : $num('outside_dhaka', '120');
        $cid = DB::table('customers')->where('phone', $ph)->lockForUpdate()->value('id');
        if ($cid === null) {
            $cid = self::w($ctx)->insertRow('customers', ['name' => $nm, 'phone' => $ph, 'address' => $addr])['id'];
            $isNew = true;
        }
        $meta = is_array($attribution['metadata'] ?? null) && ! array_is_list($attribution['metadata']) ? $attribution['metadata'] : [];
        $meta = array_merge($meta, ['created_via' => 'admin_manual', 'client_ref' => $ref, 'created_by' => $ctx->uid]);
        $order = self::w($ctx)->insertRow('orders', [
            'customer_id' => $cid, 'customer_name' => $nm, 'customer_phone' => $ph, 'customer_address' => $addr, 'shipping_zone' => $zone,
            'shipping_cost' => $ship, 'subtotal' => '0', 'total' => '0', 'notes' => $nts, 'status' => 'pending', 'order_source' => 'phone_call',
            'metadata' => self::jenc($meta),
        ]);
        $oid = $order['id'];
        $a = array_intersect_key($attribution, array_flip($allowed));
        if ($a !== []) {
            $set = [];
            foreach ($a as $k => $v) {
                // jsonb_populate_record: json -> column type (all of these are text columns)
                $set[$k] = $v === null ? null : (is_array($v) ? json_encode($v) : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v));
            }
            self::updateOrder($ctx, $oid, $set);
        }
        self::audit($ctx, $oid, 'created', null, 'manual order', 'Order created by staff', 'manual_order');
        self::updateOrder($ctx, $oid, ['locked_by' => $ctx->uid, 'locked_by_name' => Funcs::staffDisplayName($ctx->uid), 'locked_at' => self::now()]);
        $add = array_map(fn ($x) => ['product_id' => self::jtext($x, 'product_id'), 'quantity' => self::jint($x, 'quantity')], $items);
        self::modifyOrderItems($ctx, $oid, $add, [], 'Order created by staff', []);
        self::changeOrderStatus($ctx, $oid, 'confirmed', null, null, false);
        self::updateOrder($ctx, $oid, ['locked_by' => null, 'locked_by_name' => null, 'locked_at' => null]);
        $c = DB::table('customers')->where('id', $cid)->value('total_orders');
        self::w($ctx)->updateWhere('customers', ['id' => $cid], ['total_orders' => ((int) ($c ?? 0)) + 1]);
        $fin = DB::table('orders')->where('id', $oid)->first(['order_number', 'total']);

        return self::obj(['ok' => true, 'order_id' => $oid, 'order_number' => $fin->order_number, 'new_customer' => $isNew, 'total' => N::json($fin->total)]);
    }

    // ------------------------------------------------------------------ customer-facing lookups / tokens / gateway

    public static function issueOrderAccessToken(Ctx $ctx, ?string $id, ?int $ttl): string
    {
        $t = str_replace('-', '', Casts::uuid().Casts::uuid());
        if (! $ctx->isPrivileged()) {
            self::raise('service only');
        }
        $hours = max(min($ttl ?? 72, 720), 1);
        self::w($ctx)->insertRow('order_access_tokens', ['token_hash' => hash('sha256', $t), 'order_id' => $id,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + $hours * 3600).'.000000']);

        return $t;
    }

    private static function customerOrderJson(object $o): object
    {
        $items = array_map(fn ($i) => self::obj(['product_name' => $i->product_name, 'size' => $i->size, 'quantity' => (int) $i->quantity, 'price' => N::json($i->product_price)]),
            DB::table('order_items')->where('order_id', $o->id)->get(['product_name', 'size', 'quantity', 'product_price'])->all());

        return self::obj(['order_number' => $o->order_number, 'customer_name' => $o->customer_name, 'customer_phone' => $o->customer_phone,
            'customer_address' => $o->customer_address, 'subtotal' => N::json($o->subtotal), 'shipping_cost' => N::json($o->shipping_cost),
            'total' => N::json($o->total), 'shipping_zone' => $o->shipping_zone, 'items' => $items]);
    }

    public static function getOrderByAccessToken(Ctx $ctx, ?string $token, ?string $phone): object
    {
        $h = hash('sha256', (string) $token);
        $ip = trim(explode(',', (string) ($ctx->header('x-forwarded-for') ?? $ctx->header('cf-connecting-ip') ?? ''))[0]);
        $ip = $ip === '' ? null : $ip;
        $since = gmdate('Y-m-d H:i:s', time() - 900);
        if (DB::table('order_lookup_attempts')->where('token_hash', $h)->where('success', 0)->where('created_at', '>', $since)->count() >= 5
            || ($ip !== null && DB::table('order_lookup_attempts')->where('client_ip', $ip)->where('success', 0)->where('created_at', '>', $since)->count() >= 20)) {
            return self::obj(['error' => 'rate_limited']);
        }
        DB::table('order_lookup_attempts')->where('created_at', '<', gmdate('Y-m-d H:i:s', time() - 86400))->delete();
        $fail = function () use ($ctx, $h, $ip) {
            self::w($ctx)->insertRow('order_lookup_attempts', ['token_hash' => $h, 'client_ip' => $ip]);

            return self::obj(['error' => 'not_found']);
        };
        if (mb_strlen((string) $token) < 32) {
            return $fail();
        }
        $tok = DB::table('order_access_tokens')->where('token_hash', $h)->first();
        if (! $tok) {
            return $fail();
        }
        if (Funcs::olderThan($tok->expires_at, 0)) {
            return self::obj(['error' => 'expired']);
        }
        $o = DB::table('orders')->where('id', $tok->order_id)->where('is_deleted', 0)->first();
        $v = ($o && strlen(self::bdPhoneNorm($phone)) >= 10 && self::bdPhoneNorm($o->customer_phone) === self::bdPhoneNorm($phone)) ? self::customerOrderJson($o) : null;
        self::w($ctx)->insertRow('order_lookup_attempts', ['token_hash' => $h, 'client_ip' => $ip, 'success' => $v !== null ? 1 : 0]);
        if ($v === null) {
            return self::obj(['error' => 'not_found']);
        }

        return self::obj(['order' => $v]);
    }

    public static function getOrderForCustomer(Ctx $ctx, ?string $number, ?string $phone): ?object
    {
        if ($number === null || self::bt($number) === '' || strlen(self::bdPhoneNorm($phone)) < 10) {
            return null;
        }
        foreach (DB::table('orders')->where('is_deleted', 0)->where('order_number', self::bt($number))->get() as $o) {
            if (self::bdPhoneNorm($o->customer_phone) === self::bdPhoneNorm($phone)) {
                return self::customerOrderJson($o);
            }
        }

        return null;
    }

    public static function recordGatewayInvoice(Ctx $ctx, ?string $id, ?string $invoice): object
    {
        $o = DB::table('orders')->where('id', $id)->lockForUpdate()->first(['id', 'advance_payment_status', 'payment_transaction_id']);
        if (! $o || self::bt($invoice) === '') {
            return self::obj(['ok' => false]);
        }
        if ($o->advance_payment_status === 'paid') {
            return self::obj(['ok' => true, 'skipped' => 'already_paid']);
        }
        if ($o->payment_transaction_id === $invoice) {
            return self::obj(['ok' => true, 'unchanged' => true]);
        }
        self::updateOrder($ctx, $id, ['payment_transaction_id' => $invoice]);

        return self::obj(['ok' => true]);
    }

    public static function recordGatewayPaymentFailure(Ctx $ctx, ?string $id, ?string $invoice): object
    {
        $o = DB::table('orders')->where('id', $id)->lockForUpdate()->first(['id', 'advance_payment_status']);
        if (! $o) {
            return self::obj(['ok' => false, 'reason' => 'not_found']);
        }
        if ($o->advance_payment_status === 'paid') {
            return self::obj(['ok' => true, 'skipped' => 'already_paid']);
        }
        self::w($ctx)->updateWhere('payments', ['order_id' => $id, 'transaction_id' => $invoice, 'status' => 'pending'], ['status' => 'failed']);
        if ($o->advance_payment_status === 'failed') {
            return self::obj(['ok' => true, 'unchanged' => true]);
        }
        self::updateOrder($ctx, $id, ['advance_payment_status' => 'failed']);
        self::audit($ctx, $id, 'advance_payment', $o->advance_payment_status ?? 'none', 'failed', $invoice, 'uddoktapay');

        return self::obj(['ok' => true, 'changed' => true]);
    }

    // ------------------------------------------------------------------ labels / staff

    public static function getLabelDispatchEligibility(Ctx $ctx, ?array $ids): array
    {
        if ($ctx->uid === null || ! self::isStaff($ctx->uid)) {
            self::raise('Staff access required', '42501');
        }
        if (count($ids ?? []) > 1000) {
            self::raise('Maximum 1000 orders per eligibility request');
        }
        $out = [];
        $nn = fn ($v) => ($v === null || trim($v, ' ') === '') ? null : trim($v, ' ');
        foreach ($ids ? DB::table('orders')->whereIn('id', $ids)->get() : [] as $o) {
            $ref = $nn($o->consignment_id) ?? $nn($o->pathao_consignment_id) ?? $nn($o->tracking_code) ?? $nn($o->tracking_number);
            $ok = false;
            if ($ref !== null && ($nn($o->courier_name) !== null || $nn($o->courier_provider) !== null || $nn($o->pathao_consignment_id) !== null)) {
                $reshipAt = DB::table('order_audit_history')->where('order_id', $o->id)->where('source', 'reship')->max('created_at');
                $q1 = DB::table('pathao_shipments')->where('order_id', $o->id)->where('pathao_consignment_id', $ref)
                    ->whereRaw("NULLIF(TRIM(COALESCE(last_error,'')),'') IS NULL");
                $q2 = DB::table('order_audit_history')->where('order_id', $o->id)->where('field', 'status')->where('new_value', 'shipped')
                    ->whereIn('source', ['pathao_dispatch', 'courier_dispatch', 'dispatch'])->where('reason', 'Courier consignment '.$ref);
                if ($reshipAt !== null) {
                    $q1->where('created_at', '>=', $reshipAt);
                    $q2->where('created_at', '>=', $reshipAt);
                }
                $ok = $q1->exists() || $q2->exists();
            }
            $out[] = self::obj(['id' => $o->id, 'order_number' => $o->order_number, 'consignment_id' => $o->consignment_id, 'pathao_consignment_id' => $o->pathao_consignment_id,
                'tracking_code' => $o->tracking_code, 'tracking_number' => $o->tracking_number, 'courier_name' => $o->courier_name, 'courier_provider' => $o->courier_provider,
                'is_deleted' => $o->is_deleted === null ? null : (bool) $o->is_deleted, 'dispatch_verified' => $ok,
                'label_eligible' => $ok && ! (bool) ($o->is_deleted ?? false) && $nn($o->customer_name) !== null && $nn($o->customer_phone) !== null && $nn($o->customer_address) !== null]);
        }

        return $out;
    }

    public static function getShippingLabelOrders(Ctx $ctx, ?array $ids): ?array
    {
        $elig = self::getLabelDispatchEligibility($ctx, $ids);
        $distinct = count(array_unique($ids ?? []));
        if (count($ids ?? []) === 0 || count($elig) !== $distinct || array_filter($elig, fn ($e) => ! $e->label_eligible)) {
            self::raise('Label available after successful courier dispatch', '42501');
        }
        $rows = DB::table('orders')->whereIn('id', $ids)->get();

        return $rows->isEmpty() ? null : array_map(fn ($o) => self::rowJson('orders', (array) $o), $rows->all());
    }

    public static function listAssignableStaff(Ctx $ctx): array
    {
        if (! self::isStaff($ctx->uid)) {
            return [];
        }
        $ids = DB::table('user_roles')->whereIn('role', ['super_admin', 'admin', 'manager', 'staff', 'support'])->distinct()->pluck('user_id')->all();

        return array_map(fn ($u) => ['user_id' => $u, 'name' => Funcs::staffDisplayName($u)], $ids);
    }
}
