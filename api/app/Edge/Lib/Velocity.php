<?php

namespace App\Edge\Lib;

use App\Edge\Sb;
use App\Edge\U;

/** Port of _shared/velocity.ts */
class Velocity
{
    public const DEFAULT = ['enabled' => false, 'windowMinutes' => 10, 'maxAttempts' => 5, 'cooldownMinutes' => 30, 'scope' => 'phone_or_device', 'action' => 'review'];

    private static function clampInt(mixed $v, int $min, int $max, int $fallback): int
    {
        $n = U::num($v);

        return $n === null ? $fallback : (int) min($max, max($min, round($n)));
    }

    public static function readConfig(Sb $sb): array
    {
        try {
            $cfg = $sb->from('site_settings')->select('value')->eq('key', 'velocity_config')->maybeSingle()->data['value'] ?? null;
            if (! $cfg || ! is_array($cfg)) {
                return self::DEFAULT;
            }
            $scope = in_array($cfg['scope'] ?? null, ['phone', 'device'], true) ? $cfg['scope'] : 'phone_or_device';

            return [
                'enabled' => ($cfg['is_enabled'] ?? null) === true,
                'windowMinutes' => self::clampInt($cfg['window_minutes'] ?? null, 1, 1440, 10),
                'maxAttempts' => self::clampInt($cfg['max_attempts'] ?? null, 1, 50, 5),
                'cooldownMinutes' => self::clampInt($cfg['cooldown_minutes'] ?? null, 0, 1440, 30),
                'scope' => $scope,
                'action' => ($cfg['action'] ?? null) === 'block' ? 'block' : 'review',
            ];
        } catch (\Throwable) {
            return self::DEFAULT;
        }
    }

    public static function empty(): array
    {
        return ['attempts' => 0, 'exceeded' => false, 'retry_after_seconds' => 0, 'degraded' => false, 'matched_by' => null];
    }

    public static function recordAttempt(Sb $sb, ?string $phone, ?string $deviceId, ?string $ip, string $outcome): void
    {
        $p = $phone ? CheckoutRestrictions::normalizeBDPhone($phone) : '';
        $d = CheckoutRestrictions::sanitizeDeviceId($deviceId);
        if (! $p && ! $d) {
            return;
        }
        try {
            $r = $sb->from('order_attempts')->insert(['phone' => $p ?: null, 'device_id' => $d ?: null, 'ip_address' => $ip, 'outcome' => $outcome])->get();
            if ($r->error) {
                error_log('order_attempts insert failed: '.($r->error['message'] ?? ''));
            }
        } catch (\Throwable $e) {
            error_log('order_attempts insert failed: '.$e->getMessage());
        }
    }

    public static function evaluate(Sb $sb, ?string $phoneIn, ?string $deviceIn, array $cfg): array
    {
        if (! $cfg['enabled']) {
            return self::empty();
        }
        $phone = $phoneIn ? CheckoutRestrictions::normalizeBDPhone($phoneIn) : '';
        $deviceId = CheckoutRestrictions::sanitizeDeviceId($deviceIn);
        $usePhone = $phone && in_array($cfg['scope'], ['phone', 'phone_or_device'], true);
        $useDevice = $deviceId && in_array($cfg['scope'], ['device', 'phone_or_device'], true);
        if (! $usePhone && ! $useDevice) {
            return self::empty();
        }
        $since = U::iso(U::nowMs() - $cfg['windowMinutes'] * 60 * 1000);
        try {
            $rows = [];
            if ($usePhone) {
                $d = $sb->from('order_attempts')->select('id, created_at')->eq('phone', $phone)->gte('created_at', $since)->order('created_at', ['ascending' => true])->limit(100)->get()->data ?? [];
                foreach ($d as $r) {
                    $rows[] = $r + ['matched_by' => 'phone'];
                }
            }
            if ($useDevice) {
                $d = $sb->from('order_attempts')->select('id, created_at')->eq('device_id', $deviceId)->gte('created_at', $since)->order('created_at', ['ascending' => true])->limit(100)->get()->data ?? [];
                foreach ($d as $r) {
                    $rows[] = $r + ['matched_by' => 'device'];
                }
            }
            $seen = [];
            $unique = [];
            foreach ($rows as $r) {
                $k = (string) $r['id'];
                if (isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $unique[] = $r;
            }
            usort($unique, fn ($a, $b) => strcmp((string) $a['created_at'], (string) $b['created_at']));

            $attempts = count($unique);
            $exceeded = $attempts >= $cfg['maxAttempts'];
            $retry = 0;
            if ($exceeded) {
                $oldest = ! empty($unique[0]['created_at']) ? (U::ms($unique[0]['created_at']) ?? U::nowMs()) : U::nowMs();
                $cooldownMs = ($cfg['cooldownMinutes'] > 0 ? $cfg['cooldownMinutes'] : $cfg['windowMinutes']) * 60 * 1000;
                $retry = (int) max(0, ceil(($oldest + $cooldownMs - U::nowMs()) / 1000));
            }
            $hasDevice = false;
            foreach ($unique as $r) {
                if ($r['matched_by'] === 'device') {
                    $hasDevice = true;
                    break;
                }
            }

            return ['attempts' => $attempts, 'exceeded' => $exceeded, 'retry_after_seconds' => $retry, 'degraded' => false,
                'matched_by' => $attempts > 0 ? ($hasDevice ? 'device' : 'phone') : null];
        } catch (\Throwable $e) {
            error_log('velocity lookup failed (failing open): '.$e->getMessage());

            return ['degraded' => true] + self::empty();
        }
    }

    public static function blockMessage(int|float|null $retryAfterSeconds): string
    {
        $minutes = (int) max(1, ceil(($retryAfterSeconds ?: 0) / 60));

        return "অল্প সময়ে অনেকবার অর্ডার করার চেষ্টা হয়েছে। অনুগ্রহ করে {$minutes} মিনিট পর আবার চেষ্টা করুন অথবা আমাদের সাথে যোগাযোগ করুন।";
    }
}
