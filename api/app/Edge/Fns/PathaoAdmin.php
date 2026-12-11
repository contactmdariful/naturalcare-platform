<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\Bg;
use App\Edge\EdgeFn;
use App\Edge\Lib\PathaoAddress;
use App\Edge\Lib\PathaoStatus;
use App\Edge\Net;
use App\Edge\NetRes;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of pathao-admin: settings/test connection, location + store sync, price calc, status refresh, create delivery. */
class PathaoAdmin extends EdgeFn
{
    private const SANDBOX = 'https://courier-api-sandbox.pathao.com';

    private const PRODUCTION = 'https://api-hermes.pathao.com';

    private const SANDBOX_CREDS = ['client_id' => '7N1aMJQbWm', 'client_secret' => 'wRcaibZkUdSNz2EI3bf4bV7Wxol65rGrwzYWBLUS', 'username' => 'test@pathao.com', 'password' => 'lovePathao'];

    private const STAFF_SHIPPING = ['create_delivery', 'calculate_price', 'refresh_order_status'];

    private const ADMIN_ROLES = ['super_admin', 'admin'];

    private const STAFF_ROLES = ['super_admin', 'admin', 'manager', 'staff', 'support', 'technical'];

    private const MUTATING = ['create_delivery', 'calculate_price', 'refresh_order_status', 'sync_stores', 'sync_cities', 'sync_zones', 'sync_zones_all', 'sync_areas', 'sync_areas_all'];

    private Sb $admin;

    private static function base(string $mode): string
    {
        return $mode === 'production' ? self::PRODUCTION : self::SANDBOX;
    }

    private static function normPhone(string $p): string
    {
        $c = (string) preg_replace('/[^0-9]/', '', $p);
        if (str_starts_with($c, '880') && strlen($c) === 13) {
            return '0'.substr($c, 3);
        }
        if (str_starts_with($c, '88') && strlen($c) === 13) {
            return '0'.substr($c, 2);
        }

        return $c;
    }

    private static function trimmed(array $s, string $k): string
    {
        return trim((string) ($s[$k] ?? ''));
    }

    private static function clientHash(array $s): string
    {
        $cid = self::trimmed($s, 'client_id');

        return $cid === '' ? '' : hash('sha256', "{$s['mode']}:{$cid}");
    }

    private static function extractMessage(string $raw): string
    {
        $j = json_decode($raw, true);
        if (is_array($j)) {
            $m = $j['message'] ?? null;
            $m = U::t($m) ? $m : ($j['error'] ?? null);

            return trim(U::t($m) ? (is_scalar($m) ? (string) $m : json_encode($m)) : $raw);
        }

        return trim($raw);
    }

    private static function authError(array $s, int $status, string $raw): string
    {
        if ($status >= 500 || preg_match('/<html/i', $raw)) {
            $server = $s['mode'] === 'production' ? 'Pathao live server' : 'Pathao sandbox (test) server';

            return "{$server} is not responding right now (HTTP {$status}".($status === 522 ? ' – connection timed out' : '').'). This is a problem on Pathao\'s side, not with your credentials. '
                .($s['mode'] === 'sandbox'
                    ? 'Pathao\'s sandbox is often offline. If you have live merchant credentials, switch Mode to Production, enter them, save and test again. Otherwise try again later.'
                    : 'Please wait a few minutes and try again.');
        }
        $base = "Pathao auth failed (HTTP {$status}): ".mb_substr(self::extractMessage($raw), 0, 300);
        $cur = ['Client ID' => ['client_id', 'client_id'], 'Client Secret' => ['client_secret', 'client_secret'], 'Username' => ['username', 'username'], 'Password' => ['password', 'password']];
        if ($s['mode'] === 'sandbox') {
            $mis = [];
            foreach ($cur as $label => [$k, $ck]) {
                if (self::trimmed($s, $k) !== self::SANDBOX_CREDS[$ck]) {
                    $mis[] = $label;
                }
            }
            $mis = implode(', ', $mis);

            return $mis !== ''
                ? "{$base}. Sandbox mode is selected, but the saved {$mis} does not match Pathao's official sandbox test credentials. Use the Sandbox Test Credentials button, save, then test again."
                : "{$base}. Sandbox mode is selected and the standard sandbox values are saved, so re-save them to remove hidden spaces or confirm Pathao sandbox is available.";
        }

        return self::hasSandboxValue($s)
            ? "{$base}. Production mode is selected, but one or more sandbox test credentials are saved. Production requires live Pathao Merchant API credentials issued for this merchant account."
            : "{$base}. Production requires live Pathao Merchant API credentials issued for this merchant account; sandbox/test credentials will always fail here.";
    }

    private static function hasSandboxValue(array $s): bool
    {
        foreach (['client_id', 'client_secret', 'username', 'password'] as $k) {
            if (self::trimmed($s, $k) === self::SANDBOX_CREDS[$k]) {
                return true;
            }
        }

        return false;
    }

    private static function assertNotSandboxInProduction(array $s): void
    {
        if ($s['mode'] === 'production' && self::hasSandboxValue($s)) {
            throw new \RuntimeException('Sandbox credential Production mode-এ কাজ করবে না। Pathao Merchant Panel থেকে Live Production Client ID, Client Secret, Email, Password ব্যবহার করুন।');
        }
    }

    private function loadSettings(): array
    {
        $r = $this->admin->from('pathao_settings')->select('*')->order('created_at', ['ascending' => true])->limit(1)->maybeSingle();
        if ($r->error) {
            throw new \RuntimeException('Failed to load Pathao settings: '.($r->error['message'] ?? ''));
        }
        if (! $r->data) {
            throw new \RuntimeException('Pathao settings not initialised');
        }

        return $r->data;
    }

    /** @return array{access:string,refresh:string,expiresAt:float} expiresAt in ms */
    private static function tokenFrom(NetRes $res, string $fallbackRefresh): array
    {
        $d = $res->json() ?: [];
        $exp = U::num($d['expires_in'] ?? null);
        $expiresIn = $exp ? $exp : 432000;

        return ['access' => (string) ($d['access_token'] ?? ''), 'refresh' => (string) (($d['refresh_token'] ?? null) ?: $fallbackRefresh), 'expiresAt' => U::nowMs() + ($expiresIn - 60) * 1000];
    }

    private function issueToken(array $s): array
    {
        $cid = self::trimmed($s, 'client_id');
        $sec = self::trimmed($s, 'client_secret');
        $usr = self::trimmed($s, 'username');
        $pwd = self::trimmed($s, 'password');
        if ($cid === '' || $sec === '' || $usr === '' || $pwd === '') {
            throw new \RuntimeException('Pathao credentials incomplete (client_id, client_secret, username, password required)');
        }
        $res = Net::fetch(self::base($s['mode']).'/aladdin/api/v1/issue-token', ['method' => 'POST', 'headers' => ['Content-Type' => 'application/json'],
            'json' => ['client_id' => $cid, 'client_secret' => $sec, 'username' => $usr, 'password' => $pwd, 'grant_type' => 'password']]);
        if (! $res->ok()) {
            throw new \RuntimeException(self::authError($s, $res->status, mb_substr($res->text, 0, 500)));
        }

        return self::tokenFrom($res, '');
    }

    private function refreshToken(array $s, string $refresh): array
    {
        $res = Net::fetch(self::base($s['mode']).'/aladdin/api/v1/issue-token', ['method' => 'POST', 'headers' => ['Content-Type' => 'application/json'],
            'json' => ['client_id' => self::trimmed($s, 'client_id'), 'client_secret' => self::trimmed($s, 'client_secret'), 'refresh_token' => $refresh, 'grant_type' => 'refresh_token']]);
        if (! $res->ok()) {
            return $this->issueToken($s);
        }

        return self::tokenFrom($res, $refresh);
    }

    private function saveToken(string $mode, array $t): void
    {
        $this->admin->from('pathao_tokens')->upsert([['mode' => $mode, 'access_token' => $t['access'], 'refresh_token' => $t['refresh'], 'expires_at' => U::iso($t['expiresAt']), 'updated_at' => U::iso()]], ['onConflict' => 'mode'])->get();
    }

    private function accessToken(array $s): string
    {
        $c = $this->admin->from('pathao_tokens')->select('access_token, refresh_token, expires_at')->eq('mode', $s['mode'])->maybeSingle()->data ?? null;
        $exp = ! empty($c['expires_at']) ? (strtotime((string) $c['expires_at']) ?: 0) * 1000 : 0;
        if (! empty($c['access_token']) && $exp > U::nowMs() + 60000) {
            return $c['access_token'];
        }
        if (! empty($c['refresh_token'])) {
            try {
                $t = $this->refreshToken($s, $c['refresh_token']);
            } catch (\Throwable) {
                $t = $this->issueToken($s);
            }
        } else {
            $t = $this->issueToken($s);
        }
        $this->saveToken($s['mode'], $t);

        return $t['access'];
    }

    private function pathao(array $s, string $path, string $method = 'GET', mixed $json = null): NetRes
    {
        $go = function (string $token) use ($s, $path, $method, $json) {
            $o = ['method' => $method, 'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'Authorization' => "Bearer {$token}"]];
            if ($json !== null) {
                $o['json'] = $json;
            }

            return Net::fetch(self::base($s['mode']).$path, $o);
        };
        $res = $go($this->accessToken($s));
        if ($res->status !== 401) {
            return $res;
        }
        $this->admin->from('pathao_tokens')->delete()->eq('mode', $s['mode'])->get();

        return $go($this->accessToken($s));
    }

    private function logCall(string $action, NetRes $res, array $payload, array $body, ?string $error): void
    {
        unset($payload['recipient_name'], $payload['recipient_phone']);
        $addr = $payload['recipient_address'] ?? '';
        unset($payload['recipient_address']);
        $d = is_array($body['data'] ?? null) ? $body['data'] : [];
        try {
            $this->admin->from('courier_api_logs')->insert([[
                'provider' => 'pathao', 'action' => $action, 'status_code' => $res->status, 'success' => $res->ok() && ! $error,
                'error_message' => $error ? mb_substr($error, 0, 500) : null,
                'request_payload' => $payload + ['recipient_address_chars' => mb_strlen((string) $addr), 'request_id' => $res->header('x-request-id') ?: ($res->header('cf-ray') ?: null)],
                'response_payload' => ['message' => $body['message'] ?? null, 'errors' => $body['errors'] ?? null, 'consignment_id' => $d['consignment_id'] ?? null, 'order_status' => $d['order_status'] ?? null],
            ]])->get();
        } catch (\Throwable) {
        }
    }

    // ---------------- actions ----------------

    private function diagnostics(): array
    {
        $s = $this->loadSettings();
        $tok = $this->admin->from('pathao_tokens')->select('expires_at, updated_at')->eq('mode', $s['mode'])->maybeSingle()->data ?? null;
        $city = $this->admin->from('pathao_cities')->select('synced_at')->order('synced_at', ['ascending' => false])->limit(1)->maybeSingle()->data ?? null;
        $ok = $this->admin->from('courier_api_logs')->select('created_at, status_code')->eq('provider', 'pathao')->eq('success', true)->order('created_at', ['ascending' => false])->limit(1)->maybeSingle()->data ?? null;
        $err = $this->admin->from('courier_api_logs')->select('created_at, status_code, error_message, response_payload, request_payload')->eq('provider', 'pathao')->eq('success', false)->order('created_at', ['ascending' => false])->limit(1)->maybeSingle()->data ?? null;
        $exp = $tok['expires_at'] ?? null;
        try {
            $this->accessToken($s);
            $auth = ['ok' => true, 'message' => 'Signed in to Pathao'];
        } catch (\Throwable $e) {
            $auth = ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 300)];
        }

        return ['success' => true, 'mode' => $s['mode'], 'enabled' => $s['enabled'], 'auth' => $auth, 'token_expires_at' => $exp,
            'token_valid' => ! empty($exp) && (strtotime((string) $exp) ?: 0) * 1000 > U::nowMs(),
            'store' => ['configured' => U::t($s['store_id'] ?? null) || U::t($s['manual_store_id'] ?? null), 'source' => U::t($s['store_id'] ?? null) ? 'synced' : (U::t($s['manual_store_id'] ?? null) ? 'manual' : null)],
            'last_location_sync' => $city['synced_at'] ?? null, 'last_success' => $ok, 'last_error' => $err,
            'address_mode' => 'automatic (recipient_city/zone/area not sent)'];
    }

    private function testConnection(): array
    {
        $s = $this->loadSettings();
        self::assertNotSandboxInProduction($s);
        $t = $this->issueToken($s);
        $this->saveToken($s['mode'], $t);

        return ['success' => true, 'mode' => $s['mode'], 'base_url' => self::base($s['mode']), 'expires_at' => U::iso($t['expiresAt'])];
    }

    /** list from {data:{data:[..]}} or {data:[..]} */
    private static function listOf(NetRes $res): array
    {
        $j = $res->json();
        $a = $j['data']['data'] ?? null;
        if (! U::t($a)) {
            $a = $j['data'] ?? null;
        }

        return is_array($a) ? array_values($a) : [];
    }

    private function syncCities(): array
    {
        $s = $this->loadSettings();
        $res = $this->pathao($s, '/aladdin/api/v1/city-list');
        if (! $res->ok()) {
            throw new \RuntimeException("city-list failed (HTTP {$res->status}): {$res->text}");
        }
        $up = 0;
        $failed = 0;
        $first = '';
        foreach (self::listOf($res) as $c) {
            // city_id (NOT NULL primary key in this schema) mirrors pathao_city_id
            $e = $this->admin->from('pathao_cities')->upsert([['city_id' => $c['city_id'] ?? null, 'pathao_city_id' => $c['city_id'] ?? null, 'city_name' => $c['city_name'] ?? null, 'is_active' => true, 'raw_data' => $c, 'synced_at' => U::iso()]], ['onConflict' => 'pathao_city_id'])->get()->error;
            if (! $e) {
                $up++;
            } else {
                $failed++;
                $first = $first ?: ($e['message'] ?? '');
            }
        }
        if ($failed && ! $up) {
            throw new \RuntimeException("Pathao location save failed: {$first}");
        }

        return ['success' => true, 'failed' => $failed, 'count' => $up];
    }

    private function syncZones(int $cityId): array
    {
        $s = $this->loadSettings();
        $res = $this->pathao($s, "/aladdin/api/v1/cities/{$cityId}/zone-list");
        if (! $res->ok()) {
            throw new \RuntimeException("zone-list failed (HTTP {$res->status}): {$res->text}");
        }
        $up = 0;
        $failed = 0;
        $first = '';
        foreach (self::listOf($res) as $z) {
            $e = $this->admin->from('pathao_zones')->upsert([['zone_id' => $z['zone_id'] ?? null, 'city_id' => $cityId, 'pathao_zone_id' => $z['zone_id'] ?? null, 'pathao_city_id' => $cityId, 'zone_name' => $z['zone_name'] ?? null, 'is_active' => true, 'raw_data' => $z, 'synced_at' => U::iso()]], ['onConflict' => 'pathao_zone_id'])->get()->error;
            if (! $e) {
                $up++;
            } else {
                $failed++;
                $first = $first ?: ($e['message'] ?? '');
            }
        }
        if ($failed && ! $up) {
            throw new \RuntimeException("Pathao location save failed: {$first}");
        }

        return ['success' => true, 'failed' => $failed, 'count' => $up, 'city_id' => $cityId];
    }

    private function syncZonesAll(): array
    {
        $total = 0;
        foreach ($this->admin->from('pathao_cities')->select('pathao_city_id')->eq('is_active', true)->get()->data ?? [] as $c) {
            try {
                $total += $this->syncZones((int) $c['pathao_city_id'])['count'];
                usleep(200000);
            } catch (\Throwable) {
            }
        }

        return ['success' => true, 'count' => $total];
    }

    private function syncAreas(int $zoneId): array
    {
        $s = $this->loadSettings();
        $res = $this->pathao($s, "/aladdin/api/v1/zones/{$zoneId}/area-list");
        if (! $res->ok()) {
            throw new \RuntimeException("area-list failed (HTTP {$res->status}): {$res->text}");
        }
        $up = 0;
        $failed = 0;
        $first = '';
        foreach (self::listOf($res) as $a) {
            $id = (int) ($a['area_id'] ?? 0);
            if (! $id) {
                continue;
            }
            $e = $this->admin->from('pathao_areas')->upsert([['area_id' => $id, 'zone_id' => $zoneId, 'pathao_area_id' => $id, 'pathao_zone_id' => $zoneId, 'area_name' => (string) (($a['area_name'] ?? null) ?: "Area {$id}"),
                'home_delivery_available' => ! array_key_exists('home_delivery_available', $a) || U::t($a['home_delivery_available']),
                'pickup_available' => ! array_key_exists('pickup_available', $a) || U::t($a['pickup_available']), 'raw_data' => $a, 'synced_at' => U::iso()]], ['onConflict' => 'pathao_area_id'])->get()->error;
            if (! $e) {
                $up++;
            } else {
                $failed++;
                $first = $first ?: ($e['message'] ?? '');
            }
        }
        if ($failed && ! $up) {
            throw new \RuntimeException("Pathao location save failed: {$first}");
        }

        return ['success' => true, 'failed' => $failed, 'count' => $up, 'zone_id' => $zoneId];
    }

    private function syncAreasAll(): array
    {
        $total = 0;
        foreach ($this->admin->from('pathao_zones')->select('pathao_zone_id')->eq('is_active', true)->get()->data ?? [] as $z) {
            try {
                $total += $this->syncAreas((int) $z['pathao_zone_id'])['count'];
                usleep(150000);
            } catch (\Throwable) {
            }
        }

        return ['success' => true, 'count' => $total];
    }

    private function syncStores(): array
    {
        $s = $this->loadSettings();
        $hash = self::clientHash($s);
        $res = $this->pathao($s, '/aladdin/api/v1/stores');
        if (! $res->ok()) {
            throw new \RuntimeException("stores failed (HTTP {$res->status}): {$res->text}");
        }
        $up = 0;
        foreach (self::listOf($res) as $st) {
            $sid = (int) U::s($st['store_id'] ?? null, $st['id'] ?? null);
            if (! $sid) {
                continue;
            }
            $cid = self::trimmed($s, 'client_id');
            $e = $this->admin->from('pathao_stores')->upsert([[
                'mode' => $s['mode'], 'store_id' => $sid, 'store_name' => (string) (($st['store_name'] ?? null) ?? ($st['name'] ?? "Store {$sid}")),
                'store_address' => ! empty($st['store_address']) ? (string) $st['store_address'] : null,
                'is_active' => ! array_key_exists('is_active', $st) || U::t($st['is_active']),
                'city_id' => ! empty($st['city_id']) ? (int) $st['city_id'] : null, 'zone_id' => ! empty($st['zone_id']) ? (int) $st['zone_id'] : null, 'hub_id' => ! empty($st['hub_id']) ? (int) $st['hub_id'] : null,
                'is_default_store' => U::t($st['is_default_store'] ?? null), 'is_default_return_store' => U::t($st['is_default_return_store'] ?? null),
                'raw_data' => $st, 'synced_at' => U::iso(), 'client_id' => $cid !== '' ? $cid : null, 'client_id_hash' => $hash !== '' ? $hash : null,
            ]], ['onConflict' => 'mode,store_id'])->get()->error;
            if (! $e) {
                $up++;
            }
        }
        $own = $this->admin->from('pathao_stores')->select('store_id, store_name, store_address, is_active')->eq('mode', $s['mode'])->eq('client_id_hash', $hash)->eq('is_active', true)->get()->data ?? [];
        $auto = null;
        if (count($own) === 1) {
            $auto = $own[0];
            $this->admin->from('pathao_settings')->update(['store_id' => (string) $own[0]['store_id'], 'updated_at' => U::iso()])->eq('id', $s['id'])->get();
        }

        return ['success' => true, 'count' => $up, 'stores' => $own, 'auto_selected_store' => $auto];
    }

    private function autoSetup(): array
    {
        $s = $this->loadSettings();
        self::assertNotSandboxInProduction($s);
        $t = $this->issueToken($s);
        $this->saveToken($s['mode'], $t);
        $this->admin->from('pathao_settings')->update(['access_token' => $t['access'], 'refresh_token' => $t['refresh'], 'token_expires_at' => U::iso($t['expiresAt']), 'updated_at' => U::iso()])->eq('id', $s['id'])->get();
        $sync = $this->syncStores();
        $stores = $sync['stores'] ?? [];
        $base = ['mode' => $s['mode'], 'token_expires_at' => U::iso($t['expiresAt'])];
        if ($sync['auto_selected_store']) {
            return ['status' => 'ready'] + $base + ['store' => $sync['auto_selected_store'], 'stores' => $stores];
        }

        return ['status' => $stores ? 'choose_store' : 'no_stores'] + $base + ['stores' => $stores];
    }

    private function resetAccount(): array
    {
        $s = $this->loadSettings();
        $hash = self::clientHash($s);
        $this->admin->from('pathao_settings')->update(['client_id' => null, 'client_secret' => null, 'username' => null, 'password' => null, 'store_id' => null, 'manual_store_id' => null,
            'access_token' => null, 'refresh_token' => null, 'token_expires_at' => null, 'updated_at' => U::iso()])->eq('id', $s['id'])->get();
        $this->admin->from('pathao_tokens')->delete()->eq('mode', $s['mode'])->get();
        if ($hash !== '') {
            $this->admin->from('pathao_stores')->delete()->eq('mode', $s['mode'])->eq('client_id_hash', $hash)->get();
        }
        $this->admin->from('pathao_stores')->delete()->eq('mode', $s['mode'])->is('client_id_hash', null)->get();

        return ['success' => true];
    }

    private function calculatePrice(array $a): array
    {
        if (! U::t($a['recipient_city'] ?? null) || ! U::t($a['recipient_zone'] ?? null)) {
            throw new \RuntimeException('recipient_city and recipient_zone are required');
        }
        $s = $this->loadSettings();
        $storeId = (int) (($a['store_id'] ?? null) ?? $s['store_id']);
        if (! $storeId) {
            throw new \RuntimeException('Pathao Store ID is not configured');
        }
        $payload = ['store_id' => $storeId, 'item_type' => ($a['item_type'] ?? null) ?? (($s['default_item_type'] ?? null) ?: 2), 'delivery_type' => ($a['delivery_type'] ?? null) ?? (($s['default_delivery_type'] ?? null) ?: 48),
            'item_weight' => max(0.5, (float) (($a['item_weight'] ?? null) ?? ($s['default_item_weight'] ?? 0.5))), 'recipient_city' => $a['recipient_city'], 'recipient_zone' => $a['recipient_zone']];
        $res = $this->pathao($s, '/aladdin/api/v1/merchant/price-plan', 'POST', $payload);
        if (! $res->ok()) {
            throw new \RuntimeException("Price calc failed (HTTP {$res->status}): ".mb_substr($res->text, 0, 300));
        }
        $body = $res->json() ?: [];
        $d = U::t($body['data'] ?? null) ? $body['data'] : $body;

        return ['success' => true, 'data' => $d];
    }

    private function refreshOrderStatus(string $orderId): array
    {
        if ($orderId === '') {
            throw new \RuntimeException('order_id is required');
        }
        $ship = $this->admin->from('pathao_shipments')->select('pathao_consignment_id, order_id')->eq('order_id', $orderId)->maybeSingle()->data ?? null;
        $cid = $ship['pathao_consignment_id'] ?? null;
        if (! $cid) {
            throw new \RuntimeException('No Pathao consignment found for this order');
        }
        $s = $this->loadSettings();
        $res = $this->pathao($s, "/aladdin/api/v1/orders/{$cid}/info");
        if (! $res->ok()) {
            throw new \RuntimeException("Status refresh failed (HTTP {$res->status}): ".mb_substr($res->text, 0, 300));
        }
        $body = $res->json() ?: [];
        $d = is_array($body['data'] ?? null) ? $body['data'] : [];
        $orderStatus = U::s($d['order_status'] ?? null, $d['status'] ?? null);
        $slug = ! empty($d['order_status_slug']) ? (string) $d['order_status_slug'] : null;
        $invoice = ! empty($d['invoice_id']) ? (string) $d['invoice_id'] : null;

        $this->admin->from('pathao_shipments')->update(['pathao_status' => $orderStatus, 'delivery_status' => $orderStatus, 'raw_response' => $body, 'updated_at' => U::iso()])->eq('order_id', $orderId)->get();
        $normalized = PathaoStatus::normalize($orderStatus);
        $ord = $this->admin->from('orders')->select('status, payment_status, delivered_at, cancelled_at, consignment_id')->eq('id', $orderId)->maybeSingle()->data ?? null;
        $set = $this->admin->from('pathao_settings')->select('webhook_auto_update, webhook_respect_lock')->limit(1)->maybeSingle()->data ?? null;
        if ($ord) {
            $internal = PathaoStatus::toInternal($normalized, $ord['status']);
            $auto = ($set['webhook_auto_update'] ?? null) !== false && ($set['webhook_auto_update'] ?? null) !== 0;
            PathaoStatus::apply($this->admin, ['orderId' => $orderId, 'consignmentId' => $ord['consignment_id'] ?? null, 'internalStatus' => $auto ? $internal : null,
                'rawStatus' => $orderStatus, 'provider' => 'pathao', 'source' => 'pathao_refresh']);
            $this->admin->from('orders')->update(['courier_synced_at' => U::iso()])->eq('id', $orderId)->get();
        }

        return ['success' => true, 'order_status' => $orderStatus, 'normalized_status' => $normalized, 'order_status_slug' => $slug, 'invoice_id' => $invoice];
    }

    private function createDelivery(array $a): array
    {
        if (! U::t($a['order_id'] ?? null)) {
            throw new \RuntimeException('order_id is required');
        }
        $s = $this->loadSettings();
        if (! U::t($s['enabled'] ?? null)) {
            throw new \RuntimeException('Pathao integration is disabled');
        }
        $synced = self::trimmed($s, 'store_id');
        $manual = self::trimmed($s, 'manual_store_id');
        $storeId = $synced !== '' ? $synced : $manual;
        $source = $synced !== '' ? 'synced' : ($manual !== '' ? 'manual' : null);
        if ($storeId === '') {
            throw new \RuntimeException('STORE_NOT_SELECTED: Pathao store selected নেই। Courier Settings → Pathao থেকে Store select করুন অথবা Manual Store ID দিন।');
        }
        if ($source === 'synced') {
            $hash = self::clientHash($s);
            if ($hash !== '') {
                $own = $this->admin->from('pathao_stores')->select('store_id')->eq('mode', $s['mode'])->eq('store_id', (int) $storeId)->or("client_id_hash.eq.{$hash},client_id_hash.is.null")->maybeSingle()->data ?? null;
                if (! $own) {
                    throw new \RuntimeException('STORE_NOT_FOR_ACCOUNT: Selected Pathao store এই account-এর নয়। অনুগ্রহ করে Courier Settings থেকে Test & Auto Setup করুন।');
                }
            }
        }
        $ref = (string) $a['order_id'];
        $isUuid = (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $ref);
        $q = $this->admin->from('orders')->select('id, order_number, status, reship_count, consignment_id, customer_name, customer_phone, customer_address, shipping_district, shipping_area, shipping_thana, shipping_city_id, shipping_zone_id, total, advance_payment_amount, advance_payment_status, payment_method, notes');
        $r = $q->eq($isUuid ? 'id' : 'order_number', $ref)->maybeSingle();
        if ($r->error) {
            throw new \RuntimeException('Order lookup failed: '.($r->error['message'] ?? ''));
        }
        if (! $r->data) {
            throw new \RuntimeException("Order not found for \"{$ref}\" (looked up by ".($isUuid ? 'id' : 'order_number').')');
        }
        $o = $r->data;
        $oid = (string) $o['id'];
        $existing = $this->admin->from('pathao_shipments')->select('id, pathao_consignment_id')->eq('order_id', $oid)->maybeSingle()->data ?? null;
        if ((string) $o['status'] !== 'processing') {
            throw new \RuntimeException('Move the order to Processing before creating a courier shipment');
        }
        $isReship = (float) ($o['reship_count'] ?? 0) > 0 && ! U::t($o['consignment_id'] ?? null);
        if (! empty($existing['pathao_consignment_id']) && ! $isReship) {
            throw new \RuntimeException('This order already has a Pathao shipment');
        }
        $phone = self::normPhone((string) ($o['customer_phone'] ?? ''));
        if (! preg_match('/^01[3-9]\d{8}$/', $phone)) {
            throw new \RuntimeException('Invalid recipient phone');
        }
        $address = (string) ($o['customer_address'] ?? '');
        if (mb_strlen(trim($address)) < 10) {
            throw new \RuntimeException('Address too short (min 10 characters)');
        }
        $cod = $this->admin->rpc('order_cod_amount', ['_order_id' => $oid]);
        if ($cod->error) {
            throw new \RuntimeException('COD calculation failed: '.($cod->error['message'] ?? ''));
        }
        $codAmount = (float) ($cod->data ?? 0);
        $thana = U::t($o['shipping_thana'] ?? null) ? (string) $o['shipping_thana'] : (U::t($o['shipping_area'] ?? null) ? (string) $o['shipping_area'] : null);
        $auto = PathaoAddress::build($address, $thana, U::t($o['shipping_district'] ?? null) ? (string) $o['shipping_district'] : null);
        if (! $auto['ok']) {
            throw new \RuntimeException($auto['message']);
        }
        $qty = (int) floor((float) (($a['item_quantity'] ?? null) ?: 1));
        if (! ($qty >= 1 && $qty <= 100)) {
            throw new \RuntimeException('INVALID_PARCEL: Parcel quantity must be between 1 and 100');
        }
        $w = (float) (($a['item_weight'] ?? null) ?: (($s['default_item_weight'] ?? null) ?: 0.5));
        if (! ($w >= 0.5 && $w <= 10)) {
            throw new \RuntimeException('INVALID_PARCEL: Weight must be between 0.5 and 10 kg');
        }
        if (! ($codAmount >= 0)) {
            throw new \RuntimeException('INVALID_COD: COD amount is invalid');
        }
        if (trim((string) ($o['customer_name'] ?? '')) === '') {
            throw new \RuntimeException('Recipient name is missing');
        }
        $note = '';
        if (! empty($o['notes'])) {
            $raw = (string) $o['notes'];
            $j = json_decode($raw, true);
            $note = (is_array($j)) ? '' : trim($raw);
        }
        $payload = [
            'store_id' => is_numeric($storeId) && (int) $storeId ? (int) $storeId : $storeId,
            'merchant_order_id' => (string) (($o['order_number'] ?? null) ?: $o['id']),
            'recipient_name' => mb_substr(trim((string) $o['customer_name']), 0, 100),
            'recipient_phone' => $phone,
            'recipient_address' => $auto['recipient_address'],
            'delivery_type' => ($s['default_delivery_type'] ?? null) ?: 48,
            'item_type' => ($s['default_item_type'] ?? null) ?: 2,
            'special_instruction' => mb_substr((string) (($a['special_instruction'] ?? null) ?: ($note ?: (($s['default_special_instruction'] ?? null) ?: ''))), 0, 500),
            'item_quantity' => $qty,
            'item_weight' => $w,
            'amount_to_collect' => (int) round($codAmount),
            'item_description' => ($a['item_description'] ?? null) ?: "Order {$o['order_number']}",
        ];
        $res = $this->pathao($s, '/aladdin/api/v1/orders', 'POST', $payload);
        $rj = json_decode($res->text, true);
        $rj = is_array($rj) ? $rj : [];
        if (! $res->ok()) {
            $this->admin->from('pathao_shipments')->upsert([['order_id' => $oid, 'merchant_order_id' => $payload['merchant_order_id'], 'amount_to_collect' => $codAmount, 'raw_request' => $payload,
                'raw_response' => $rj ?: ['raw' => $res->text], 'last_error' => "HTTP {$res->status}: ".mb_substr($res->text, 0, 500)]], ['onConflict' => 'order_id'])->get();
            $readable = PathaoAddress::readableError($res->status, $res->text);
            $this->logCall('create_delivery', $res, $payload, $rj, $readable);
            throw new \RuntimeException($readable);
        }
        $cid = (string) ($rj['data']['consignment_id'] ?? '');
        $this->logCall('create_delivery', $res, $payload, $rj, $cid !== '' ? null : 'No consignment_id in response');
        if ($cid === '') {
            $this->admin->from('pathao_shipments')->upsert([['order_id' => $oid, 'merchant_order_id' => $payload['merchant_order_id'], 'raw_request' => $payload, 'raw_response' => $rj, 'last_error' => 'Pathao answered without a consignment ID']], ['onConflict' => 'order_id'])->get();
            throw new \RuntimeException('PATHAO_NO_CONSIGNMENT: Pathao answered but returned no consignment ID. Check the Pathao merchant panel before retrying to avoid a duplicate parcel.');
        }
        $this->admin->from('pathao_shipments')->upsert([['order_id' => $oid, 'pathao_consignment_id' => $cid, 'merchant_order_id' => $payload['merchant_order_id'], 'amount_to_collect' => $codAmount,
            'delivery_status' => 'Pending', 'pathao_status' => 'Pending', 'tracking_code' => $cid, 'raw_request' => $payload, 'raw_response' => $rj, 'last_error' => null]], ['onConflict' => 'order_id'])->get();
        $courier = $this->admin->from('couriers')->select('id')->eq('code', 'pathao')->maybeSingle()->data ?? null;
        $d = $this->admin->rpc('record_courier_dispatch', ['_order_id' => $oid, '_consignment_id' => $cid, '_tracking_code' => $cid, '_courier_id' => $courier['id'] ?? null, '_courier_name' => 'Pathao', '_source' => 'pathao_dispatch']);
        if ($d->error) {
            error_log('record_courier_dispatch failed '.($d->error['message'] ?? ''));

            return ['success' => true, 'consignment_id' => $cid, 'warning' => "Pathao accepted parcel {$cid}, but the order could not be updated: ".($d->error['message'] ?? '')];
        }

        return ['success' => true, 'consignment_id' => $cid];
    }

    // ---------------- entry ----------------

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'Method not allowed'], 405);
        }
        $h = (string) $req->header('authorization');
        if (! str_starts_with($h, 'Bearer ')) {
            return Out::json(['error' => 'Unauthorized'], 401);
        }
        $u = (new AuthAdmin)->getUser($req->bearer());
        $uid = $u['data']['user']['id'] ?? null;
        if ($u['error'] || ! $uid) {
            return Out::json(['error' => 'Unauthorized'], 401);
        }
        $body = $req->validJson() ? $req->json() : [];
        $body = is_array($body) ? $body : [];
        $action = $body['action'] ?? null;
        if (! U::t($action)) {
            return Out::json(['error' => 'Missing action'], 400);
        }
        $action = (string) $action;
        $this->admin = Sb::admin();
        $roles = in_array($action, self::STAFF_SHIPPING, true) ? self::STAFF_ROLES : self::ADMIN_ROLES;
        $rr = $this->admin->from('user_roles')->select('role')->eq('user_id', $uid)->in('role', $roles)->limit(1)->get();
        if ($rr->error || ! ($rr->data ?? [])) {
            error_log("pathao-admin forbidden: {$uid} {$action}");

            return Out::json(['error' => 'Forbidden'], 403);
        }
        if (in_array($action, self::MUTATING, true)) {
            $cs = $this->admin->from('courier_settings')->select('enabled')->order('created_at', ['ascending' => true])->limit(1)->maybeSingle()->data ?? null;
            if ($cs && ($cs['enabled'] ?? null) === false) {
                return Out::json(['error' => 'Courier integration is disabled in admin Settings', 'code' => 'COURIER_INTEGRATION_DISABLED', 'skipped' => true], 403);
            }
        }
        try {
            $out = match ($action) {
                'test_connection' => $this->testConnection(),
                'auto_setup' => $this->autoSetup(),
                'reset_account' => $this->resetAccount(),
                'sync_stores' => $this->syncStores(),
                'sync_cities' => $this->syncCities(),
                'sync_zones' => $this->syncZones((int) ($body['city_id'] ?? 0)),
                'sync_zones_all' => $this->background(fn () => $this->syncZonesAll()),
                'sync_areas' => $this->syncAreas((int) ($body['zone_id'] ?? 0)),
                'sync_areas_all' => $this->background(fn () => $this->syncAreasAll()),
                'calculate_price' => $this->calculatePrice($body),
                'refresh_order_status' => $this->refreshOrderStatus((string) ($body['order_id'] ?? '')),
                'diagnostics' => $this->diagnostics(),
                'create_delivery' => $this->createDelivery($body),
                default => null,
            };
            if ($out === null) {
                return Out::json(['error' => "Unknown action: {$action}"], 400);
            }

            return Out::json($out);
        } catch (\Throwable $e) {
            error_log("pathao-admin {$action} error: ".$e->getMessage());

            return Out::json(['error' => $e->getMessage()], 400);
        }
    }

    private function background(callable $fn): array
    {
        Bg::defer(function () use ($fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                error_log('pathao-admin bg error: '.$e->getMessage());
            }
        });

        return ['success' => true, 'count' => 0, 'background' => true];
    }
}
