<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Lib\CheckoutRestrictions as CR;
use App\Edge\Net;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of courier: create-consignment / track / get-areas for Pathao, Steadfast, RedX and manual couriers (staff only). */
class Courier extends EdgeFn
{
    private const PATHAO = 'https://api-hermes.pathao.com';
    private const PATHAO_SANDBOX = 'https://courier-api-sandbox.pathao.com';
    private const STEADFAST = 'https://portal.packzy.com/api/v1';
    private const REDX = 'https://openapi.redx.com.bd/v1.0.0-beta';

    private static function normPhone(string $phone): string
    {
        $c = preg_replace('/[^0-9]/', '', $phone);
        if (str_starts_with($c, '880') && strlen($c) === 13) {
            return '0'.substr($c, 3);
        }
        if (str_starts_with($c, '88') && strlen($c) === 13) {
            return '0'.substr($c, 2);
        }

        return $c;
    }

    /** JS Number.prototype.toString for the numbers we send. */
    private static function str(mixed $n): string
    {
        $v = U::num($n) ?? 0;

        return CR::jsNum($v);
    }

    private static function isHtml(string $t): bool
    {
        $t = trim($t);

        return str_starts_with($t, '<!') || str_starts_with($t, '<html');
    }

    /** @param array<string,mixed> $o */
    private static function call(string $url, array $o): \App\Edge\NetRes
    {
        $r = Net::fetch($url, $o);
        if ($r->status === 0) {
            throw new \RuntimeException($r->networkError ?: 'fetch failed');
        }

        return $r;
    }

    private function pathaoToken(array $c): string
    {
        $id = trim((string) ($c['api_key'] ?? ''));
        $secret = trim((string) ($c['api_secret'] ?? ''));
        $user = trim((string) ($c['api_username'] ?? ''));
        $pass = trim((string) ($c['api_password'] ?? ''));
        if (! $id || ! $secret || ! $user || ! $pass) {
            throw new \RuntimeException('Pathao credentials incomplete (client_id, client_secret, username, password required)');
        }
        $r = self::call(($c['base_url'] ?? self::PATHAO).'/aladdin/api/v1/issue-token', ['method' => 'POST', 'headers' => ['Content-Type' => 'application/json'],
            'json' => ['client_id' => $id, 'client_secret' => $secret, 'username' => $user, 'password' => $pass, 'grant_type' => 'password']]);
        if (! $r->ok()) {
            throw new \RuntimeException("Pathao auth failed (HTTP {$r->status}): {$r->text}");
        }
        $d = $r->json();

        return (string) ($d['access_token'] ?? '');
    }

    private function createPathao(array $c, array $q): array
    {
        $token = $this->pathaoToken($c);
        $body = ['store_id' => (int) U::n0($q['store_id'] ?? null ?: ($c['store_id'] ?? 0)), 'merchant_order_id' => $q['order_id'] ?? null, 'recipient_name' => $q['recipient_name'] ?? null,
            'recipient_phone' => self::normPhone((string) ($q['recipient_phone'] ?? '')), 'recipient_address' => $q['recipient_address'] ?? null,
            'recipient_city' => (int) U::n0(($q['recipient_city'] ?? null) ?: 1), 'recipient_zone' => (int) U::n0(($q['recipient_zone'] ?? null) ?: 1)];
        if (! empty($q['recipient_area'])) {
            $body['recipient_area'] = (int) U::n0($q['recipient_area']);
        }
        $body += ['delivery_type' => ($c['default_delivery_type'] ?? null) ?: 48, 'item_type' => ($c['default_item_type'] ?? null) ?: 2,
            'special_instruction' => ($q['special_instruction'] ?? null) ?: (($c['default_special_instruction'] ?? null) ?: ''), 'item_quantity' => 1,
            'item_weight' => ($q['item_weight'] ?? null) ?: (($c['default_item_weight'] ?? null) ?: 0.5), 'amount_to_collect' => $q['amount_to_collect'] ?? null,
            'item_description' => ($q['item_description'] ?? null) ?: 'Kids Fashion Items'];
        $r = self::call(($c['base_url'] ?? self::PATHAO).'/aladdin/api/v1/orders', ['method' => 'POST', 'headers' => ['Authorization' => "Bearer {$token}", 'Content-Type' => 'application/json', 'Accept' => 'application/json'], 'json' => $body]);
        if (! $r->ok()) {
            throw new \RuntimeException("Pathao order creation failed: {$r->text}");
        }
        $d = $r->json();
        if (! is_array($d)) {
            throw new \RuntimeException('Unexpected token in JSON response');
        }
        $cid = (string) ($d['data']['consignment_id'] ?? '');

        return ['consignment_id' => $cid, 'tracking_code' => $cid];
    }

    private function trackPathao(array $c, string $id): array
    {
        $token = $this->pathaoToken($c);
        $r = self::call(($c['base_url'] ?? self::PATHAO)."/aladdin/api/v1/orders/{$id}", ['headers' => ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']]);
        if (! $r->ok()) {
            throw new \RuntimeException("Pathao tracking failed: {$r->text}");
        }
        $d = $r->json();

        return ['status' => ($d['data']['order_status'] ?? null) ?: 'unknown', 'details' => $d['data'] ?? null];
    }

    private function createSteadfast(array $c, array $q): array
    {
        if (empty($c['api_key']) || empty($c['api_secret'])) {
            throw new \RuntimeException('Steadfast API credentials not configured');
        }
        $r = self::call(self::STEADFAST.'/create_order', ['method' => 'POST', 'headers' => ['Api-Key' => $c['api_key'], 'Secret-Key' => $c['api_secret'], 'Content-Type' => 'application/json'],
            'json' => ['invoice' => $q['order_id'] ?? null, 'recipient_name' => $q['recipient_name'] ?? null, 'recipient_phone' => self::normPhone((string) ($q['recipient_phone'] ?? '')),
                'recipient_address' => $q['recipient_address'] ?? null, 'cod_amount' => $q['amount_to_collect'] ?? null, 'note' => ($q['special_instruction'] ?? null) ?: '']]);
        if (! $r->ok()) {
            throw new \RuntimeException(self::isHtml($r->text)
                ? "Steadfast server error (HTTP {$r->status}). সার্ভার সাময়িকভাবে অনুপলব্ধ — কিছুক্ষণ পরে আবার চেষ্টা করুন।"
                : "Steadfast order creation failed: {$r->text}");
        }
        $d = $r->json();
        if (! is_array($d)) {
            throw new \RuntimeException('Unexpected token in JSON response');
        }

        return ['consignment_id' => (string) ($d['consignment']['consignment_id'] ?? ''), 'tracking_code' => (string) (($d['consignment']['tracking_code'] ?? null) ?: '')];
    }

    private function trackSteadfast(array $c, string $id, ?string $code): array
    {
        if (empty($c['api_key']) || empty($c['api_secret'])) {
            throw new \RuntimeException('Steadfast API credentials not configured');
        }
        $url = $code ? self::STEADFAST."/status_by_trackingcode/{$code}" : self::STEADFAST."/status_by_cid/{$id}";
        $r = self::call($url, ['headers' => ['Api-Key' => $c['api_key'], 'Secret-Key' => $c['api_secret']]]);
        if (! $r->ok()) {
            throw new \RuntimeException(self::isHtml($r->text) ? "Steadfast server error (HTTP {$r->status}). সার্ভার সাময়িকভাবে অনুপলব্ধ।" : "Steadfast tracking failed: {$r->text}");
        }
        $d = $r->json();

        return ['status' => ($d['delivery_status'] ?? null) ?: 'unknown', 'details' => $d];
    }

    private function createRedx(array $c, array $q): array
    {
        if (empty($c['api_key'])) {
            throw new \RuntimeException('RedX API credentials not configured');
        }
        $amt = $q['amount_to_collect'] ?? null;
        $r = self::call(self::REDX.'/parcel', ['method' => 'POST', 'headers' => ['API-ACCESS-TOKEN' => "Bearer {$c['api_key']}", 'Content-Type' => 'application/json'], 'json' => [
            'customer_name' => $q['recipient_name'] ?? null, 'customer_phone' => self::normPhone((string) ($q['recipient_phone'] ?? '')), 'delivery_area' => ($q['recipient_area'] ?? null) ?: 'Dhaka',
            'delivery_area_id' => ($q['recipient_zone'] ?? null) ?: 1, 'customer_address' => $q['recipient_address'] ?? null, 'merchant_invoice_id' => $q['order_id'] ?? null,
            'cash_collection_amount' => self::str($amt), 'parcel_weight' => self::str(($q['item_weight'] ?? null) ?: 500), 'instruction' => ($q['special_instruction'] ?? null) ?: '',
            'value' => self::str($amt), 'pickup_store_id' => ($q['store_id'] ?? null) ?: '',
            'parcel_details_json' => json_encode([['name' => ($q['item_description'] ?? null) ?: 'Kids Fashion Items', 'category' => 'Fashion', 'value' => $amt]], Out::JSON_FLAGS)]]);
        if (! $r->ok()) {
            throw new \RuntimeException("RedX order creation failed: {$r->text}");
        }
        $d = $r->json();
        $tid = (string) ($d['tracking_id'] ?? '');

        return ['consignment_id' => $tid, 'tracking_code' => $tid];
    }

    private function trackRedx(array $c, string $id): array
    {
        if (empty($c['api_key'])) {
            throw new \RuntimeException('RedX API credentials not configured');
        }
        $r = self::call(self::REDX."/parcel/track/{$id}", ['headers' => ['API-ACCESS-TOKEN' => "Bearer {$c['api_key']}"]]);
        if (! $r->ok()) {
            throw new \RuntimeException("RedX tracking failed: {$r->text}");
        }
        $d = $r->json();

        return ['status' => ($d['parcel']['status'] ?? null) ?: 'unknown', 'details' => $d];
    }

    private function pathaoConfig(Sb $sb, bool $full): ?array
    {
        $cols = 'mode, client_id, client_secret, username, password'.($full ? ', store_id, default_item_weight, default_item_type, default_delivery_type, default_special_instruction' : '');
        $ps = $sb->from('pathao_settings')->select($cols)->eq('enabled', true)->order('created_at', ['ascending' => true])->limit(1)->maybeSingle()->data;
        if (! $ps) {
            return null;
        }
        $c = ['api_key' => $ps['client_id'], 'api_secret' => $ps['client_secret'], 'api_username' => $ps['username'], 'api_password' => $ps['password'],
            'base_url' => ($ps['mode'] ?? null) === 'sandbox' ? self::PATHAO_SANDBOX : self::PATHAO];
        if ($full) {
            foreach (['store_id', 'default_item_weight', 'default_item_type', 'default_delivery_type', 'default_special_instruction'] as $k) {
                $c[$k] = $ps[$k] ?? null;
            }
        }

        return $c;
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        try {
            if (! str_starts_with((string) $req->header('authorization'), 'Bearer ')) {
                return Out::json(['error' => 'Unauthorized'], 401);
            }
            $u = (new AuthAdmin)->getUser($req->bearer());
            $uid = $u['data']['user']['id'] ?? null;
            if ($u['error'] || ! $uid) {
                return Out::json(['error' => 'Unauthorized'], 401);
            }
            $sb = Sb::admin();
            $role = $sb->from('user_roles')->select('role')->eq('user_id', $uid)->in('role', ['admin', 'super_admin', 'manager', 'staff', 'support', 'technical'])->limit(1)->maybeSingle()->data;
            if (! $role) {
                return Out::json(['error' => 'Admin access required'], 403);
            }
            $parts = explode('/', trim($req->sub, '/'));
            $action = (string) end($parts);

            if ($action === 'create-consignment' && $req->method === 'POST') {
                $b = $req->json();
                if (! is_array($b)) {
                    throw new \RuntimeException('Unexpected end of JSON input');
                }
                $orderId = $b['order_id'] ?? null;
                if (! isset($b['courier_code'])) {
                    throw new \RuntimeException("Cannot read properties of undefined (reading 'toLowerCase')");
                }
                $code = strtolower((string) $b['courier_code']);
                $cs = $sb->from('courier_settings')->select('enabled')->order('created_at', ['ascending' => true])->limit(1)->maybeSingle()->data;
                if ($cs && ($cs['enabled'] ?? null) === false) {
                    return Out::json(['error' => 'Courier integration is disabled in admin Settings', 'code' => 'COURIER_INTEGRATION_DISABLED', 'skipped' => true], 403);
                }
                $ord = $sb->from('orders')->select('status')->eq('id', $orderId)->maybeSingle()->data;
                if (! $ord || $ord['status'] !== 'processing') {
                    return Out::json(['error' => 'Move the order to Processing before creating a courier shipment', 'code' => 'ORDER_NOT_PROCESSING'], 409);
                }
                $cod = $sb->rpc('order_cod_amount', ['_order_id' => $orderId]);
                if ($cod->error) {
                    return Out::json(['error' => 'COD calculation failed: '.($cod->error['message'] ?? '')], 500);
                }
                $b['amount_to_collect'] = U::num($cod->data ?? 0) ?? 0;
                $cr = $sb->from('couriers')->select('*')->eq('code', $code)->eq('is_active', true)->single();
                $courier = $cr->data;
                if ($cr->error || ! $courier) {
                    return Out::json(['error' => "Courier {$b['courier_code']} not found or inactive"], 404);
                }
                $cfg = ['api_key' => $courier['api_key'] ?? null, 'api_secret' => $courier['api_secret'] ?? null];
                if ($code === 'pathao') {
                    if ($pc = $this->pathaoConfig($sb, true)) {
                        $cfg = $pc;
                        if (empty($b['store_id']) && ! empty($pc['store_id'])) {
                            $b['store_id'] = $pc['store_id'];
                        }
                    }
                } elseif ($code === 'steadfast' || $code === 'redx') {
                    $cps = $sb->from('courier_provider_settings')->select('credentials')->eq('provider', $code)->maybeSingle()->data;
                    $creds = is_array($cps['credentials'] ?? null) ? $cps['credentials'] : [];
                    $cfg = $code === 'steadfast'
                        ? ['api_key' => ($creds['api_key'] ?? null) ?: ($courier['api_key'] ?? null), 'api_secret' => ($creds['secret_key'] ?? null) ?: (($creds['api_secret'] ?? null) ?: ($courier['api_secret'] ?? null))]
                        : ['api_key' => ($creds['api_token'] ?? null) ?: (($creds['api_key'] ?? null) ?: ($courier['api_key'] ?? null)), 'api_secret' => $courier['api_secret'] ?? null];
                }
                switch ($code) {
                    case 'pathao':
                        $res = $this->createPathao($cfg, $b);
                        break;
                    case 'steadfast':
                        $res = $this->createSteadfast($cfg, $b);
                        break;
                    case 'redx':
                        $res = $this->createRedx($cfg, $b);
                        break;
                    case 'manual':
                        $ref = 'MAN-'.strtoupper(base_convert((string) U::nowMs(), 10, 36));
                        $res = ['consignment_id' => ($b['consignment_id'] ?? null) ?: $ref, 'tracking_code' => ($b['tracking_code'] ?? null) ?: $ref];
                        break;
                    default:
                        return Out::json(['error' => "Unsupported courier: {$b['courier_code']}"], 400);
                }
                $up = $sb->rpc('record_courier_dispatch', ['_order_id' => $orderId, '_consignment_id' => $res['consignment_id'] !== '' ? $res['consignment_id'] : null,
                    '_tracking_code' => $res['tracking_code'] !== '' ? $res['tracking_code'] : null, '_courier_id' => $courier['id'],
                    '_courier_name' => $code === 'pathao' ? 'Pathao' : ($courier['name'] ?? null), '_source' => 'courier_dispatch']);
                if ($up->error) {
                    error_log('Failed to update order: '.json_encode($up->error));
                }

                return Out::json(['success' => true, 'consignment_id' => $res['consignment_id'], 'tracking_code' => $res['tracking_code'], 'courier' => $b['courier_code']]);
            }

            if ($action === 'track' && $req->method === 'POST') {
                $b = $req->json();
                if (! is_array($b)) {
                    throw new \RuntimeException('Unexpected end of JSON input');
                }
                if (! isset($b['courier_code'])) {
                    throw new \RuntimeException("Cannot read properties of undefined (reading 'toLowerCase')");
                }
                $code = strtolower((string) $b['courier_code']);
                $cr = $sb->from('couriers')->select('*')->eq('code', $code)->single();
                $courier = $cr->data;
                if ($cr->error || ! $courier) {
                    return Out::json(['error' => "Courier {$b['courier_code']} not found"], 404);
                }
                $cfg = ['api_key' => $courier['api_key'] ?? null, 'api_secret' => $courier['api_secret'] ?? null];
                if ($code === 'pathao' && ($pc = $this->pathaoConfig($sb, false))) {
                    $cfg = $pc;
                }
                $tc = $b['tracking_code'] ?? null;
                $trackingId = (string) (($b['consignment_id'] ?? null) ?: ($tc ?: ''));
                switch ($code) {
                    case 'pathao':
                        $res = $this->trackPathao($cfg, $trackingId);
                        break;
                    case 'steadfast':
                        $res = $this->trackSteadfast($cfg, $trackingId, $tc ?: null);
                        break;
                    case 'redx':
                        $res = $this->trackRedx($cfg, $trackingId);
                        break;
                    case 'manual':
                        $res = ['status' => 'manual', 'details' => ['tracking_id' => $trackingId]];
                        break;
                    default:
                        return Out::json(['error' => "Unsupported courier: {$b['courier_code']}"], 400);
                }

                return Out::json(['success' => true, 'status' => $res['status'], 'details' => $res['details'], 'courier' => $b['courier_code']]);
            }

            if ($action === 'get-areas' && $req->method === 'GET') {
                $cc = $req->query['courier'] ?? null;
                if (! $cc) {
                    return Out::json(['error' => 'Courier code required'], 400);
                }
                $cr = $sb->from('couriers')->select('*')->eq('code', strtolower((string) $cc))->eq('is_active', true)->single();
                if ($cr->error || ! $cr->data) {
                    return Out::json(['error' => "Courier {$cc} not found or inactive"], 404);
                }

                return Out::json(['success' => true, 'areas' => [], 'message' => 'Area fetching for specific courier not yet implemented']);
            }

            return Out::json(['error' => 'Invalid action'], 400);
        } catch (\Throwable $e) {
            error_log('Courier function error: '.$e->getMessage());

            return Out::json(['error' => $e->getMessage() ?: 'Internal server error'], 500);
        }
    }
}
