<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\Sms;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of admin-alert: SMS fan-out to admins for high-risk orders, webhook failure spikes and tracking retry queue depth (service role only). */
class AdminAlert extends EdgeFn
{
    private const WEBHOOK_FAILURE_THRESHOLD = 5;

    private const RETRY_QUEUE_DEPTH_THRESHOLD = 20;

    private const WINDOW_MINUTES = 15;

    private array $summary = ['high_risk' => 0, 'webhook_failures' => 0, 'queue_depth' => 0, 'sms_sent' => 0, 'sms_failed' => 0, 'dedup_skipped' => 0];

    private function fanout(Sb $sb, array $cfg, string $since, string $type, string $dedupe, string $title, string $body, string $severity, ?string $entityType, ?string $entityValue, array $details): void
    {
        $ex = $sb->from('security_alerts')->select('id')->eq('dedupe_key', $dedupe)->gte('created_at', $since)->maybeSingle()->data ?? null;
        if ($ex) {
            $this->summary['dedup_skipped']++;

            return;
        }
        $sb->from('security_alerts')->insert([['alert_type' => $type, 'severity' => $severity, 'title' => $title, 'description' => $body, 'dedupe_key' => $dedupe,
            'entity_type' => $entityType, 'entity_value' => $entityValue, 'details' => $details ?: new \stdClass, 'status' => 'new']])->get();
        if (! $cfg['enabled'] || ! $cfg['api_key'] || ! $cfg['sender'] || ! $cfg['phones']) {
            return;
        }
        foreach ($cfg['phones'] as $phone) {
            $r = Sms::send($phone, $body, $cfg['api_key'], $cfg['sender']);
            $sb->from('sms_logs')->insert([['phone' => $phone, 'phone_number' => $phone, 'message' => $body, 'status' => $r['success'] ? 'sent' : 'failed', 'type' => 'admin_alert', 'template' => $type,
                'provider' => 'bulksmsbd', 'provider_response' => $r['response'], 'error_message' => $r['error'], 'sent_at' => $r['success'] ? U::iso() : null]])->get();
            $r['success'] ? $this->summary['sms_sent']++ : $this->summary['sms_failed']++;
        }
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if (! $req->isServiceRole()) {
            return Out::json(['error' => 'unauthorized'], 401);
        }
        $sb = Sb::admin();
        $start = U::nowMs();
        $since = U::iso($start - self::WINDOW_MINUTES * 60000);
        $row = $sb->from('site_settings')->select('value')->eq('key', 'sms_config')->maybeSingle()->data ?? null;
        $c = is_array($row['value'] ?? null) ? $row['value'] : [];
        $cfg = ['enabled' => ($c['is_enabled'] ?? null) !== false && ($c['admin_notify_enabled'] ?? null) !== false, 'api_key' => U::s($c['api_key'] ?? null), 'sender' => U::s($c['sender_id'] ?? null),
            'phones' => array_values(array_filter(array_map('trim', preg_split('/[,\s]+/', U::s($c['admin_notify_phones'] ?? null)) ?: []), fn ($p) => $p !== ''))];

        $high = $sb->from('orders')->select('id, order_number, customer_name, customer_phone, total, risk_score, risk_level, created_at')->eq('risk_level', 'high')->eq('is_deleted', false)
            ->gte('created_at', $since)->order('created_at', ['ascending' => false])->limit(20)->get()->data ?? [];
        foreach ($high as $o) {
            $this->summary['high_risk']++;
            $body = "High-risk order {$o['order_number']}. Customer ".U::s($o['customer_name'] ?? null).' '.U::s($o['customer_phone'] ?? null).'. '
                .'Total '.number_format((float) U::n0($o['total'] ?? 0), 0, '.', '')." BDT. Score ".(U::t($o['risk_score'] ?? null) ? $o['risk_score'] : 0).'. Review immediately.';
            $this->fanout($sb, $cfg, $since, 'high_risk_order', "high_risk_order:{$o['id']}", "High-risk order {$o['order_number']}", $body, 'high', 'order', (string) $o['order_number'],
                ['order_id' => $o['id'], 'total' => $o['total'], 'risk_score' => $o['risk_score']]);
        }

        // webhook_logs has no `processed` column; failures are rows with processing_result = error / an error message
        $cf = $sb->from('webhook_logs')->select('id', ['count' => 'exact', 'head' => true])->gte('created_at', $since)->or('processing_result.eq.error,error_message.not.is.null')->get()->count ?? 0;
        $pf = $sb->from('pathao_webhook_logs')->select('id', ['count' => 'exact', 'head' => true])->gte('created_at', $since)->or('processed.eq.false,error.not.is.null')->get()->count ?? 0;
        $total = (int) $cf + (int) $pf;
        if ($total >= self::WEBHOOK_FAILURE_THRESHOLD) {
            $this->summary['webhook_failures'] = $total;
            $bucket = substr(U::iso(), 0, 13);
            $body = "Courier webhook failures: {$total} in last ".self::WINDOW_MINUTES."m (courier:{$cf}, pathao:{$pf}). Check admin Operations.";
            $this->fanout($sb, $cfg, $since, 'webhook_failure_spike', "webhook_failures:{$bucket}", "Webhook failure spike ({$total})", $body, 'critical', 'webhook', 'courier',
                ['courier_fails' => $cf, 'pathao_fails' => $pf, 'window_minutes' => self::WINDOW_MINUTES]);
        }

        $depth = (int) ($sb->from('tracking_event_queue')->select('id', ['count' => 'exact', 'head' => true])->in('status', ['failed', 'pending'])->gte('attempts', 1)->get()->count ?? 0);
        if ($depth >= self::RETRY_QUEUE_DEPTH_THRESHOLD) {
            $this->summary['queue_depth'] = $depth;
            $bucket = substr(U::iso(), 0, 13);
            $body = "Tracking retry queue depth {$depth} (threshold ".self::RETRY_QUEUE_DEPTH_THRESHOLD.'). Check Operations > Tracking Retry Queue.';
            $this->fanout($sb, $cfg, $since, 'tracking_queue_depth', "tracking_queue_depth:{$bucket}", "Tracking queue depth {$depth}", $body, 'medium', 'queue', 'tracking_event_queue',
                ['depth' => $depth, 'threshold' => self::RETRY_QUEUE_DEPTH_THRESHOLD]);
        }

        return Out::json(['ok' => true] + $this->summary + ['elapsed_ms' => U::nowMs() - $start]);
    }
}
