<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\Hash;
use App\Edge\Lib\Tracking;
use App\Edge\Net;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of meta-capi: hashes user data and posts server events to Meta's Conversions API (production hosts only). */
class MetaCapi extends EdgeFn
{
    private const ALLOWED_HOSTS = ['naturalcareltd.com', 'www.naturalcareltd.com', 'naturelcareltd.com', 'www.naturelcareltd.com'];
    private const ACTION_SOURCES = ['website', 'chat', 'phone_call', 'physical_store', 'email', 'system_generated', 'other'];

    private static function host(?string $u): ?string
    {
        if (! $u) {
            return null;
        }
        $h = parse_url($u, PHP_URL_HOST);

        return is_string($h) && $h !== '' ? strtolower($h) : null;
    }

    private function logEvent(Sb $sb, array $row): void
    {
        $orderUuid = null;
        $raw = $row['order_id'] ?? null;
        if ($raw) {
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $raw)) {
                $orderUuid = $raw;
            } else {
                try {
                    $orderUuid = $sb->from('orders')->select('id')->eq('order_number', (string) $raw)->maybeSingle()->data['id'] ?? null;
                } catch (\Throwable) {
                }
            }
        }
        try {
            $r = $sb->from('tracking_event_logs')->insert([['event_name' => $row['event_name'], 'event_id' => $row['event_id'], 'platform' => 'meta', 'source' => $row['source'],
                'status' => $row['status'], 'payload_preview' => $row['payload'], 'response_preview' => $row['response'] ?? null, 'error_message' => $row['error'] ?? null,
                'order_id' => $orderUuid, 'request_id' => $row['request_id'] ?? null, 'attempt' => $row['attempt'] ?? 1]])->get();
            if ($r->error) {
                error_log('[meta-capi] tracking_event_logs insert rejected: '.($r->error['message'] ?? ''));
                $r2 = $sb->from('tracking_event_logs')->insert([['event_name' => $row['event_name'], 'event_id' => $row['event_id'], 'platform' => 'meta', 'source' => $row['source'],
                    'status' => $row['status'], 'payload_preview' => $row['payload'], 'error_message' => $row['error'] ?? ($r->error['message'] ?? null), 'attempt' => $row['attempt'] ?? 1]])->get();
                if ($r2->error) {
                    error_log('[meta-capi] log fallback failed: '.($r2->error['message'] ?? ''));
                }
            }
        } catch (\Throwable $e) {
            error_log('[meta-capi] Failed to write log: '.$e->getMessage());
        }
    }

    private function enqueueRetry(Sb $sb, array $payload, string $error, mixed $response): void
    {
        try {
            $ex = $sb->from('tracking_event_queue')->select('id, attempts')->eq('event_id', $payload['event_id'])->eq('platform', 'meta')->in('status', ['pending', 'retrying'])->maybeSingle()->data;
            $next = U::iso(U::nowMs() + 5 * 60 * 1000);
            if ($ex) {
                $sb->from('tracking_event_queue')->update(['attempts' => ((int) ($ex['attempts'] ?? 0)) + 1, 'last_error' => $error, 'last_response' => $response, 'next_retry_at' => $next, 'status' => 'pending'])->eq('id', $ex['id'])->get();
            } else {
                $sb->from('tracking_event_queue')->insert([['event_name' => $payload['event_name'] ?? null, 'event_id' => $payload['event_id'], 'platform' => 'meta', 'payload' => $payload, 'attempts' => 1,
                    'max_attempts' => 5, 'status' => 'pending', 'last_error' => $error, 'last_response' => $response, 'next_retry_at' => $next]])->get();
            }
        } catch (\Throwable $e) {
            error_log('[meta-capi] Failed to enqueue retry: '.$e->getMessage());
        }
    }

    private static function hashIf(mixed $v, callable $norm): ?array
    {
        if ($v === null || $v === false || $v === '' || (is_string($v) && trim($v) === '')) {
            return null;
        }
        $n = $norm((string) $v);

        return $n === '' ? null : [Hash::sha256($n)];
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        $sb = Sb::admin();
        if (! $req->validJson() || ! is_array($body = $req->json())) {
            return Out::json(['error' => 'invalid json'], 400);
        }
        $eventName = $body['event_name'] ?? null;
        $eventId = $body['event_id'] ?? null;
        $eventSourceUrl = $body['event_source_url'] ?? null;
        $userData = is_array($body['user_data'] ?? null) ? $body['user_data'] : [];
        $customData = is_array($body['custom_data'] ?? null) ? $body['custom_data'] : [];
        $testCode = $body['test_event_code'] ?? null;
        $actionSource = in_array($body['action_source'] ?? null, self::ACTION_SOURCES, true) ? $body['action_source'] : 'website';
        $source = $body['_source'] ?? 'browser';
        $attempt = $body['_attempt'] ?? 1;

        $rawValue = $customData['value'] ?? null;
        $vs = Tracking::normalizeMetaValue($customData, (string) $eventName);
        $validation = ['ok' => 'ok', 'stripped' => 'stripped', 'invalid_required' => 'invalid_value', 'missing_required' => 'missing_value'][$vs] ?? 'not_required';

        if ($vs === 'invalid_required' || $vs === 'missing_required') {
            try {
                $sb->from('tracking_alerts')->insert([['kind' => 'tracking_payload_invalid', 'severity' => 'warning',
                    'message' => "Meta CAPI monetary event \"{$eventName}\" rejected — value is ".($vs === 'missing_required' ? 'missing' : 'invalid').' (raw='.json_encode($rawValue, Out::JSON_FLAGS).')',
                    'details' => ['reason' => $vs, 'raw_value' => $rawValue, 'event_name' => $eventName, 'event_id' => $eventId, 'order_id' => $customData['order_id'] ?? null, 'source' => $source]]])->get();
            } catch (\Throwable $e) {
                error_log('[meta-capi] tracking_alerts insert failed: '.$e->getMessage());
            }

            return Out::json(['success' => false, 'skipped' => true, 'reason' => $validation, 'code' => 'tracking_payload_invalid', 'validation' => $validation,
                'value_sent' => null, 'currency_sent' => $customData['currency'] ?? 'BDT']);
        }
        if ($vs === 'stripped') {
            try {
                $sb->from('tracking_alerts')->insert([['kind' => 'tracking_value_stripped', 'severity' => 'info',
                    'message' => "Meta CAPI \"{$eventName}\" sent without value — recommended price was missing/invalid (raw=".json_encode($rawValue, Out::JSON_FLAGS).')',
                    'details' => ['reason' => 'value_stripped', 'raw_value' => $rawValue, 'event_name' => $eventName, 'event_id' => $eventId, 'source' => $source]]])->get();
            } catch (\Throwable $e) {
                error_log('[meta-capi] tracking_alerts (stripped) insert failed: '.$e->getMessage());
            }
        }

        if (! $eventName || ! $eventId) {
            return Out::json(['error' => 'event_name and event_id are required'], 400);
        }

        $hosts = array_filter([self::host(is_string($eventSourceUrl) ? $eventSourceUrl : null), self::host($req->header('origin')), self::host($req->header('referer'))]);
        $allowed = $source === 'db_trigger' || array_intersect($hosts, self::ALLOWED_HOSTS);
        if (! $allowed) {
            error_log('[meta-capi] Blocked non-production host '.json_encode($hosts));

            return Out::json(['success' => false, 'skipped' => true, 'reason' => 'non_production_host', 'origin' => self::host($req->header('origin')),
                'referer' => self::host($req->header('referer')), 'event_source_url' => self::host(is_string($eventSourceUrl) ? $eventSourceUrl : null)]);
        }

        $orderId = $customData['order_id'] ?? null;
        // Purchase safety net: a Purchase event_id that was already delivered successfully is never sent again (any route, retry queue included).
        if ($eventName === 'Purchase' && ! $testCode && is_string($eventId) && $eventId !== '') {
            $done = $sb->from('tracking_event_logs')->select('id')->eq('platform', 'meta')->eq('event_name', 'Purchase')->eq('event_id', $eventId)->eq('status', 'success')->limit(1)->get()->data ?? [];
            if (! empty($done)) {
                return Out::json(['success' => true, 'skipped' => true, 'reason' => 'duplicate_event_id', 'event_name' => $eventName, 'event_id' => $eventId]);
            }
        }
        try {
            $cfgRow = $sb->from('site_settings')->select('value')->eq('key', 'meta_tracking_config')->maybeSingle();
            if ($cfgRow->error || ! $cfgRow->data) {
                $this->logEvent($sb, ['event_name' => $eventName, 'event_id' => $eventId, 'status' => 'failed', 'source' => $source, 'payload' => $body,
                    'error' => 'meta_tracking_config not found', 'order_id' => $orderId, 'attempt' => $attempt]);

                return Out::json(['error' => 'Meta tracking config not found'], 404);
            }
            $cfg = $cfgRow->data['value'] ?? [];
            $endpointId = ($cfg['dataset_id'] ?? null) ?: ($cfg['pixel_id'] ?? null);
            $token = $cfg['capi_access_token'] ?? null;
            if (empty($cfg['server_capi_enabled'])) {
                $this->logEvent($sb, ['event_name' => $eventName, 'event_id' => $eventId, 'status' => 'pending', 'source' => $source, 'payload' => $body,
                    'error' => 'server_capi_enabled=false (skipped)', 'order_id' => $orderId, 'attempt' => $attempt]);

                return Out::json(['message' => 'Server CAPI is disabled']);
            }
            if (! $endpointId || ! $token) {
                $err = 'Pixel ID / Dataset ID or Access Token not configured';
                $this->logEvent($sb, ['event_name' => $eventName, 'event_id' => $eventId, 'status' => 'failed', 'source' => $source, 'payload' => $body, 'error' => $err, 'order_id' => $orderId, 'attempt' => $attempt]);

                return Out::json(['error' => $err], 400);
            }

            $sud = [];
            $ip = (is_string($userData['client_ip_address'] ?? null) && $userData['client_ip_address']) ? $userData['client_ip_address']
                : ((is_string($body['client_ip_address'] ?? null) && $body['client_ip_address']) ? $body['client_ip_address'] : ($req->ip ?: '0.0.0.0'));
            $ua = trim((string) (($userData['client_user_agent'] ?? null) ?: (($body['client_user_agent'] ?? null) ?: ($req->header('user-agent') ?: ''))));
            // Meta wants IP and user agent together: with no real user agent send neither (a lone IP triggers the "missing user agent" diagnostic).
            if ($ua !== '') {
                $sud['client_ip_address'] = $ip;
                $sud['client_user_agent'] = mb_substr($ua, 0, 500);
            }
            if (! empty($userData['fbp'])) {
                $sud['fbp'] = $userData['fbp'];
            }
            if (! empty($userData['fbc'])) {
                $sud['fbc'] = $userData['fbc'];
            }
            $text = fn (string $v) => mb_strtolower(trim($v));
            foreach ([['em', $text], ['ph', fn ($v) => Hash::phone($v)], ['external_id', fn ($v) => trim($v)], ['fn', $text], ['ln', $text], ['ct', $text],
                ['zp', fn ($v) => trim(preg_replace('/\s/', '', $v))], ['country', fn ($v) => mb_substr(mb_strtolower(trim($v)), 0, 2)], ['st', $text]] as [$k, $n]) {
                $h = self::hashIf($userData[$k] ?? null, $n);
                if ($h) {
                    $sud[$k] = $h;
                }
            }

            $ev = ['event_name' => $eventName, 'event_time' => ($body['event_time'] ?? null) ?: intdiv(U::nowMs(), 1000), 'event_id' => $eventId, 'action_source' => $actionSource,
                'event_source_url' => $eventSourceUrl ?: '', 'user_data' => $sud];
            if ($customData) {
                $ev['custom_data'] = $customData;
            }
            $metaBody = ['data' => [$ev]];
            if ($testCode) {
                $metaBody['test_event_code'] = $testCode;
            }
            $res = Net::fetch("https://graph.facebook.com/v21.0/{$endpointId}/events?access_token={$token}", ['method' => 'POST', 'headers' => ['Content-Type' => 'application/json'], 'json' => $metaBody]);
            if ($res->status === 0) {
                throw new \RuntimeException($res->networkError ?: 'fetch failed');
            }
            $mb = $res->json();
            if (! is_array($mb)) {
                throw new \RuntimeException('Unexpected token in JSON response');
            }
            $trace = $res->header('x-fb-trace-id');
            $ok = $res->ok() && (($mb['events_received'] ?? 0) > 0);
            $this->logEvent($sb, ['event_name' => $eventName, 'event_id' => $eventId, 'status' => $ok ? 'success' : 'failed', 'source' => $source,
                'payload' => ['event_name' => $eventName, 'event_id' => $eventId, 'custom_data' => $customData, 'user_data' => ['has_ph' => ! empty($userData['ph']), 'has_em' => ! empty($userData['em'])]],
                'response' => $mb, 'error' => $ok ? null : ($mb['error']['message'] ?? "HTTP {$res->status}"), 'order_id' => $orderId, 'request_id' => $trace, 'attempt' => $attempt]);
            if (! $ok && $attempt < 5) {
                $this->enqueueRetry($sb, $body, $mb['error']['message'] ?? "HTTP {$res->status}", $mb);
            }

            return Out::json(['success' => $ok, 'status' => $res->status, 'event_name' => $eventName, 'event_id' => $eventId, 'endpoint_id' => $endpointId, 'meta_response' => $mb,
                'fbtrace_id' => ($mb['fbtrace_id'] ?? null) ?: $trace, 'test_event_code_used' => $testCode ?: null, 'validation' => $validation,
                'value_sent' => $customData['value'] ?? null, 'currency_sent' => $customData['currency'] ?? null], $res->ok() ? 200 : 502);
        } catch (\Throwable $e) {
            $msg = $e->getMessage() ?: 'Internal error';
            $this->logEvent($sb, ['event_name' => $eventName, 'event_id' => $eventId, 'status' => 'failed', 'source' => $source, 'payload' => $body, 'error' => $msg, 'order_id' => $orderId, 'attempt' => $attempt]);
            if ($attempt < 5) {
                $this->enqueueRetry($sb, $body, $msg, null);
            }

            return Out::json(['error' => $msg], 500);
        }
    }
}
