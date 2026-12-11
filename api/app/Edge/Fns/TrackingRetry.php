<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Lib\CronLog;
use App\Edge\Lib\Tracking;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of tracking-retry: drains tracking_event_queue with exponential backoff (service role, or an admin's manual "Retry now"). */
class TrackingRetry extends EdgeFn
{
    private static function msg(mixed $v): ?string
    {
        return is_scalar($v) ? (string) $v : null;
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        $sb = Sb::admin();
        $authorized = $req->isServiceRole();
        $tok = $req->bearer();
        if (! $authorized && $tok !== '') {
            $uid = (new AuthAdmin)->getUser($tok)['data']['user']['id'] ?? null;
            if ($uid) {
                $authorized = (bool) $sb->rpc('is_admin', ['_user_id' => $uid])->data;
            }
        }
        if (! $authorized) {
            return Out::json(['error' => 'Unauthorized'], 401);
        }
        $force = false;
        if ($req->method === 'POST' && $req->validJson() && is_array($b = $req->json())) {
            $force = ! empty($b['force']);
        }
        if ($force) {
            $sb->from('tracking_event_queue')->update(['status' => 'pending', 'next_retry_at' => U::iso()])->eq('status', 'failed')->get();
        }
        $sb->from('tracking_event_queue')->update(['status' => 'pending', 'locked_at' => null])->eq('status', 'retrying')->lt('locked_at', U::iso(U::nowMs() - 600000))->get();

        $dueR = $sb->from('tracking_event_queue')->select('*')->eq('status', 'pending')->lte('next_retry_at', U::iso())->order('next_retry_at', ['ascending' => true])->limit($force ? 100 : 25)->get();
        if ($dueR->error) {
            return Out::json(['error' => $dueR->error['message'] ?? ''], 500);
        }
        $due = $dueR->data ?? [];
        $results = [];
        $sum = ['scanned' => count($due), 'attempted' => 0, 'succeeded' => 0, 'deferred' => 0, 'gave_up' => 0, 'errored' => 0];
        $logStart = U::nowMs();
        $logId = CronLog::start($sb, 'tracking-retry');

        foreach ($due as $row) {
            $attempt = (int) ($row['attempts'] ?? 0) + 1;
            $max = (int) (($row['max_attempts'] ?? null) ?: 5);
            if ($attempt > $max) {
                $sb->from('tracking_event_queue')->update(['status' => 'failed'])->eq('id', $row['id'])->get();
                $results[] = ['id' => $row['id'], 'status' => 'gave_up'];
                $sum['gave_up']++;

                continue;
            }
            $claimed = $sb->from('tracking_event_queue')->update(['status' => 'retrying', 'attempts' => $attempt, 'locked_at' => U::iso()])->eq('id', $row['id'])->eq('status', 'pending')->select('id')->get()->data ?? [];
            if (! $claimed) {
                continue;
            }
            $sum['attempted']++;
            $fn = ['meta' => 'meta-capi', 'tiktok' => 'tiktok-events-api', 'ga4' => 'ga4-mp'][$row['platform'] ?? ''] ?? null;
            if (! $fn) {
                $sb->from('tracking_event_queue')->update(['status' => 'failed', 'last_error' => "unknown platform {$row['platform']}"])->eq('id', $row['id'])->get();
                $sum['gave_up']++;

                continue;
            }
            try {
                $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
                $ev = $payload['event_name'] ?? null;
                if ($ev && Tracking::isMonetary((string) $ev)) {
                    foreach (['custom_data', 'properties'] as $bag) {
                        if (! empty($payload[$bag]) && is_array($payload[$bag])) {
                            $v = Tracking::safeNumericValue($payload[$bag]['value'] ?? null);
                            if ($v !== null) {
                                $payload[$bag]['value'] = $v;
                                if (empty($payload[$bag]['currency'])) {
                                    $payload[$bag]['currency'] = 'BDT';
                                }
                            }
                        }
                    }
                }
                $payload['_attempt'] = $attempt;
                $r = Registry::invoke($fn, $payload);
                $resp = $r->data;
                $ok = ! $r->error && $resp !== null && ! (is_array($resp) && ($resp['success'] ?? null) === false);
                if (! $ok) {
                    $back = (int) min(300000 * pow(2, $attempt - 1), 21600000);
                    $err = ($r->error['message'] ?? null) ?: (self::msg(is_array($resp) ? ($resp['error'] ?? null) : null) ?: (self::msg($resp['meta_response']['error']['message'] ?? null) ?: 'retry failed'));
                    $sb->from('tracking_event_queue')->update(['status' => $attempt >= $max ? 'failed' : 'pending', 'last_error' => $err, 'last_response' => $resp, 'next_retry_at' => U::iso(U::nowMs() + $back)])->eq('id', $row['id'])->get();
                    $results[] = ['id' => $row['id'], 'platform' => $row['platform'], 'status' => 'retry_failed', 'next_in_min' => (int) round($back / 60000)];
                    $attempt >= $max ? $sum['gave_up']++ : $sum['deferred']++;
                } else {
                    $sb->from('tracking_event_queue')->update(['status' => 'success', 'last_response' => $resp])->eq('id', $row['id'])->get();
                    $results[] = ['id' => $row['id'], 'platform' => $row['platform'], 'status' => 'success'];
                    $sum['succeeded']++;
                }
            } catch (\Throwable $e) {
                $sb->from('tracking_event_queue')->update(['status' => 'pending', 'last_error' => $e->getMessage()])->eq('id', $row['id'])->get();
                $results[] = ['id' => $row['id'], 'status' => 'error', 'error' => $e->getMessage()];
                $sum['errored']++;
            }
        }
        CronLog::finish($sb, $logId, $logStart, ['scanned_count' => $sum['scanned'], 'retry_count' => $sum['attempted'], 'recovered_count' => $sum['succeeded'], 'failed_count' => $sum['gave_up'] + $sum['errored'],
            'details' => ['deferred' => $sum['deferred'], 'force' => $force], 'status' => ($sum['gave_up'] + $sum['errored']) > 0 ? 'partial' : 'success']);

        return Out::json(['summary' => $sum, 'processed' => count($results), 'results' => $results]);
    }
}
