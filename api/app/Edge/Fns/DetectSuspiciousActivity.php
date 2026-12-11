<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of detect-suspicious-activity: scans recent orders / payments / checkouts and upserts deduped rows into security_alerts (service role only). */
class DetectSuspiciousActivity extends EdgeFn
{
    /** @return array<string,list<array>> */
    private static function group(array $rows, string $key): array
    {
        $g = [];
        foreach ($rows as $r) {
            if (! U::t($r[$key] ?? null)) {
                continue;
            }
            $g[(string) $r[$key]][] = $r;
        }

        return $g;
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if (! $req->isServiceRole()) {
            return Out::json(['error' => 'Unauthorized'], 401);
        }
        $sb = Sb::admin();
        $alerts = [];
        $nowMs = U::nowMs();
        $since24 = U::iso($nowMs - 86400000);
        $since1 = U::iso($nowMs - 3600000);
        $dayKey = substr(U::iso(), 0, 10);
        $hourKey = substr(U::iso(), 0, 13);
        try {
            $cancelled = $sb->from('orders')->select('customer_phone, customer_name, id, status, created_at')->eq('status', 'cancelled')->gte('created_at', $since24)->limit(1000)->get()->data ?? [];
            foreach (self::group($cancelled, 'customer_phone') as $phone => $list) {
                if (count($list) >= 3) {
                    $alerts[] = ['alert_type' => 'repeated_cancellations', 'severity' => count($list) >= 5 ? 'high' : 'medium', 'title' => "Repeated cancellations: {$phone}", 'description' => count($list).' orders cancelled in last 24h',
                        'entity_type' => 'phone', 'entity_value' => $phone, 'details' => ['count' => count($list), 'customer_name' => $list[0]['customer_name'], 'order_ids' => array_column($list, 'id')], 'dedupe_key' => "repeated_cancellations:{$phone}:{$dayKey}"];
                }
            }

            $blocked = $sb->from('customers')->select('phone, name')->eq('is_blocked', true)->limit(2000)->get()->data ?? [];
            $blockedPhones = array_flip(array_filter(array_column($blocked, 'phone')));
            $recent = $sb->from('orders')->select('id, order_number, customer_phone, ip_address, device_id, created_at')->gte('created_at', $since24)->limit(1000)->get()->data;
            if ($recent !== null) {
                foreach ($recent as $o) {
                    if (U::t($o['customer_phone'] ?? null) && isset($blockedPhones[$o['customer_phone']])) {
                        $alerts[] = ['alert_type' => 'blocked_entity_order', 'severity' => 'high', 'title' => "Blocked phone placed order: {$o['customer_phone']}", 'description' => "Order {$o['order_number']} from blocked phone",
                            'entity_type' => 'phone', 'entity_value' => $o['customer_phone'], 'details' => ['order_id' => $o['id'], 'order_number' => $o['order_number'], 'ip' => $o['ip_address'], 'device_id' => $o['device_id']], 'dedupe_key' => "blocked_entity_order:{$o['id']}"];
                    }
                }
                $sinceTs = strtotime($since1);
                $inHour = array_filter($recent, fn ($o) => (strtotime((string) $o['created_at']) ?: 0) >= $sinceTs);
                foreach (self::group($inHour, 'ip_address') as $ip => $list) {
                    if (count($list) >= 5) {
                        $alerts[] = ['alert_type' => 'ip_burst_orders', 'severity' => count($list) >= 10 ? 'critical' : 'high', 'title' => "IP burst: {$ip}", 'description' => count($list).' orders in last hour from same IP',
                            'entity_type' => 'ip', 'entity_value' => $ip, 'details' => ['count' => count($list), 'order_ids' => array_column($list, 'id')], 'dedupe_key' => "ip_burst_orders:{$ip}:{$hourKey}"];
                    }
                }
            }

            $failed = $sb->from('orders')->select('id, order_number, customer_phone, advance_payment_status, created_at')->eq('advance_payment_status', 'failed')->gte('created_at', $since24)->limit(1000)->get()->data ?? [];
            foreach (self::group($failed, 'customer_phone') as $phone => $list) {
                if (count($list) >= 2) {
                    $alerts[] = ['alert_type' => 'repeated_payment_failures', 'severity' => count($list) >= 4 ? 'high' : 'medium', 'title' => "Repeated payment failures: {$phone}", 'description' => count($list).' failed advance payments in 24h',
                        'entity_type' => 'phone', 'entity_value' => $phone, 'details' => ['count' => count($list), 'order_ids' => array_column($list, 'id')], 'dedupe_key' => "repeated_payment_failures:{$phone}:{$dayKey}"];
                }
            }

            $abandons = $sb->from('abandoned_checkouts')->select('phone, id, created_at, recovered')->eq('recovered', false)->gte('created_at', $since24)->limit(2000)->get()->data ?? [];
            foreach (self::group($abandons, 'phone') as $phone => $list) {
                if (count($list) >= 4) {
                    $alerts[] = ['alert_type' => 'repeated_abandoned_checkouts', 'severity' => 'low', 'title' => "Repeated checkout abandonment: {$phone}", 'description' => count($list).' abandoned checkouts in 24h',
                        'entity_type' => 'phone', 'entity_value' => $phone, 'details' => ['count' => count($list)], 'dedupe_key' => "repeated_abandoned_checkouts:{$phone}:{$dayKey}"];
                }
            }

            $inserted = 0;
            if ($alerts) {
                $r = $sb->from('security_alerts')->upsert($alerts, ['onConflict' => 'dedupe_key', 'ignoreDuplicates' => true])->select('id')->get();
                if ($r->error) {
                    throw new \RuntimeException(json_encode($r->error, Out::JSON_FLAGS));
                }
                $inserted = count($r->data ?? []);
            }

            return Out::json(['ok' => true, 'scanned_at' => U::iso($nowMs), 'candidates' => count($alerts), 'inserted' => $inserted]);
        } catch (\Throwable $e) {
            error_log('detect-suspicious-activity error '.$e->getMessage());

            return Out::json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }
}
