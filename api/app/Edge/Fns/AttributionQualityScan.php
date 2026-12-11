<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\CronLog;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of attribution-quality-scan: scans tracking / attribution anomalies into tracking_alerts (service role only). */
class AttributionQualityScan extends EdgeFn
{
    private function emit(Sb $admin, array $a): bool
    {
        $since = U::iso(U::nowMs() - 2 * 3600000);
        // tracking_alerts uses is_resolved (the original filtered on a non-existent `resolved` column)
        $ex = $admin->from('tracking_alerts')->select('id')->eq('kind', $a['kind'])->eq('is_resolved', false)->gte('created_at', $since)->limit(1)->get()->data ?? null;
        if ($ex) {
            return false;
        }

        return ! $admin->from('tracking_alerts')->insert([['kind' => $a['kind'], 'severity' => $a['severity'], 'message' => $a['message'], 'details' => U::obj($a['details'] ?? [])]])->get()->error;
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if (! $req->isServiceRole()) {
            return Out::json(['error' => 'Unauthorized'], 401);
        }
        $admin = Sb::admin();
        $start = U::nowMs();
        $logId = CronLog::start($admin, 'attribution-quality-scan');
        $fatal = [];
        $written = 0;
        $scanned = 0;
        try {
            $now = U::nowMs();
            $s24 = U::iso($now - 86400000);
            $s1 = U::iso($now - 3600000);
            $alerts = [];

            $un = (int) ($admin->from('orders')->select('id', ['count' => 'exact', 'head' => true])->gte('created_at', $s24)->is('source_type', null)->eq('is_deleted', false)->eq('is_test', false)->get()->count ?? 0);
            $scanned += $un;
            if ($un >= 5) {
                $alerts[] = ['kind' => 'unattributed_spike', 'severity' => $un > 25 ? 'critical' : 'warn', 'message' => "{$un} unattributed purchases in last 24h", 'details' => ['count' => $un, 'window' => '24h']];
            }
            $weak = (int) ($admin->from('orders')->select('id', ['count' => 'exact', 'head' => true])->gte('created_at', $s24)->eq('attribution_confidence', 'weak')->eq('is_deleted', false)->eq('is_test', false)->get()->count ?? 0);
            if ($weak >= 10) {
                $alerts[] = ['kind' => 'weak_emq_cluster', 'severity' => 'warn', 'message' => "{$weak} weak-confidence orders in last 24h", 'details' => ['count' => $weak, 'window' => '24h']];
            }
            $meta = $admin->from('meta_status_events')->select('status')->gte('created_at', $s1)->get()->data ?? [];
            $mt = count($meta);
            $mf = count(array_filter($meta, fn ($e) => ! in_array($e['status'] ?? null, ['sent', 'success'], true)));
            if ($mt >= 10 && $mf / $mt > 0.1) {
                $alerts[] = ['kind' => 'meta_failure_spike', 'severity' => $mf / $mt > 0.3 ? 'critical' : 'warn', 'message' => 'Meta CAPI failure rate '.round(($mf / $mt) * 100).'% (1h)', 'details' => ['total' => $mt, 'failed' => $mf]];
            }
            $seen = [];
            foreach ($admin->from('meta_status_events')->select('event_id,order_id,event_name')->gte('created_at', $s24)->eq('event_name', 'Purchase')->get()->data ?? [] as $e) {
                if (! empty($e['event_id'])) {
                    $seen[$e['event_id']] = ($seen[$e['event_id']] ?? 0) + 1;
                }
            }
            $dup = count(array_filter($seen, fn ($c) => $c > 1));
            if ($dup > 0) {
                $alerts[] = ['kind' => 'duplicate_event_ids', 'severity' => 'critical', 'message' => "{$dup} duplicate Meta Purchase event_ids (24h)", 'details' => ['duplicates' => $dup]];
            }
            $queued = (int) ($admin->from('tracking_event_queue')->select('id', ['count' => 'exact', 'head' => true])->eq('status', 'pending')->get()->count ?? 0);
            if ($queued > 500) {
                $alerts[] = ['kind' => 'retry_queue_backlog', 'severity' => 'warn', 'message' => "{$queued} events queued for retry", 'details' => ['queued' => $queued]];
            }
            $recent = $admin->from('tracking_cron_logs')->select('started_at')->eq('function_name', 'attribution-recovery')->gte('started_at', U::iso($now - 3600000))->limit(1)->get()->data ?? null;
            if (! $recent) {
                $alerts[] = ['kind' => 'missing_recovery_cron', 'severity' => 'warn', 'message' => 'attribution-recovery has not run in the last 60 minutes', 'details' => []];
            }
            $last = ($admin->from('tracking_cron_logs')->select('status,fatal_errors')->eq('function_name', 'attribution-recovery')->order('started_at', ['ascending' => false])->limit(1)->get()->data ?? [])[0] ?? null;
            if (($last['status'] ?? null) === 'failed') {
                $alerts[] = ['kind' => 'recovery_engine_crash', 'severity' => 'critical', 'message' => 'Last attribution-recovery run failed', 'details' => ['errors' => $last['fatal_errors'] ?? null]];
            }
            foreach ($alerts as $a) {
                if ($this->emit($admin, $a)) {
                    $written++;
                }
            }
            CronLog::finish($admin, $logId, $start, ['scanned_count' => $scanned, 'recovered_count' => $written, 'details' => ['alerts_evaluated' => count($alerts), 'alerts_written' => $written], 'status' => 'success']);

            return Out::json(['scanned_at' => U::iso(), 'alerts_evaluated' => count($alerts), 'alerts_written' => $written, 'alerts' => $alerts]);
        } catch (\Throwable $e) {
            $fatal[] = ['error' => $e->getMessage()];
            CronLog::finish($admin, $logId, $start, ['scanned_count' => $scanned, 'failed_count' => 1, 'fatal_errors' => $fatal, 'status' => 'failed']);

            return Out::json(['error' => $e->getMessage()], 500);
        }
    }
}
