<?php

namespace App\Edge\Lib;

use App\Edge\Sb;
use App\Edge\U;

/** Port of _shared/resend-queue.ts: enqueue a failed provider send into tracking_event_queue. Never throws. */
class ResendQueue
{
    public static function enqueue(Sb $sb, array $a): void
    {
        try {
            $r = $sb->from('tracking_event_queue')->upsert([[
                'platform' => $a['platform'], 'event_name' => $a['event_name'], 'event_id' => $a['event_id'], 'status' => 'pending', 'attempts' => 1,
                'next_retry_at' => U::iso(U::nowMs() + 60 * 1000), 'last_error' => mb_substr((string) ($a['last_error'] ?? ''), 0, 500),
                'last_response' => $a['last_response'] ?? null, 'payload' => $a['payload'], 'order_id' => $a['order_id'] ?? null, 'actor' => $a['actor'] ?? null,
                'visitor_id' => $a['visitor_id'] ?? null, 'session_id' => $a['session_id'] ?? null,
            ]], ['onConflict' => 'platform,event_id', 'ignoreDuplicates' => true])->get();
            if ($r->error) {
                error_log('[resend-queue] enqueueRetry error: '.($r->error['message'] ?? ''));
            }
        } catch (\Throwable $e) {
            error_log('[resend-queue] enqueueRetry failed: '.$e->getMessage());
        }
    }
}
