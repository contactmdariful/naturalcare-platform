<?php

namespace App\Edge\Lib;

use App\Edge\Registry;
use App\Edge\Sb;
use App\Edge\U;

/** Port of _shared/delivered-fanout.ts: CompleteDelivery to Meta CAPI + TikTok + GA4 MP, queueing failures for tracking-retry. */
class DeliveredFanout
{
    private static function queue(Sb $sb, string $platform, string $event, string $eventId, array $payload, string $orderId, string $err, mixed $resp): void
    {
        try {
            $sb->from('tracking_event_queue')->insert([['platform' => $platform, 'event_name' => $event, 'event_id' => $eventId, 'status' => 'pending', 'attempts' => 1,
                'next_retry_at' => U::iso(U::nowMs() + 5 * 60 * 1000), 'last_error' => $err, 'last_response' => $resp, 'payload' => $payload, 'order_id' => $orderId]])->get();
        } catch (\Throwable $e) {
            error_log('[delivered-fanout] queueRetry failed '.$e->getMessage());
        }
    }

    /** @param array<string,mixed> $o */
    public static function fire(Sb $sb, array $o): void
    {
        $id = $o['id'];
        $eventId = "del_{$id}";
        $value = Tracking::safeNumericValue($o['total'] ?? null) ?? 0;
        $attr = is_array($o['attribution_data'] ?? null) ? $o['attribution_data'] : [];
        $f = fn (array $a) => array_filter($a, fn ($v) => $v !== null);
        $meta = ['event_name' => 'CompleteDelivery', 'event_id' => $eventId, 'event_source_url' => is_string($attr['event_source_url'] ?? null) ? $attr['event_source_url'] : null,
            'user_data' => $f(['ph' => $o['customer_phone'] ?? null, 'em' => $o['customer_email'] ?? null, 'fn' => $o['customer_name'] ?? null, 'fbp' => $o['fbp'] ?? null, 'fbc' => $o['fbc'] ?? null,
                'external_id' => $o['external_id'] ?? $id]),
            'custom_data' => $f(['order_id' => $id, 'order_number' => $o['order_number'] ?? null, 'value' => $value, 'currency' => 'BDT']), '_source' => 'courier_webhook'];
        $meta = $f($meta);
        $tt = ['event_name' => 'CompleteDelivery', 'event_id' => $eventId, 'user_data' => $f(['phone' => $o['customer_phone'] ?? null, 'email' => $o['customer_email'] ?? null, 'external_id' => $o['external_id'] ?? $id]),
            'custom_data' => ['order_id' => $id, 'value' => $value, 'currency' => 'BDT'], '_source' => 'courier_webhook'];
        $clientId = is_string($attr['ga_client_id'] ?? null) && $attr['ga_client_id'] ? $attr['ga_client_id'] : "del.{$id}";
        $ga4 = ['event_name' => 'purchase_delivered', 'event_id' => $eventId, 'client_id' => $clientId,
            'user_data' => $f(['phone' => $o['customer_phone'] ?? null, 'email' => $o['customer_email'] ?? null, 'name' => $o['customer_name'] ?? null]),
            'params' => ['transaction_id' => ($o['order_number'] ?? null) ?? $id, 'value' => $value, 'currency' => 'BDT']];

        foreach ([['meta', 'meta-capi', 'CompleteDelivery', $meta], ['tiktok', 'tiktok-events-api', 'CompleteDelivery', $tt], ['ga4', 'ga4-mp', 'purchase_delivered', $ga4]] as [$platform, $fn, $event, $payload]) {
            try {
                $r = Registry::invoke($fn, $payload);
                if ($r->error || $r->status >= 400) {
                    self::queue($sb, $platform, $event, $eventId, $payload, $id, 'HTTP '.$r->status, $r->error['context'] ?? null);
                }
            } catch (\Throwable $e) {
                self::queue($sb, $platform, $event, $eventId, $payload, $id, $e->getMessage(), null);
            }
        }
    }
}
