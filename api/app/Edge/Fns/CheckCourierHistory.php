<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Net;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of check-courier-history: courier delivery history / fraud rating + customer upsert (service role or staff only). */
class CheckCourierHistory extends EdgeFn
{
    private const CACHE_HOURS = 6;
    private const MIN_DELIVERIES_FOR_ADVANCE = 3;

    private static function normalizePhone(string $phone): string
    {
        $n = preg_replace('/\D/', '', $phone);
        if (str_starts_with($n, '880')) {
            return $n;
        }
        if (str_starts_with($n, '0')) {
            return '880'.substr($n, 1);
        }

        return '880'.$n;
    }

    private static function formatForCourier(string $phone): string
    {
        $n = self::normalizePhone($phone);

        return str_starts_with($n, '880') ? '0'.substr($n, 3) : $phone;
    }

    /** parseInt(String(x)) || 0 */
    private static function pint(mixed $v): int
    {
        return preg_match('/^\s*[+-]?\d+/', (string) $v, $m) ? (int) $m[0] : 0;
    }

    private function checkBdCourier(string $apiKey, string $phone, string $baseUrl): ?array
    {
        $res = Net::fetch($baseUrl.'/courier-check', ['method' => 'POST', 'headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer '.$apiKey],
            'json' => ['phone' => self::formatForCourier($phone)]]);
        if (! $res->ok()) {
            error_log("bdcourier API error: {$res->status}");

            return null;
        }
        $data = $res->json();
        if (! is_array($data) || ($data['status'] ?? null) !== 'success' || empty($data['data'])) {
            return null;
        }
        $courierData = [];
        $ts = $tc = $td = 0;
        foreach ((array) $data['data'] as $key => $obj) {
            if ($key === 'summary' || $key === 'phone' || ! $obj || ! is_array($obj)) {
                continue;
            }
            $name = mb_strtolower((string) (($obj['name'] ?? null) ?: $key));
            $success = self::pint($obj['success_parcel'] ?? $obj['success'] ?? $obj['delivered'] ?? 0);
            $cancel = self::pint($obj['cancelled_parcel'] ?? $obj['cancel'] ?? $obj['cancelled'] ?? 0);
            $total = $success + $cancel;
            if ($total > 0) {
                $courierData[$name] = ['success' => $success, 'cancel' => $cancel, 'total' => $total];
                $ts += $success;
                $tc += $cancel;
                $td += $total;
            }
        }
        if ($td === 0) {
            return null;
        }

        return ['courierData' => $courierData, 'totalSuccess' => $ts, 'totalCancel' => $tc, 'totalDeliveries' => $td];
    }

    private function checkPathao(array $cfg, string $phone): ?array
    {
        if (empty($cfg['api_key']) || empty($cfg['api_secret'])) {
            return null;
        }
        $tok = Net::fetch('https://api-hermes.pathao.com/aladdin/api/v1/issue-token', ['method' => 'POST', 'headers' => ['Content-Type' => 'application/json'],
            'json' => ['client_id' => $cfg['api_key'], 'client_secret' => $cfg['api_secret'], 'grant_type' => 'client_credentials']]);
        if (! $tok->ok()) {
            return null;
        }
        $access = ($tok->json()['access_token'] ?? null);
        $res = Net::fetch('https://api-hermes.pathao.com/aladdin/api/v1/orders?phone='.rawurlencode(self::formatForCourier($phone)),
            ['headers' => ['Authorization' => 'Bearer '.$access, 'Accept' => 'application/json']]);
        if (! $res->ok()) {
            return null;
        }
        $d = $res->json();
        $success = $cancel = 0;
        $list = $d['data']['data'] ?? null;
        if (is_array($list) && array_is_list($list)) {
            foreach ($list as $o) {
                $s = mb_strtolower((string) ($o['order_status'] ?? ''));
                if ($s === 'delivered' || $s === 'completed') {
                    $success++;
                } elseif (in_array($s, ['cancelled', 'returned', 'hold'], true)) {
                    $cancel++;
                }
            }
        }

        return ['success' => $success, 'cancel' => $cancel, 'total' => $success + $cancel];
    }

    private function checkRedx(array $cfg, string $phone): ?array
    {
        if (empty($cfg['api_key'])) {
            return null;
        }
        $res = Net::fetch('https://openapi.redx.com.bd/v1.0.0-beta/fraud-check?phone='.rawurlencode(self::formatForCourier($phone)),
            ['headers' => ['API-ACCESS-TOKEN' => 'Bearer '.$cfg['api_key']]]);
        if (! $res->ok()) {
            return null;
        }
        $d = $res->json();
        if (is_array($d) && (array_key_exists('delivery', $d) || array_key_exists('success', $d))) {
            $s = ($d['delivery'] ?? null) ?: ($d['success'] ?? null) ?: 0;
            $c = ($d['cancel'] ?? null) ?: ($d['failed'] ?? null) ?: 0;

            return ['success' => $s, 'cancel' => $c, 'total' => $s + $c];
        }

        return null;
    }

    private function advanceDecision(Sb $sb, float|int $rating, int $totalDeliveries, bool $isFallback, float|int $orderTotal, float|int $shippingCost): array
    {
        $ap = $sb->from('site_settings')->select('value')->eq('key', 'advance_payment_config')->maybeSingle()->data['value'] ?? null;
        $pgv = $sb->from('site_settings')->select('value')->eq('key', 'payment_gateway')->maybeSingle()->data['value'] ?? null;
        $cfg = is_array($ap) ? $ap : [];
        $enabled = ($cfg['is_enabled'] ?? null) !== false;
        $t = U::num($cfg['threshold_percentage'] ?? $cfg['rating_threshold'] ?? 60);
        $threshold = $t ?? 60;
        $type = ($cfg['payment_type'] ?? null) === 'full' ? 'full' : 'shipping';
        $pg = is_array($pgv) ? $pgv : [];
        $gw = ($pg['is_enabled'] ?? null) === true && is_string($pg['uddoktapay_api_key'] ?? null) && strlen($pg['uddoktapay_api_key']) > 0;
        $base = ['thresholdPercentage' => $threshold, 'gatewayConfigured' => $gw];
        if (! $enabled) {
            return ['requiresAdvancePayment' => false, 'advancePaymentType' => null, 'advancePaymentAmount' => 0, 'reason' => 'Advance payment feature disabled'] + $base;
        }
        if ($isFallback || $totalDeliveries < self::MIN_DELIVERIES_FOR_ADVANCE) {
            return ['requiresAdvancePayment' => false, 'advancePaymentType' => null, 'advancePaymentAmount' => 0, 'reason' => 'Insufficient delivery history'] + $base;
        }
        if ($rating >= $threshold) {
            return ['requiresAdvancePayment' => false, 'advancePaymentType' => null, 'advancePaymentAmount' => 0,
                'reason' => "Rating {$rating}% >= threshold ".\App\Edge\Lib\CheckoutRestrictions::jsNum($threshold).'%'] + $base;
        }
        $amount = $type === 'full' ? (int) max(0, round(U::n0($orderTotal))) : (int) max(0, round(U::n0($shippingCost)));

        return ['requiresAdvancePayment' => $amount > 0, 'advancePaymentType' => $type, 'advancePaymentAmount' => $amount,
            'reason' => "Rating {$rating}% < threshold ".\App\Edge\Lib\CheckoutRestrictions::jsNum($threshold).'%'] + $base;
    }

    private function decisionFields(array $d): array
    {
        return ['requiresAdvancePayment' => $d['requiresAdvancePayment'], 'advancePaymentType' => $d['advancePaymentType'], 'advancePaymentAmount' => $d['advancePaymentAmount'],
            'thresholdPercentage' => $d['thresholdPercentage'], 'decisionReason' => $d['reason'], 'gatewayConfigured' => $d['gatewayConfigured']];
    }

    private function authorized(Req $req, Sb $sb): bool
    {
        $token = $req->bearer();
        if (! $token) {
            return false;
        }
        if ($req->isServiceRole()) {
            return true;
        }
        try {
            $u = (new AuthAdmin)->getUser($token);
            $uid = $u['data']['user']['id'] ?? null;
            if ($uid) {
                $row = $sb->from('user_roles')->select('role')->eq('user_id', $uid)->in('role', ['super_admin', 'admin', 'manager', 'staff'])->limit(1)->maybeSingle()->data;

                return (bool) $row;
            }
        } catch (\Throwable) {
        }

        return false;
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        try {
            $sb = Sb::admin();
            if (! $this->authorized($req, $sb)) {
                return Out::json(['success' => false, 'message' => 'Unauthorized'], 401);
            }
            if (! $req->validJson() || ! is_array($b = $req->json())) {
                return Out::json(['success' => false, 'message' => 'Unexpected end of JSON input'], 500);
            }
            $phone = $b['phone'] ?? null;
            $action = $b['action'] ?? null;
            $name = $b['name'] ?? null;
            $address = $b['address'] ?? null;
            $skipCache = $b['skipCache'] ?? null;
            $deviceId = $b['device_id'] ?? null;
            $orderTotal = $b['orderTotal'] ?? null;
            $shippingCost = $b['shippingCost'] ?? null;
            if (! $phone) {
                return Out::json(['success' => false, 'message' => 'Phone number required'], 400);
            }
            $np = self::normalizePhone((string) $phone);

            if ($action !== 'upsert') {
                $fc = $sb->from('site_settings')->select('value')->eq('key', 'fraud_check_config')->maybeSingle()->data['value'] ?? null;
                if (! (is_array($fc) && ($fc['is_enabled'] ?? null) === true)) {
                    return Out::json(['success' => true, 'rating' => 100, 'totalDeliveries' => 0, 'successfulDeliveries' => 0, 'failedDeliveries' => 0, 'returnedDeliveries' => 0,
                        'source' => 'new_customer', 'requiresAdvancePayment' => false, 'advancePaymentType' => null, 'advancePaymentAmount' => 0,
                        'thresholdPercentage' => 60, 'decisionReason' => 'fraud_check_disabled', 'gatewayConfigured' => true]);
                }
            }

            if (! $skipCache && $action !== 'upsert') {
                $cached = $sb->from('fraud_check_cache')->select('*')->eq('phone', $np)->gt('expires_at', U::iso())->maybeSingle()->data;
                if ($cached) {
                    $totalN = (int) U::n0($cached['total_deliveries'] ?? 0);
                    $ratingN = U::n0($cached['rating'] ?? 0);
                    $isFb = ($cached['is_fallback'] ?? null) === true || ($cached['is_fallback'] ?? null) === 'true' || ($cached['is_fallback'] ?? null) === 1;
                    if (($cached['source'] ?? null) === 'new_customer' && $totalN === 0 && ! $isFb && $ratingN >= 60) {
                        $now = U::iso();
                        $sb->from('fraud_check_cache')->upsert(['phone' => $np, 'rating' => 50, 'total_deliveries' => 0, 'successful_deliveries' => 0, 'failed_deliveries' => 0,
                            'source' => 'new_customer', 'courier_data' => null, 'cached_at' => $now, 'expires_at' => U::iso(U::nowMs() + 3600 * 1000), 'updated_at' => $now,
                            'is_fallback' => true], ['onConflict' => 'phone'])->get();

                        return Out::json(['success' => true, 'rating' => 50, 'totalDeliveries' => 0, 'successfulDeliveries' => 0, 'failedDeliveries' => 0, 'returnedDeliveries' => 0,
                            'source' => 'new_customer', 'message' => 'Delivery history could not be verified. Using fallback rating.', 'cached' => true]);
                    }
                    $cust = $sb->from('customers')->select('id, risk_score')->eq('phone', $np)->maybeSingle()->data;
                    $adj = $cached['rating'];
                    if ($cust && ($cust['risk_score'] ?? 0) > 0) {
                        $adj = max(0, $adj - $cust['risk_score']);
                    }
                    $resp = ['success' => true, 'rating' => $adj, 'totalDeliveries' => $cached['total_deliveries'], 'successfulDeliveries' => $cached['successful_deliveries'],
                        'failedDeliveries' => $cached['failed_deliveries'], 'returnedDeliveries' => 0] + ($cust ? ['customerId' => $cust['id']] : [])
                        + ['source' => $cached['source']] + (! empty($cached['courier_data']) ? ['courierData' => $cached['courier_data']] : []);
                    if ($adj < 60) {
                        $resp['message'] = 'Customer has poor delivery history. Recommend advance payment.';
                    } elseif ($adj < 80) {
                        $resp['message'] = 'Customer has moderate delivery history. Monitor closely.';
                    }
                    $dec = $this->advanceDecision($sb, $adj, (int) U::n0($cached['total_deliveries'] ?? 0), (bool) ($cached['is_fallback'] ?? false), U::n0($orderTotal), U::n0($shippingCost));

                    return Out::json($resp + ['cached' => true] + $this->decisionFields($dec));
                }
            }

            if ($action === 'upsert') {
                return $this->upsert($req, $sb, $np, $name, $address, $deviceId);
            }

            // ── Courier history flow
            $ts = $tc = $td = 0;
            $hasAny = false;
            $courierData = [];
            $fcfg = $sb->from('site_settings')->select('value')->eq('key', 'fraud_check_config')->maybeSingle()->data['value'] ?? null;
            $fcfg = is_array($fcfg) ? $fcfg : [];
            $bdKey = $fcfg['bdcourier_api_key'] ?? '';
            $bdBase = ($fcfg['bdcourier_base_url'] ?? null) ?: 'https://api.bdcourier.com';
            $bdEnabled = ($fcfg['bdcourier_enabled'] ?? null) !== false;
            if ($bdEnabled && $bdKey) {
                $bd = $this->checkBdCourier($bdKey, (string) $phone, $bdBase);
                if ($bd && $bd['totalDeliveries'] > 0) {
                    $hasAny = true;
                    $ts = $bd['totalSuccess'];
                    $tc = $bd['totalCancel'];
                    $td = $bd['totalDeliveries'];
                    foreach ($bd['courierData'] as $n => $st) {
                        $courierData[$n] = $st;
                    }
                }
            }
            if (! $hasAny) {
                $couriers = $sb->from('couriers')->select('code, api_key, api_secret')->eq('is_active', true)->get()->data ?? [];
                $cfgs = [];
                foreach ($couriers as $c) {
                    $cfgs[mb_strtolower($c['code'])] = $c;
                }
                $pr = isset($cfgs['pathao']) ? $this->checkPathao($cfgs['pathao'], (string) $phone) : null;
                $rr = isset($cfgs['redx']) ? $this->checkRedx($cfgs['redx'], (string) $phone) : null;
                if ($pr && $pr['total'] > 0) {
                    $hasAny = true;
                    $ts += $pr['success'];
                    $tc += $pr['cancel'];
                    $td += $pr['total'];
                    $courierData['pathao'] = $pr;
                }
                if ($rr && $rr['total'] > 0) {
                    $hasAny = true;
                    $ts += $rr['success'];
                    $tc += $rr['cancel'];
                    $td += $rr['total'];
                    $courierData['redx'] = $rr;
                }
            }
            $customer = $sb->from('customers')->select('*')->eq('phone', $np)->maybeSingle()->data;
            if (! $hasAny) {
                $orders = $sb->from('orders')->select('status')->eq('customer_phone', $np)->eq('is_deleted', false)->get()->data ?? [];
                if ($orders) {
                    $del = $ret = $can = 0;
                    foreach ($orders as $o) {
                        $del += $o['status'] === 'delivered' ? 1 : 0;
                        $ret += $o['status'] === 'returned' ? 1 : 0;
                        $can += $o['status'] === 'cancelled' ? 1 : 0;
                    }
                    $ts = $del;
                    $tc = $can + $ret;
                    $td = $del + $ret + $can;
                    $hasAny = $td > 0;
                }
            }
            $rating = 50;
            $source = 'new_customer';
            $isFallback = ! $hasAny;
            if ($hasAny && $td > 0) {
                $rating = (int) round(($ts / $td) * 100);
                $source = count($courierData) > 0 ? 'courier' : 'internal';
            }
            $mins = $isFallback ? 15 : self::CACHE_HOURS * 60;
            $now = U::iso();
            $sb->from('fraud_check_cache')->upsert(['phone' => $np, 'rating' => $rating, 'total_deliveries' => $td, 'successful_deliveries' => $ts, 'failed_deliveries' => $tc,
                'source' => $source, 'courier_data' => $courierData ? $courierData : null, 'cached_at' => $now, 'expires_at' => U::iso(U::nowMs() + $mins * 60 * 1000),
                'updated_at' => $now, 'is_fallback' => $isFallback], ['onConflict' => 'phone'])->get();
            if ($customer && ($customer['risk_score'] ?? 0) > 0) {
                $rating = max(0, $rating - $customer['risk_score']);
            }
            $resp = ['success' => true, 'rating' => $rating, 'totalDeliveries' => $td, 'successfulDeliveries' => $ts, 'failedDeliveries' => $tc, 'returnedDeliveries' => 0]
                + ($customer ? ['customerId' => $customer['id']] : []) + ['source' => $source] + ($courierData ? ['courierData' => $courierData] : []);
            if ($rating < 60) {
                $resp['message'] = 'Customer has poor delivery history. Recommend advance payment.';
            } elseif ($rating < 80) {
                $resp['message'] = 'Customer has moderate delivery history. Monitor closely.';
            }
            $dec = $this->advanceDecision($sb, $rating, $td, $isFallback, U::n0($orderTotal), U::n0($shippingCost));

            return Out::json($resp + $this->decisionFields($dec));
        } catch (\Throwable $e) {
            error_log('Check courier history error: '.$e->getMessage());

            return Out::json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    private function upsert(Req $req, Sb $sb, string $np, mixed $name, mixed $address, mixed $deviceId): Response
    {
        $ip = $req->ip ?: null;
        $parts = ["and(type.eq.phone,value.eq.$np)"];
        if ($deviceId) {
            $parts[] = "and(type.eq.device,value.eq.$deviceId)";
        }
        if ($ip) {
            $parts[] = "and(type.eq.ip,value.eq.$ip)";
        }
        $blocked = $sb->from('blocked_entries')->select('id, type, value')->or(implode(',', $parts))->get()->data;
        $msg = 'এই নম্বরটি ব্লক করা হয়েছে। সহায়তার জন্য আমাদের সাথে যোগাযোগ করুন।';
        if ($blocked) {
            return Out::json(['success' => false, 'error_code' => 'CUSTOMER_BLOCKED', 'message' => $msg], 403);
        }
        $bc = $sb->from('customers')->select('id, is_blocked')->eq('phone', $np)->eq('is_blocked', true)->maybeSingle()->data;
        if ($bc) {
            return Out::json(['success' => false, 'error_code' => 'CUSTOMER_BLOCKED', 'message' => $msg], 403);
        }

        if ($deviceId) {
            $ol = $sb->from('site_settings')->select('value')->eq('key', 'order_limit_config')->maybeSingle()->data['value'] ?? null;
            $ol = $ol ?: ['is_enabled' => true, 'time_window_hours' => 24, 'max_orders' => 1];
            if (($ol['is_enabled'] ?? null) !== false) {
                $hours = ($ol['time_window_hours'] ?? null) ?: 24;
                $max = ($ol['max_orders'] ?? null) ?: 1;
                $cutoff = U::iso(U::nowMs() - $hours * 3600 * 1000);
                $notifyAt = U::iso(U::nowMs() + $hours * 3600 * 1000);
                foreach ([['customer_phone', $np, "আপনি ইতিমধ্যে অর্ডার দিয়েছেন। {$hours} ঘণ্টা পর আবার চেষ্টা করুন।", true],
                    ['device_id', $deviceId, "আপনি এই ডিভাইস থেকে ইতিমধ্যে অর্ডার দিয়েছেন। {$hours} ঘণ্টা পর আবার চেষ্টা করুন।", false]] as [$col, $val, $text, $logOk]) {
                    $recent = $sb->from('orders')->select('id')->eq($col, $val)->eq('is_deleted', false)->neq('status', 'cancelled')->neq('status', 'abandoned')
                        ->gte('created_at', $cutoff)->limit((int) $max)->get()->data;
                    if ($recent && count($recent) >= $max) {
                        $e = $sb->from('order_limit_notifications')->upsert(['phone' => $np, 'customer_name' => $name ?: 'Customer', 'notify_at' => $notifyAt, 'is_sent' => false],
                            ['onConflict' => 'phone', 'ignoreDuplicates' => false])->get()->error;
                        if ($e) {
                            error_log('Failed to schedule cooldown SMS: '.json_encode($e));
                        }

                        return Out::json(['success' => false, 'error_code' => 'ORDER_COOLDOWN', 'message' => $text, 'time_window_hours' => $hours, 'max_orders' => $max], 429);
                    }
                }
            }
        }

        $existing = $sb->from('customers')->select('id, name, address')->eq('phone', $np)->maybeSingle()->data;
        if ($existing) {
            if ($name || $address) {
                $u = [];
                if ($name) {
                    $u['name'] = $name;
                }
                if ($address) {
                    $u['address'] = $address;
                }
                $sb->from('customers')->update($u)->eq('id', $existing['id'])->get();
            }

            return Out::json(['success' => true, 'customerId' => $existing['id']]);
        }
        $ins = $sb->from('customers')->insert([['name' => $name ?: 'Customer', 'phone' => $np, 'address' => $address ?: '', 'total_orders' => 1]])->select('id')->single();
        if ($ins->error) {
            return Out::json(['success' => false, 'message' => $ins->error['message'] ?? 'error'], 500);
        }

        return Out::json(['success' => true, 'customerId' => $ins->data['id']]);
    }
}
