<?php

namespace App\Edge\Lib;

use App\Edge\Sb;
use App\Edge\U;

/** Port of supabase/functions/_shared/checkout-restrictions.ts */
class CheckoutRestrictions
{
    public const PENDING_STATUSES = ['pending', 'processing', 'hold'];
    public const WINDOW_STATUSES = ['pending', 'processing', 'hold', 'confirmed', 'shipped', 'delivered'];

    /** @return list<string> */
    public static function sanitizeProductIds(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : [];
        $out = [];
        foreach ($list as $v) {
            $s = is_string($v) ? strtolower(trim($v)) : '';
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $s)) {
                $out[$s] = true;
            }
        }

        return array_slice(array_keys($out), 0, 20);
    }

    public static function normalizeBDPhone(mixed $raw): string
    {
        if ($raw === null) {
            return '';
        }
        $d = preg_replace('/\D/', '', is_bool($raw) ? ($raw ? 'true' : 'false') : (string) $raw);
        if ($d === '') {
            return '';
        }
        if (str_starts_with($d, '880')) {
            // ok
        } elseif (str_starts_with($d, '0')) {
            $d = '880'.substr($d, 1);
        } elseif (strlen($d) === 10) {
            $d = '880'.$d;
        } else {
            return '';
        }

        return preg_match('/^8801[3-9]\d{8}$/', $d) ? $d : '';
    }

    public static function sanitizeDeviceId(mixed $raw): ?string
    {
        $v = is_string($raw) ? trim($raw) : '';

        return preg_match('/^[0-9a-fA-F-]{20,64}$/', $v) ? strtolower($v) : null;
    }

    /** Client fingerprint hash (hex). Never trusted alone: see evaluate() for how it is used. */
    public static function sanitizeFp(mixed $raw): ?string
    {
        $v = is_string($raw) ? strtolower(trim($raw)) : '';

        return preg_match('/^[0-9a-f]{24,64}$/', $v) ? $v : null;
    }

    /** lower-case, punctuation/space-insensitive text used to recognise the same person typing the same name/address again */
    public static function normText(mixed $s): string
    {
        $t = mb_strtolower(trim((string) $s));

        return trim(preg_replace('/[\s\p{P}]+/u', ' ', $t) ?? '');
    }

    public static function readOrderLimitConfig(Sb $sb): array
    {
        $fallback = ['enabled' => false, 'maxOrders' => 1, 'windowHours' => 24, 'releaseOnConfirm' => true,
            'productScopedDuplicate' => false, 'duplicateLockMinutes' => 0];
        try {
            $cfg = $sb->from('site_settings')->select('value')->eq('key', 'order_limit_config')->maybeSingle()->data['value'] ?? null;
            if (! $cfg || ! is_array($cfg)) {
                return $fallback;
            }
            $lockRaw = U::num($cfg['duplicate_lock_minutes'] ?? 0);
            $duplicate = [
                'productScopedDuplicate' => ($cfg['product_scoped_duplicate'] ?? null) === true,
                'duplicateLockMinutes' => ($lockRaw !== null && $lockRaw > 0) ? (int) min(10080, round($lockRaw)) : 0,
            ];
            if (($cfg['is_enabled'] ?? null) !== true) {
                return $duplicate + $fallback;
            }
            $max = U::num($cfg['max_orders'] ?? $cfg['max_orders_per_24h'] ?? $cfg['max_per_phone_24h'] ?? 1);
            $win = U::num($cfg['time_window_hours'] ?? 24);
            if (! ($max !== null && $max > 0 && $win !== null && $win > 0)) {
                return $duplicate + $fallback;
            }

            return ['enabled' => true, 'maxOrders' => $max, 'windowHours' => $win,
                'releaseOnConfirm' => ($cfg['release_on_confirm'] ?? null) !== false] + $duplicate;
        } catch (\Throwable) {
            return $fallback;
        }
    }

    private static function ordersMatchingProducts(Sb $sb, array $orderIds, array $productIds): array
    {
        $matched = [];
        if (! $orderIds || ! $productIds) {
            return $matched;
        }
        $r = $sb->from('order_items')->select('order_id, product_id')->in('order_id', $orderIds)->in('product_id', $productIds)->get();
        if ($r->error) {
            error_log('order_items product scope lookup failed: '.($r->error['message'] ?? ''));

            // Fail closed: never silently disable duplicate protection because of a read error.
            return array_fill_keys($orderIds, true);
        }
        foreach ($r->data ?? [] as $row) {
            $matched[$row['order_id']] = true;
        }

        return $matched;
    }

    private static function linkedPhonesForDevice(Sb $sb, string $deviceId): array
    {
        $d = $sb->from('customer_devices')->select('phone')->eq('device_id', $deviceId)->limit(50)->get()->data ?? [];

        return array_values(array_filter(array_map(fn ($r) => $r['phone'] ?? null, $d)));
    }

    private static function linkedDevicesForPhone(Sb $sb, string $phone): array
    {
        $d = $sb->from('customer_devices')->select('device_id')->eq('phone', $phone)->limit(50)->get()->data ?? [];

        return array_values(array_filter(array_map(fn ($r) => $r['device_id'] ?? null, $d)));
    }

    private static function isPermanentlyBlocked(Sb $sb, ?string $phone, ?string $deviceId, ?string $ip, array $devices, ?string $fp = null): array
    {
        $values = [];
        if ($fp) {
            $values['fp:'.$fp] = true;
        }
        if ($phone) {
            $values[$phone] = true;
        }
        if ($deviceId) {
            $values[$deviceId] = true;
        }
        foreach ($devices as $d) {
            $values[$d] = true;
        }
        if ($ip) {
            $values[$ip] = true;
        }

        if ($values) {
            $r = $sb->from('blocked_entries')->select('type, value, reason, expires_at')->in('value', array_map('strval', array_keys($values)))->get();
            if ($r->error) {
                error_log('blocked_entries lookup failed: '.($r->error['message'] ?? ''));
            } else {
                $now = U::nowMs();
                foreach ($r->data ?? [] as $b) {
                    if (! empty($b['expires_at']) && ($t = U::ms($b['expires_at'])) !== null && $t <= $now) {
                        continue;
                    }
                    $hit = match ($b['type'] ?? null) {
                        'phone' => ! empty($phone) && $b['value'] === $phone,
                        'device' => isset($values[$b['value']]) && $b['value'] !== $phone && $b['value'] !== $ip,
                        'ip' => ! empty($ip) && $b['value'] === $ip,
                        default => false,
                    };
                    if ($hit) {
                        return ['blocked' => true, 'matched_by' => $b['type'] === 'ip' ? 'ip' : ($b['type'] === 'phone' ? 'phone' : 'device'),
                            'reason' => ($b['reason'] ?? '') ?: 'blocked_'.$b['type']];
                    }
                }
            }
        }

        if ($phone) {
            $r = $sb->from('customers')->select('id, is_blocked, blocked_reason')->eq('phone', $phone)->eq('is_blocked', true)->maybeSingle();
            if ($r->error) {
                error_log('customers block lookup failed: '.($r->error['message'] ?? ''));
            } elseif ($r->data) {
                return ['blocked' => true, 'matched_by' => 'customer', 'reason' => ($r->data['blocked_reason'] ?? '') ?: 'customer_blocked'];
            }
        }

        $deviceKeys = $deviceId ? array_merge([$deviceId], $devices) : $devices;
        if ($deviceKeys) {
            $r = $sb->from('customer_devices')->select('device_id')->in('device_id', array_values(array_unique($deviceKeys)))->eq('is_blocked', true)->limit(1)->get();
            if ($r->error) {
                error_log('customer_devices block lookup failed: '.($r->error['message'] ?? ''));
            } elseif (! empty($r->data)) {
                return ['blocked' => true, 'matched_by' => 'device', 'reason' => 'device_blocked'];
            }
        }

        return ['blocked' => false, 'matched_by' => null, 'reason' => ''];
    }

    /**
     * @param array{phone:?string,deviceId:?string,ip:?string,productIds?:mixed} $input
     * @return array{allowed:bool,code:string,reason:string,matched_by:?string,orders:list<array>,retry_after_seconds:?int}
     */
    public static function evaluate(Sb $sb, array $input): array
    {
        $phone = ! empty($input['phone']) ? self::normalizeBDPhone($input['phone']) : '';
        $deviceId = self::sanitizeDeviceId($input['deviceId'] ?? null);
        $ip = $input['ip'] ?? null;

        $linkedDevices = $phone ? self::linkedDevicesForPhone($sb, $phone) : [];
        $linkedPhones = $deviceId ? self::linkedPhonesForDevice($sb, $deviceId) : [];

        $fp = self::sanitizeFp($input['fp'] ?? null);
        $perm = self::isPermanentlyBlocked($sb, $phone ?: null, $deviceId, $ip, $linkedDevices, $fp);
        if ($perm['blocked']) {
            return ['allowed' => false, 'code' => 'BLOCKED_PERMANENT', 'reason' => $perm['reason'], 'matched_by' => $perm['matched_by'],
                'orders' => [], 'retry_after_seconds' => null];
        }

        $cfg = self::readOrderLimitConfig($sb);

        $phones = [];
        if ($phone) {
            $phones[$phone] = true;
        }
        foreach ($linkedPhones as $p) {
            $phones[$p] = true;
        }
        $devices = [];
        if ($deviceId) {
            $devices[$deviceId] = true;
        }
        foreach ($linkedDevices as $d) {
            $devices[$d] = true;
        }

        if (! $phones && ! $devices) {
            return ['allowed' => true, 'code' => 'ALLOW', 'reason' => 'no_identity', 'matched_by' => null, 'orders' => [], 'retry_after_seconds' => null];
        }

        $windowHours = $cfg['enabled'] ? $cfg['windowHours'] : 24;
        $lookbackHours = max($windowHours, $cfg['duplicateLockMinutes'] / 60);
        $since = U::iso(U::nowMs() - $lookbackHours * 3600 * 1000);

        $collected = [];
        $seen = [];
        $push = function (array $rows, string $by) use (&$collected, &$seen) {
            foreach ($rows as $r) {
                if (isset($seen[$r['id']])) {
                    continue;
                }
                $seen[$r['id']] = true;
                $collected[] = ['id' => $r['id'], 'order_number' => $r['order_number'], 'status' => $r['status'],
                    'created_at' => $r['created_at'], 'matched_by' => $by];
            }
        };

        if ($phones) {
            $data = $sb->from('orders')->select('id, order_number, status, created_at, customer_phone, device_id')
                ->in('customer_phone', array_map('strval', array_keys($phones)))->eq('is_deleted', false)
                ->in('status', self::WINDOW_STATUSES)->gte('created_at', $since)->order('created_at', ['ascending' => true])->limit(50)->get()->data ?? [];
            $push($data, 'phone');
        }
        if ($devices) {
            $data = $sb->from('orders')->select('id, order_number, status, created_at, customer_phone, device_id')
                ->in('device_id', array_map('strval', array_keys($devices)))->eq('is_deleted', false)
                ->in('status', self::WINDOW_STATUSES)->gte('created_at', $since)->order('created_at', ['ascending' => true])->limit(50)->get()->data ?? [];
            $push(array_values(array_filter($data, fn ($r) => ! isset($seen[$r['id']]))), 'device');
        }

        // Fingerprint match: a cleared device id / private window / new browser profile on the same phone. A fingerprint alone is not unique
        // (identical phone models), so it only counts as "the same device" when the same IP, name or address comes with it.
        if ($fp) {
            $nName = self::normText($input['name'] ?? '');
            $nAddr = self::normText($input['address'] ?? '');
            $rows = $sb->from('orders')->select('id, order_number, status, created_at, customer_name, customer_address, ip_address')
                ->eq('device_fp', $fp)->eq('is_deleted', false)->in('status', self::WINDOW_STATUSES)->gte('created_at', $since)
                ->order('created_at', ['ascending' => true])->limit(50)->get()->data ?? [];
            $strong = array_values(array_filter($rows, fn ($r) => ! isset($seen[$r['id']]) && (
                ($ip && ($r['ip_address'] ?? null) === $ip)
                || ($nName !== '' && self::normText($r['customer_name'] ?? '') === $nName)
                || (mb_strlen($nAddr) >= 10 && self::normText($r['customer_address'] ?? '') === $nAddr))));
            $push($strong, 'device');
        }

        $productIds = self::sanitizeProductIds($input['productIds'] ?? null);
        $pending = array_values(array_filter($collected, fn ($o) => in_array($o['status'], self::PENDING_STATUSES, true)));

        if ($cfg['duplicateLockMinutes'] > 0 && $pending) {
            $cut = U::nowMs() - $cfg['duplicateLockMinutes'] * 60 * 1000;
            $pending = array_values(array_filter($pending, fn ($o) => (U::ms($o['created_at']) ?? PHP_INT_MIN) > $cut));
        }

        $productScoped = false;
        if ($cfg['productScopedDuplicate'] && $productIds && $pending) {
            $matched = self::ordersMatchingProducts($sb, array_column($pending, 'id'), $productIds);
            $pending = array_values(array_filter($pending, fn ($o) => isset($matched[$o['id']])));
            $productScoped = true;
        }

        if ($pending) {
            $retry = null;
            if ($cfg['duplicateLockMinutes'] > 0) {
                $ts = array_values(array_filter(array_map(fn ($o) => U::ms($o['created_at']), $pending), fn ($t) => $t !== null));
                sort($ts);
                $oldest = $ts[0] ?? null;
                $retry = $oldest
                    ? (int) max(60, round(($oldest + $cfg['duplicateLockMinutes'] * 60 * 1000 - U::nowMs()) / 1000))
                    : $cfg['duplicateLockMinutes'] * 60;
            }

            return ['allowed' => false, 'code' => 'DUPLICATE_PENDING_ORDER',
                'reason' => 'active_pending_order:'.$pending[0]['matched_by'].($productScoped ? ':same_product' : ''),
                'matched_by' => $pending[0]['matched_by'], 'orders' => array_slice($pending, 0, 3), 'retry_after_seconds' => $retry];
        }

        if ($cfg['enabled']) {
            $counted = $cfg['releaseOnConfirm']
                ? array_values(array_filter($collected, fn ($o) => in_array($o['status'], self::PENDING_STATUSES, true)))
                : $collected;
            if (count($counted) >= $cfg['maxOrders']) {
                $ts = array_values(array_filter(array_map(fn ($o) => U::ms($o['created_at']), $counted), fn ($t) => $t !== null));
                sort($ts);
                $oldest = $ts[0] ?? null;
                $retry = $oldest
                    ? (int) max(60, round(($oldest + $cfg['windowHours'] * 3600 * 1000 - U::nowMs()) / 1000))
                    : (int) round($cfg['windowHours'] * 3600);

                return ['allowed' => false, 'code' => 'ORDER_LIMIT_EXCEEDED',
                    'reason' => count($counted).' order(s) in last '.self::jsNum($cfg['windowHours']).'h (limit '.self::jsNum($cfg['maxOrders']).')',
                    'matched_by' => $counted[0]['matched_by'], 'orders' => array_slice($counted, 0, 3), 'retry_after_seconds' => $retry];
            }
        }

        return ['allowed' => true, 'code' => 'ALLOW', 'reason' => 'no_restriction', 'matched_by' => null, 'orders' => [], 'retry_after_seconds' => null];
    }

    /** JS number → string (24.0 → "24"). */
    public static function jsNum(float|int $n): string
    {
        return floor($n) == $n ? (string) (int) $n : (string) $n;
    }

    public static function recordDeviceLink(Sb $sb, ?string $deviceId, string $phone, ?string $customerId = null, bool $countOrder = false, ?string $fp = null): void
    {
        $deviceId = self::sanitizeDeviceId($deviceId);
        if (! $deviceId || ! $phone) {
            return;
        }
        try {
            $existing = $sb->from('customer_devices')->select('id, order_count')->eq('device_id', $deviceId)->eq('phone', $phone)->maybeSingle()->data;
            $now = U::iso();
            if (! empty($existing['id'])) {
                $upd = ['last_seen_at' => $now];
                if ($fp) {
                    $upd['fp_hash'] = $fp;
                }
                if ($countOrder) {
                    $upd['last_order_at'] = $now;
                    $upd['order_count'] = (int) ($existing['order_count'] ?? 0) + 1;
                }
                if ($customerId !== null) {
                    $upd['customer_id'] = $customerId;
                }
                $sb->from('customer_devices')->update($upd)->eq('id', $existing['id'])->get();
            } else {
                $sb->from('customer_devices')->insert([
                    'device_id' => $deviceId, 'phone' => $phone, 'customer_id' => $customerId,
                    'order_count' => $countOrder ? 1 : 0, 'last_order_at' => $countOrder ? $now : null, 'fp_hash' => $fp,
                ])->get();
            }
        } catch (\Throwable $e) {
            error_log('recordDeviceLink failed: '.$e->getMessage());
        }
    }

    public static function message(string $code): string
    {
        return match ($code) {
            'BLOCKED_PERMANENT' => 'দুঃখিত, এই মুহূর্তে আপনার অর্ডার গ্রহণ করা সম্ভব হচ্ছে না। সহায়তার জন্য আমাদের সাথে যোগাযোগ করুন।',
            'DUPLICATE_PENDING_ORDER' => 'আপনার একটি অর্ডার ইতোমধ্যে আমাদের সিস্টেমে রয়েছে। নতুন অর্ডার করতে হলে অনুগ্রহ করে আমাদের সাথে যোগাযোগ করুন।',
            'ORDER_LIMIT_EXCEEDED' => 'আপনি ইতোমধ্যে একটি অর্ডার করেছেন। নতুন অর্ডার করতে হলে অনুগ্রহ করে আমাদের সাথে যোগাযোগ করুন।',
            default => '',
        };
    }
}
