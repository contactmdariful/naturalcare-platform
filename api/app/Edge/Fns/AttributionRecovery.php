<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Lib\CronLog;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of attribution-recovery: retroactively repairs unattributed / weak-confidence orders (admin or service role). */
class AttributionRecovery extends EdgeFn
{
    private static function phone(string $raw): string
    {
        $d = (string) preg_replace('/\D/', '', $raw);
        if ($d === '') {
            return '';
        }
        if (str_starts_with($d, '880') && strlen($d) === 13) {
            return $d;
        }
        if (str_starts_with($d, '0') && strlen($d) === 11) {
            return '880'.substr($d, 1);
        }
        if (strlen($d) === 10) {
            return '880'.$d;
        }

        return $d;
    }

    private static function m(array $r, string $type, string $platform, string $method, string $conf): array
    {
        return ['source_type' => $type, 'source_platform' => $platform, 'source_campaign' => $r['campaign_name'] ?? null, 'source_session_id' => $r['session_id'] ?? null, 'landing_page_slug' => $r['landing_page_slug'] ?? null,
            'fbp' => $r['fbp'] ?? null, 'fbc' => $r['fbc'] ?? null, 'fbclid' => $r['fbclid'] ?? null, 'ttclid' => $r['ttclid'] ?? null, 'match_method' => $method, 'confidence' => $conf];
    }

    private function matchForOrder(Sb $admin, array $order): array
    {
        $phone = self::phone((string) ($order['customer_phone'] ?? ''));
        $md = is_array($order['metadata'] ?? null) ? $order['metadata'] : [];
        $sid = ($order['source_session_id'] ?? null) ?: ($md['session_id'] ?? null);
        $now = U::nowMs();
        $s24 = U::iso($now - 86400000);
        $s7 = U::iso($now - 7 * 86400000);
        $s30 = U::iso($now - 30 * 86400000);
        $empty = ['source_type' => ($order['source_type'] ?? null) ?: 'manual_admin', 'source_platform' => 'unknown', 'source_campaign' => null, 'source_session_id' => null, 'landing_page_slug' => null,
            'fbp' => null, 'fbc' => null, 'fbclid' => null, 'ttclid' => null, 'match_method' => 'none', 'confidence' => 'none'];
        $first = fn ($q) => ($q->get()->data ?? [])[0] ?? null;
        $msgType = fn (array $r) => ($r['source_platform'] ?? null) === 'whatsapp' ? 'whatsapp' : 'messenger';
        $callPlat = fn (array $r) => ($r['source_platform'] ?? null) ?: (! empty($r['fbclid']) ? 'facebook' : 'direct');

        if ($sid) {
            if ($r = $first($admin->from('messenger_leads')->select('*')->eq('session_id', $sid)->order('created_at', ['ascending' => false])->limit(1))) {
                return self::m($r, $msgType($r), ($r['source_platform'] ?? null) ?: 'facebook', 'session', 'high');
            }
            if ($r = $first($admin->from('call_click_events')->select('*')->eq('session_id', $sid)->order('created_at', ['ascending' => false])->limit(1))) {
                return self::m($r, 'phone_call', $callPlat($r), 'session', 'high');
            }
        }
        if ($phone !== '') {
            if ($r = $first($admin->from('call_click_events')->select('*')->eq('phone', $phone)->gte('created_at', $s24)->order('created_at', ['ascending' => false])->limit(1))) {
                return self::m($r, 'phone_call', $callPlat($r), 'call_session', 'high');
            }
            if ($r = $first($admin->from('messenger_leads')->select('*')->eq('phone', $phone)->gte('created_at', $s7)->order('created_at', ['ascending' => false])->limit(1))) {
                return self::m($r, $msgType($r), ($r['source_platform'] ?? null) ?: 'facebook', 'messenger', 'medium');
            }
            $prior = $first($admin->from('orders')->select('id,source_platform,source_campaign')->eq('customer_phone', preg_replace('/^880/', '0', $phone))->eq('status', 'delivered')
                ->gte('created_at', $s30)->neq('id', $order['id'])->order('created_at', ['ascending' => false])->limit(1));
            if ($prior) {
                return ['source_type' => 'repeat_customer', 'source_platform' => ($prior['source_platform'] ?? null) ?: 'direct', 'source_campaign' => $prior['source_campaign'] ?? null, 'match_method' => 'repeat', 'confidence' => 'medium'] + $empty;
            }
        }

        return $empty;
    }

    private function repairOne(Sb $admin, array $order): array
    {
        $conf = $order['attribution_confidence'] ?? null;
        $hasSource = U::t($order['source_type'] ?? null);
        if ($conf === 'high' && $hasSource) {
            return ['order_id' => $order['id'], 'skipped_reason' => 'already_high_confidence'];
        }
        if (! (! $hasSource || $conf === null || $conf === 'none' || $conf === 'weak')) {
            return ['order_id' => $order['id'], 'skipped_reason' => 'confidence_not_recoverable'];
        }
        if (! $admin->rpc('try_lock_order', ['_order_id' => $order['id']])->data) {
            return ['order_id' => $order['id'], 'skipped_reason' => 'lock_unavailable'];
        }
        $m = $this->matchForOrder($admin, $order);
        if ($m['confidence'] === 'none') {
            return ['order_id' => $order['id'], 'skipped_reason' => 'no_match'];
        }
        $u = ['source_type' => $m['source_type'], 'source_platform' => $m['source_platform'], 'source_campaign' => $m['source_campaign'], 'source_session_id' => $m['source_session_id'],
            'attribution_confidence' => $m['confidence'], 'attribution_match_method' => $m['match_method'], 'recovered_attribution' => true, 'recovery_method' => $m['match_method'],
            'recovery_confidence' => $m['confidence'], 'recovered_at' => U::iso()];
        if (empty($order['fbp']) && ! empty($m['fbp'])) {
            $u['fbp'] = $m['fbp'];
        }
        if (empty($order['fbc']) && ! empty($m['fbc'])) {
            $u['fbc'] = $m['fbc'];
        }
        $e = $admin->from('orders')->update($u)->eq('id', $order['id'])->get()->error;
        if ($e) {
            return ['order_id' => $order['id'], 'error' => $e['message'] ?? ''];
        }

        return ['order_id' => $order['id'], 'updated' => true, 'match_method' => $m['match_method'], 'confidence' => $m['confidence']];
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'method_not_allowed'], 405);
        }
        try {
            $admin = Sb::admin();
            if (! $req->isServiceRole()) {
                if (! str_starts_with((string) $req->header('authorization'), 'Bearer ')) {
                    return Out::json(['error' => 'unauthorized'], 401);
                }
                $u = (new AuthAdmin)->getUser($req->bearer());
                $uid = $u['data']['user']['id'] ?? null;
                if ($u['error'] || ! $uid) {
                    return Out::json(['error' => 'unauthorized'], 401);
                }
                if (! $admin->rpc('is_admin', ['_user_id' => $uid])->data) {
                    return Out::json(['error' => 'forbidden'], 403);
                }
            }
            $body = $req->validJson() && is_array($j = $req->json()) ? $j : [];
            if (! empty($body['batch'])) {
                $start = U::nowMs();
                $logId = CronLog::start($admin, 'attribution-recovery');
                $scanned = 0;
                $updated = 0;
                $failed = 0;
                $fatal = [];
                try {
                    $limit = min((int) ($body['limit'] ?? 0) ?: 100, 200);
                    $r = $admin->from('orders')->select('*')->or('attribution_confidence.is.null,attribution_confidence.eq.none,attribution_confidence.eq.weak')->eq('recovered_attribution', false)
                        ->eq('is_deleted', false)->gte('created_at', U::iso($start - 30 * 86400000))->order('created_at', ['ascending' => false])->limit($limit)->get();
                    if ($r->error) {
                        $fatal[] = ['stage' => 'fetch', 'error' => $r->error['message'] ?? ''];
                    }
                    $orders = $r->data ?? [];
                    $scanned = count($orders);
                    $results = [];
                    foreach ($orders as $o) {
                        try {
                            $x = $this->repairOne($admin, $o);
                            if (! empty($x['updated'])) {
                                $updated++;
                            }
                            if (! empty($x['error'])) {
                                $failed++;
                            }
                            $results[] = $x;
                        } catch (\Throwable $e) {
                            $failed++;
                            $fatal[] = ['order_id' => $o['id'], 'error' => $e->getMessage()];
                        }
                    }
                    CronLog::finish($admin, $logId, $start, ['scanned_count' => $scanned, 'recovered_count' => $updated, 'failed_count' => $failed, 'fatal_errors' => $fatal, 'status' => $fatal ? 'partial' : 'success']);

                    return Out::json(['scanned' => $scanned, 'updated' => $updated, 'failed' => $failed, 'results' => $results]);
                } catch (\Throwable $e) {
                    $fatal[] = ['stage' => 'outer', 'error' => $e->getMessage()];
                    CronLog::finish($admin, $logId, $start, ['scanned_count' => $scanned, 'recovered_count' => $updated, 'failed_count' => $failed, 'fatal_errors' => $fatal, 'status' => 'failed']);

                    return Out::json(['error' => $e->getMessage()], 500);
                }
            }
            $orderId = $body['order_id'] ?? null;
            if (! U::t($orderId)) {
                return Out::json(['error' => 'order_id_required'], 400);
            }
            $order = $admin->from('orders')->select('*')->eq('id', $orderId)->maybeSingle()->data ?? null;
            if (! $order) {
                return Out::json(['error' => 'order_not_found'], 404);
            }

            return Out::json($this->repairOne($admin, $order));
        } catch (\Throwable $e) {
            error_log('attribution-recovery fatal: '.$e->getMessage());

            return Out::json(['error' => $e->getMessage() ?: 'internal_error'], 500);
        }
    }
}
