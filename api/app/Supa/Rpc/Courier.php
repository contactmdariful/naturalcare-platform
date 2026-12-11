<?php

namespace App\Supa\Rpc;

use App\Supa\Casts;
use App\Supa\Ctx;
use Illuminate\Support\Facades\DB;

/** Courier events/dispatch (service only) and courier/pathao settings readers. */
class Courier extends Base
{
    private static function jsonbKeys(array $o): array
    {
        $k = array_map('strval', array_keys($o));
        usort($k, fn ($a, $b) => strlen($a) <=> strlen($b) ?: strcmp($a, $b));

        return $k;
    }

    public static function applyCourierEvent(Ctx $ctx, ?string $id, ?string $cid, ?string $internal, ?string $raw, ?string $provider, ?string $source): object
    {
        $newst = ($internal === null || $internal === '') ? null : $internal;
        if ($ctx->uid !== null) {
            self::raise('service only');
        }
        $o = self::orderForUpdate($id);
        if (! $o) {
            return self::obj(['applied' => false, 'reason' => 'not_found']);
        }
        $old = $o['status'];
        $cur = (($o['consignment_id'] ?? '') !== '') ? $o['consignment_id'] : ((($o['pathao_consignment_id'] ?? '') !== '') ? $o['pathao_consignment_id'] : null);
        if (($cid ?? '') !== '') {
            $prev = json_decode((string) ($o['previous_consignments'] ?? '[]'), true);
            $inPrev = false;
            foreach (is_array($prev) ? $prev : [] as $e) {
                if (is_array($e) && ((isset($e['consignment_id']) && (string) $e['consignment_id'] === $cid) || (isset($e['pathao_consignment_id']) && (string) $e['pathao_consignment_id'] === $cid))) {
                    $inPrev = true;
                }
            }
            if (($cur !== null && $cur !== $cid && $inPrev) || ($cur === null && (int) $o['reship_count'] > 0)) {
                self::audit($ctx, $id, 'courier_event_ignored', $old, $newst, 'Old parcel '.$cid.': '.($raw ?? ''), $source);

                return self::obj(['applied' => false, 'reason' => 'stale_consignment', 'status' => $old]);
            }
        }
        self::updateOrder($ctx, $id, ['courier_provider' => $provider ?? $o['courier_provider'], 'courier_status' => $newst,
            'courier_status_raw' => $raw, 'courier_last_webhook_at' => self::now(), 'delivery_status' => $raw ?? $o['delivery_status']]);
        if ($newst === null || $newst === $old) {
            return self::obj(['applied' => false, 'reason' => 'no_change', 'status' => $old]);
        }
        $allowed = ($old === 'shipped' && in_array($newst, ['delivered', 'partial_delivered', 'returned', 'cancelled'], true))
            || ($old === 'cancelled' && $o['cancel_source'] === 'courier' && $newst === 'returned')
            || ($old === 'processing' && $newst === 'shipped' && $cur !== null);
        if (! $allowed) {
            self::audit($ctx, $id, 'courier_event_skipped', $old, $newst, $raw ?? '', $source);

            return self::obj(['applied' => false, 'reason' => 'transition_not_allowed', 'status' => $old]);
        }
        if (! in_array($newst, \App\Supa\Casts::ENUMS['order_status'], true)) {
            self::raise("invalid input value for enum order_status: \"$newst\"", '22P02');
        }
        self::setConfig($ctx, 'app.status_reason', 'Courier: '.($raw ?? ''));
        self::setConfig($ctx, 'app.change_source', $source);
        $o = self::orderForUpdate($id);
        $now = self::now();
        self::updateOrder($ctx, $id, [
            'status' => $newst,
            'cancel_source' => $newst === 'cancelled' ? 'courier' : $o['cancel_source'],
            'cancelled_at' => $newst === 'cancelled' ? ($o['cancelled_at'] ?? $now) : $o['cancelled_at'],
            'delivered_at' => $newst === 'delivered' ? ($o['delivered_at'] ?? $now) : $o['delivered_at'],
            'shipped_at' => $newst === 'shipped' ? ($o['shipped_at'] ?? $now) : $o['shipped_at'],
            'payment_status' => $newst === 'delivered' ? 'paid' : $o['payment_status'],
        ]);
        self::setConfig($ctx, 'app.status_reason', '');
        self::setConfig($ctx, 'app.change_source', '');

        return self::obj(['applied' => true, 'old_status' => $old, 'status' => $newst]);
    }

    public static function recordCourierDispatch(Ctx $ctx, ?string $id, ?string $cid, ?string $tracking, ?string $courierId, ?string $courierName, ?string $source): object
    {
        if ($ctx->uid !== null) {
            self::raise('service only');
        }
        $o = self::orderForUpdate($id);
        if (! $o) {
            return self::obj(['ok' => false, 'reason' => 'not_found']);
        }
        $old = $o['status'];
        self::setConfig($ctx, 'app.status_reason', 'Courier consignment '.($cid ?? ''));
        self::setConfig($ctx, 'app.change_source', $source);
        self::updateOrder($ctx, $id, ['consignment_id' => $cid, 'tracking_code' => $tracking ?? $o['tracking_code'],
            'courier_id' => $courierId ?? $o['courier_id'], 'courier_name' => $courierName ?? $o['courier_name'],
            'status' => $old === 'processing' ? 'shipped' : $o['status'], 'shipped_at' => $old === 'processing' ? self::now() : $o['shipped_at']]);
        self::setConfig($ctx, 'app.status_reason', '');
        self::setConfig($ctx, 'app.change_source', '');
        if ($old !== 'processing') {
            self::audit($ctx, $id, 'dispatch_status_skipped', $old, 'shipped', 'Consignment saved; order was not in Processing', $source);
        }

        return self::obj(['ok' => true, 'old_status' => $old, 'status' => $old === 'processing' ? 'shipped' : $old]);
    }

    public static function getCourierProviderSafe(Ctx $ctx, ?string $provider): ?object
    {
        if (! self::isStaff($ctx->uid)) {
            self::raise('not authorized');
        }
        $p = DB::table('courier_provider_settings')->where('provider', $provider)->first();
        if (! $p) {
            return null;
        }
        $cred = json_decode((string) ($p->credentials ?? '{}'), true);
        $cred = is_array($cred) ? $cred : [];
        $keys = array_values(array_filter(self::jsonbKeys($cred), fn ($k) => ($cred[$k] ?? null) !== null && self::jtext($cred, $k) !== ''));

        return self::obj(['id' => $p->id, 'provider' => $p->provider, 'enabled' => (bool) ($p->enabled ?? false), 'mode' => $p->mode, 'base_url' => $p->base_url,
            'settings' => json_decode((string) ($p->settings ?? '{}')) ?? new \stdClass, 'status' => $p->status,
            'updated_at' => $p->updated_at === null ? null : Casts::timestamptz($p->updated_at),
            'has_credentials' => $cred !== [], 'credential_keys' => $keys]);
    }

    public static function getCourierSettingsSafe(Ctx $ctx): ?object
    {
        if (! self::isStaff($ctx->uid)) {
            self::raise('not authorized');
        }
        $c = DB::table('courier_settings')->orderByRaw('created_at IS NULL, created_at')->first();

        return $c ? Orders::rowJson('courier_settings', (array) $c) : null;
    }

    public static function getPathaoSettingsSafe(Ctx $ctx): ?object
    {
        if (! self::isStaff($ctx->uid)) {
            self::raise('not authorized');
        }
        $s = DB::table('pathao_settings')->orderByRaw('created_at IS NULL, created_at')->first();
        if (! $s) {
            return null;
        }
        $storeKey = (($s->manual_store_id ?? '') !== '') ? $s->manual_store_id : $s->store_id;
        $store = DB::table('pathao_stores')->whereRaw('CAST(store_id AS CHAR) = ?', [(string) $storeKey])->first(['store_name', 'store_address']);
        $ts = fn ($v) => $v === null ? null : Casts::timestamptz($v);

        return self::obj(['id' => $s->id, 'enabled' => (bool) ($s->enabled ?? false), 'mode' => $s->mode ?? 'sandbox',
            'client_id' => $s->client_id, 'has_client_secret' => ($s->client_secret ?? '') !== '',
            'username' => $s->username, 'has_password' => ($s->password ?? '') !== '',
            'store_id' => $s->store_id, 'manual_store_id' => $s->manual_store_id,
            'selected_store_name' => $store->store_name ?? null, 'selected_store_address' => $store->store_address ?? null,
            'has_webhook_secret' => ($s->webhook_secret ?? '') !== '',
            'sender_name' => $s->sender_name, 'sender_phone' => $s->sender_phone, 'pickup_address' => $s->pickup_address,
            'default_item_weight' => $s->default_item_weight === null ? 0.5 : N::json(N::col($s->default_item_weight, 'pathao_settings', 'default_item_weight')),
            'default_item_type' => $s->default_item_type === null ? 2 : (int) $s->default_item_type,
            'default_delivery_type' => $s->default_delivery_type === null ? 48 : (int) $s->default_delivery_type,
            'default_special_instruction' => $s->default_special_instruction,
            'token_expires_at' => $ts($s->token_expires_at), 'has_access_token' => ($s->access_token ?? '') !== '',
            'updated_at' => $ts($s->updated_at)]);
    }

    public static function mergeCourierProviderCredentials(Ctx $ctx, ?string $provider, mixed $credentials, mixed $patch): void
    {
        if ($ctx->uid !== null && ! self::isAdmin($ctx->uid)) {
            self::raise('not authorized');
        }
        $incoming = $credentials ?? $patch ?? [];
        $existing = DB::table('courier_provider_settings')->where('provider', $provider)->lockForUpdate()->first();
        if (! $existing) {
            self::w($ctx)->insertRow('courier_provider_settings', ['provider' => $provider, 'credentials' => self::jenc($incoming)]);

            return;
        }
        // jsonb || jsonb: object merge (right wins); otherwise array concat semantics
        $old = json_decode((string) ($existing->credentials ?? '{}'), true);
        $merged = (is_array($old) && is_array($incoming) && ! array_is_list($old ?: ['x' => 1]) && ! array_is_list($incoming ?: ['x' => 1]))
            ? array_replace($old, $incoming)
            : array_merge(is_array($old) ? (array_is_list($old) ? $old : [$old]) : [$old], is_array($incoming) && array_is_list($incoming) ? $incoming : [$incoming]);
        self::w($ctx)->updateWhere('courier_provider_settings', ['provider' => $provider], ['credentials' => self::jenc($merged), 'updated_at' => self::now()]);
    }
}
