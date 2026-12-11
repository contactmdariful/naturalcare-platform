<?php

namespace App\Edge\Lib;

use App\Edge\Sb;

/** Port of _shared/pathao-status.ts: courier status normaliser + overwrite guard + apply_courier_event wrapper. */
class PathaoStatus
{
    private const MAP = [
        'delivered' => 'delivered', 'partial delivery' => 'partial_delivered', 'partial_delivered' => 'partial_delivered', 'partial_delivered_approval_pending' => 'partial_delivered',
        'delivered_approval_pending' => 'delivered', 'delivery completed' => 'delivered', 'completed' => 'delivered', 'successful' => 'delivered', 'success' => 'delivered',
        'parcel_delivered' => 'delivered', 'parcel delivered' => 'delivered',
        'returned' => 'returned', 'return' => 'returned', 'return in transit' => 'returned', 'returned to merchant' => 'returned', 'return to merchant' => 'returned',
        'partial return' => 'partial_delivered', 'partial_return' => 'partial_delivered', 'delivery_failed' => 'returned',
        'cancelled' => 'cancelled', 'canceled' => 'cancelled', 'cancel' => 'cancelled', 'rejected' => 'cancelled', 'cancelled_approval_pending' => 'cancelled',
        'picked' => 'shipped', 'picked up' => 'shipped', 'pickup' => 'shipped', 'in transit' => 'shipped', 'in_transit' => 'shipped', 'on the way' => 'shipped',
        'out for delivery' => 'shipped', 'assigned for delivery' => 'shipped', 'received at last mile hub' => 'shipped', 'at the sorting hub' => 'shipped', 'at sorting hub' => 'shipped',
        'unknown_approval_pending' => 'shipped',
        'pending' => 'pending', 'pickup requested' => 'pending', 'assigned for pickup' => 'pending', 'in_review' => 'pending',
        'hold' => 'hold', 'on hold' => 'hold',
        'failed' => 'failed', 'failed delivery' => 'failed', 'delivery failed' => 'failed',
    ];

    private const TERMINAL = ['delivered', 'returned', 'cancelled'];

    public static function normalize(mixed $raw): string
    {
        if (! $raw) {
            return 'unknown';
        }

        return self::MAP[mb_strtolower(trim((string) $raw))] ?? 'unknown';
    }

    public static function toInternal(string $normalized, ?string $current): ?string
    {
        return match ($normalized) {
            'delivered' => 'delivered', 'partial_delivered' => 'partial_delivered', 'returned' => 'returned', 'cancelled' => 'cancelled', 'shipped' => 'shipped',
            'failed', 'hold' => $current === 'shipped' ? null : 'shipped',
            default => null,
        };
    }

    public static function shouldOverwrite(?string $current, ?string $new, bool $locked, array $settings = []): bool
    {
        if (! $new) {
            return false;
        }
        if (($settings['webhookAutoUpdate'] ?? null) === false) {
            return false;
        }
        if ($current === $new) {
            return false;
        }
        if ($current && in_array($current, self::TERMINAL, true) && ! in_array($new, self::TERMINAL, true)) {
            return false;
        }
        if ($locked && ($settings['webhookRespectLock'] ?? null) !== false) {
            return $new === 'delivered' || $new === 'returned';
        }

        return true;
    }

    public static function isTerminal(?string $s): bool
    {
        return $s !== null && in_array($s, self::TERMINAL, true);
    }

    /** apply_courier_event RPC; throws on error like the original. @return array<string,mixed> */
    public static function apply(Sb $sb, array $a): array
    {
        $r = $sb->rpc('apply_courier_event', ['_order_id' => $a['orderId'], '_consignment_id' => $a['consignmentId'] ?? null, '_internal_status' => $a['internalStatus'],
            '_raw_status' => $a['rawStatus'] ?? null, '_provider' => $a['provider'], '_source' => $a['source']]);
        if ($r->error) {
            throw new \RuntimeException($r->error['message'] ?? 'apply_courier_event failed');
        }

        return is_array($r->data) ? $r->data : ['applied' => false];
    }
}
