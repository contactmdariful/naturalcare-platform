<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\CronLog;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of tracking-archival: hourly purge of resolved alerts, old cron logs / retry-queue rows and synthetic test rows (service role only). */
class TrackingArchival extends EdgeFn
{
    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if (! $req->isServiceRole()) {
            return Out::json(['error' => 'Unauthorized'], 401);
        }
        $sb = Sb::admin();
        $started = U::nowMs();
        $cron = CronLog::start($sb, 'tracking-archival');
        $counts = [];
        $errors = [];
        $purge = function (string $label, callable $fn) use (&$counts, &$errors) {
            try {
                $r = $fn();
                if ($r->error) {
                    $errors[] = "{$label}: ".($r->error['message'] ?? '');
                    $counts[$label] = 0;
                } else {
                    $counts[$label] = (int) ($r->count ?? 0);
                }
            } catch (\Throwable $e) {
                $errors[] = "{$label}: ".$e->getMessage();
                $counts[$label] = 0;
            }
        };
        $ago = fn (int $days) => U::iso(U::nowMs() - $days * 86400000);
        $purge('alerts_resolved', fn () => $sb->from('tracking_alerts')->delete(['count' => 'exact'])->eq('resolved', true)->lt('resolved_at', $ago(30))->get());
        $purge('cron_logs', fn () => $sb->from('tracking_cron_logs')->delete(['count' => 'exact'])->lt('created_at', $ago(30))->get());
        $purge('retry_queue', fn () => $sb->from('tracking_event_queue')->delete(['count' => 'exact'])->in('status', ['completed', 'succeeded', 'sent', 'permanently_failed', 'failed'])->lt('updated_at', $ago(14))->get());
        $purge('test_messenger_leads', fn () => $sb->from('messenger_leads')->delete(['count' => 'exact'])->eq('is_test', true)->lt('created_at', $ago(7))->get());
        $purge('test_call_clicks', fn () => $sb->from('call_click_events')->delete(['count' => 'exact'])->eq('is_test', true)->lt('created_at', $ago(7))->get());
        $purge('test_meta_status', fn () => $sb->from('meta_status_events')->delete(['count' => 'exact'])->eq('is_test', true)->lt('created_at', $ago(7))->get());
        CronLog::finish($sb, $cron, $started, ['status' => $errors ? 'partial' : 'success', 'scanned_count' => array_sum($counts), 'fatal_errors' => $errors, 'details' => $counts]);

        return Out::json(['ok' => true, 'duration_ms' => U::nowMs() - $started, 'counts' => U::obj($counts), 'errors' => $errors]);
    }
}
