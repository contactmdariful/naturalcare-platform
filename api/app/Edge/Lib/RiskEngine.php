<?php

namespace App\Edge\Lib;

use App\Edge\Sb;
use App\Edge\U;

/** Port of _shared/risk-engine.ts */
class RiskEngine
{
    public const DEFAULT = ['enabled' => true, 'reviewThreshold' => 30, 'highThreshold' => 60, 'blockThreshold' => 80,
        'autoBlock' => false, 'velocityWindowMinutes' => 10, 'velocityMaxAttempts' => 5];

    private static function clampInt(mixed $v, int $min, int $max, int $fallback): int
    {
        $n = U::num($v);

        return $n === null ? $fallback : (int) min($max, max($min, round($n)));
    }

    public static function readConfig(Sb $sb): array
    {
        try {
            $cfg = $sb->from('site_settings')->select('value')->eq('key', 'risk_engine_config')->maybeSingle()->data['value'] ?? null;
            if (! $cfg || ! is_array($cfg)) {
                return self::DEFAULT;
            }
            $review = self::clampInt($cfg['review_threshold'] ?? null, 1, 99, 30);
            $high = self::clampInt($cfg['high_threshold'] ?? null, $review + 1, 99, max($review + 1, 60));
            $block = self::clampInt($cfg['block_threshold'] ?? null, $high + 1, 100, max($high + 1, 80));

            return ['enabled' => ($cfg['is_enabled'] ?? null) !== false, 'reviewThreshold' => $review, 'highThreshold' => $high, 'blockThreshold' => $block,
                'autoBlock' => ($cfg['auto_block'] ?? null) === true,
                'velocityWindowMinutes' => self::clampInt($cfg['velocity_window_minutes'] ?? null, 1, 1440, 10),
                'velocityMaxAttempts' => self::clampInt($cfg['velocity_max_attempts'] ?? null, 1, 50, 5)];
        } catch (\Throwable) {
            return self::DEFAULT;
        }
    }

    public static function buildIdentityGraph(Sb $sb, ?string $phoneIn, ?string $deviceIn, int $velocityWindowMinutes): array
    {
        $phone = $phoneIn ? CheckoutRestrictions::normalizeBDPhone($phoneIn) : '';
        $deviceId = CheckoutRestrictions::sanitizeDeviceId($deviceIn);
        $phones = [];
        $devices = [];
        if ($phone) {
            $phones[$phone] = true;
        }
        if ($deviceId) {
            $devices[$deviceId] = true;
        }
        $links = [];
        if ($deviceId) {
            $links = array_merge($links, $sb->from('customer_devices')->select('device_id, phone, is_blocked')->eq('device_id', $deviceId)->limit(50)->get()->data ?? []);
        }
        if ($phone) {
            $links = array_merge($links, $sb->from('customer_devices')->select('device_id, phone, is_blocked')->eq('phone', $phone)->limit(50)->get()->data ?? []);
        }
        $flagged = false;
        foreach ($links as $l) {
            if (! empty($l['phone'])) {
                $phones[$l['phone']] = true;
            }
            if (! empty($l['device_id'])) {
                $devices[$l['device_id']] = true;
            }
            if (($l['is_blocked'] ?? null) === true) {
                $flagged = true;
            }
        }

        $addresses = [];
        $cancelled = 0;
        $total = 0;
        $recent = 0;
        $since = U::iso(U::nowMs() - $velocityWindowMinutes * 60 * 1000);

        $collect = function (?array $data) use (&$addresses, &$cancelled, &$total, &$recent, $since) {
            foreach ($data ?? [] as $o) {
                $total++;
                if (in_array($o['status'] ?? null, ['cancelled', 'returned'], true)) {
                    $cancelled++;
                }
                $addr = mb_strtolower(trim((string) ($o['customer_address'] ?? '')));
                if ($addr !== '') {
                    $addresses[$addr] = true;
                }
                if (! empty($o['created_at']) && strcmp((string) $o['created_at'], $since) >= 0) {
                    $recent++;
                }
            }
        };
        try {
            if ($phones) {
                $collect($sb->from('orders')->select('id, status, customer_address, created_at')->in('customer_phone', array_map('strval', array_keys($phones)))
                    ->eq('is_deleted', false)->order('created_at', ['ascending' => false])->limit(100)->get()->data);
            }
            if ($devices) {
                $collect($sb->from('orders')->select('id, status, customer_address, created_at')->in('device_id', array_map('strval', array_keys($devices)))
                    ->eq('is_deleted', false)->order('created_at', ['ascending' => false])->limit(100)->get()->data);
            }
        } catch (\Throwable) {
        }

        return ['phones' => array_map('strval', array_keys($phones)), 'devices' => array_map('strval', array_keys($devices)),
            'addresses' => array_map('strval', array_keys($addresses)), 'flaggedDevice' => $flagged, 'cancelledOrders' => $cancelled,
            'totalOrders' => $total, 'recentAttempts' => $recent];
    }

    /**
     * @param array{phone:?string,deviceId:?string,ip:?string,courier?:?array,courierThreshold?:mixed} $input
     * @return array{score:int,level:string,signals:list<array>,decision:string,degraded:bool}
     */
    public static function assess(Sb $sb, array $input, array $cfg): array
    {
        $signals = [];
        $degraded = false;
        if (! $cfg['enabled']) {
            return ['score' => 0, 'level' => 'normal', 'signals' => [], 'decision' => 'allow', 'degraded' => false];
        }
        $graph = null;
        try {
            $graph = self::buildIdentityGraph($sb, $input['phone'] ?? null, $input['deviceId'] ?? null, $cfg['velocityWindowMinutes']);
        } catch (\Throwable $e) {
            error_log('risk graph failed (failing open): '.$e->getMessage());
            $degraded = true;
        }
        if ($graph) {
            if ($graph['flaggedDevice']) {
                $signals[] = ['code' => 'flagged_device', 'label' => 'Device previously flagged for fraud', 'points' => 80];
            }
            if ($graph['recentAttempts'] >= $cfg['velocityMaxAttempts']) {
                $signals[] = ['code' => 'velocity', 'label' => $graph['recentAttempts'].' order attempts in '.$cfg['velocityWindowMinutes'].' minutes', 'points' => 20];
            }
            if ($graph['cancelledOrders'] >= 2) {
                $signals[] = ['code' => 'cancellations', 'label' => $graph['cancelledOrders'].' cancelled/returned orders in history', 'points' => 20];
            }
            if (count($graph['phones']) > 2) {
                $signals[] = ['code' => 'multiple_phones', 'label' => count($graph['phones']).' phone numbers linked to this device', 'points' => 20];
            }
            if (count($graph['addresses']) > 2) {
                $signals[] = ['code' => 'multiple_addresses', 'label' => count($graph['addresses']).' different delivery addresses', 'points' => 15];
            }
        }
        if (! empty($input['ip'])) {
            $r = $sb->from('blocked_entries')->select('id')->eq('type', 'ip')->eq('value', $input['ip'])->limit(1)->get();
            if ($r->error) {
                error_log('risk ip lookup failed: '.($r->error['message'] ?? ''));
                $degraded = true;
            } elseif (! empty($r->data)) {
                $signals[] = ['code' => 'flagged_ip', 'label' => 'IP address previously flagged', 'points' => 15];
            }
        }
        $courier = $input['courier'] ?? null;
        if ($courier && ! $courier['isNew'] && $courier['totalOrders'] > 0) {
            $t = U::num($input['courierThreshold'] ?? null);
            $threshold = ($t !== null && isset($input['courierThreshold']) && $input['courierThreshold'] !== null) ? $t : 60;
            if ($courier['successRate'] < $threshold) {
                $signals[] = ['code' => 'courier_history', 'label' => 'Courier success rate '.$courier['successRate'].'% (below '.CheckoutRestrictions::jsNum($threshold).'%)', 'points' => 20];
            }
        }
        $score = (int) min(100, array_sum(array_column($signals, 'points')));
        $level = $score >= $cfg['blockThreshold'] ? 'block' : ($score >= $cfg['highThreshold'] ? 'high' : ($score >= $cfg['reviewThreshold'] ? 'review' : 'normal'));
        $decision = ($level === 'block' && $cfg['autoBlock']) ? 'block' : ($level === 'normal' ? 'allow' : 'review');

        return compact('score', 'level', 'signals', 'decision', 'degraded');
    }

    public static function blockMessage(): string
    {
        return 'নিরাপত্তা যাচাইয়ের জন্য আপনার অর্ডারটি এখন সম্পন্ন করা যাচ্ছে না। অনুগ্রহ করে আমাদের সাথে যোগাযোগ করুন।';
    }
}
