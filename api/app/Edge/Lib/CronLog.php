<?php

namespace App\Edge\Lib;

use App\Edge\Sb;
use App\Edge\U;

/** Port of _shared/cron-log.ts (tracking_cron_logs summary rows; never throws). */
class CronLog
{
    public static function start(Sb $sb, string $fn): ?string
    {
        try {
            return $sb->from('tracking_cron_logs')->insert([['function_name' => $fn, 'status' => 'running']])->select('id')->single()->data['id'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string,mixed> $s */
    public static function finish(Sb $sb, ?string $id, int $startedMs, array $s): void
    {
        if (! $id) {
            return;
        }
        try {
            $sb->from('tracking_cron_logs')->update(['finished_at' => U::iso(), 'duration_ms' => U::nowMs() - $startedMs, 'scanned_count' => $s['scanned_count'] ?? 0,
                'recovered_count' => $s['recovered_count'] ?? 0, 'retry_count' => $s['retry_count'] ?? 0, 'failed_count' => $s['failed_count'] ?? 0, 'fatal_errors' => $s['fatal_errors'] ?? [],
                'details' => U::obj($s['details'] ?? []), 'status' => $s['status'] ?? (! empty($s['failed_count']) ? 'partial' : 'success')])->eq('id', $id)->get();
        } catch (\Throwable) {
        }
    }
}
