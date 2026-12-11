<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\EventDictionary;
use App\Edge\Lib\ResendQueue;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of tracking-dispatch: canonical event → Meta CAPI / TikTok Events API / GA4 MP fan-out with retry queueing. */
class TrackingDispatch extends EdgeFn
{
    private array $errors = [];

    private function optStr(array $a, string $k, int $max, string $path, int $min = 0): ?string
    {
        if (! array_key_exists($k, $a)) {
            return null;
        }
        $v = $a[$k];
        if (! is_string($v)) {
            $this->errors[$path][] = 'Expected string';

            return null;
        }
        if (mb_strlen($v) < $min) {
            $this->errors[$path][] = "String must contain at least {$min} character(s)";
        } elseif (mb_strlen($v) > $max) {
            $this->errors[$path][] = "String must contain at most {$max} character(s)";
        }

        return $v;
    }

    /** drop null (JS undefined) entries from an assoc array */
    private static function clean(array $a): array
    {
        return array_filter($a, fn ($v) => $v !== null);
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'method_not_allowed'], 405);
        }
        if (! $req->validJson() || ! is_array($raw = $req->json())) {
            return Out::json(['error' => 'invalid_json'], 400);
        }
        $this->errors = [];
        $event = $this->optStr($raw, 'event', 60, 'event', 1);
        if (! array_key_exists('event', $raw)) {
            $this->errors['event'][] = 'Required';
        }
        $eventId = $this->optStr($raw, 'event_id', 200, 'event_id', 4);
        $dedupe = $this->optStr($raw, 'dedupe_key', 150, 'dedupe_key', 1);
        $platforms = null;
        if (array_key_exists('platforms', $raw)) {
            if (! is_array($raw['platforms']) || ! array_is_list($raw['platforms']) || array_diff($raw['platforms'], ['meta', 'tiktok', 'ga4'])) {
                $this->errors['platforms'][] = 'Invalid platforms';
            } else {
                $platforms = $raw['platforms'];
            }
        }
        $pageUrl = $this->optStr($raw, 'page_url', 2000, 'page_url');
        $actionSource = $this->optStr($raw, 'action_source', 30, 'action_source');
        $visitor = $this->optStr($raw, 'visitor_id', 100, 'visitor_id');
        $session = $this->optStr($raw, 'session_id', 100, 'session_id');
        $orderId = $this->optStr($raw, 'order_id', 100, 'order_id');
        if ($orderId !== null && ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $orderId)) {
            $this->errors['order_id'][] = 'Invalid uuid';
        }
        $gaClient = $this->optStr($raw, 'ga_client_id', 100, 'ga_client_id');
        $user = [];
        if (array_key_exists('user', $raw)) {
            if (! is_array($raw['user']) || (array_is_list($raw['user']) && $raw['user'] !== [])) {
                $this->errors['user'][] = 'Expected object';
            } else {
                foreach (['email' => 200, 'phone' => 30, 'external_id' => 200, 'first_name' => 100, 'last_name' => 100, 'city' => 100, 'fbp' => 300, 'fbc' => 500, 'ttp' => 300, 'ttclid' => 500, 'user_agent' => 500, 'ip' => 60] as $k => $max) {
                    $user[$k] = $this->optStr($raw['user'], $k, $max, "user.{$k}");
                }
            }
        }
        $props = [];
        if (array_key_exists('properties', $raw)) {
            $pr = $raw['properties'];
            if (! is_array($pr) || (array_is_list($pr) && $pr !== [])) {
                $this->errors['properties'][] = 'Expected object';
            } else {
                $props = $pr;
                if (isset($pr['value']) && ((! is_int($pr['value']) && ! is_float($pr['value'])) || $pr['value'] < 0)) {
                    $this->errors['properties.value'][] = 'Expected non-negative number';
                }
                $this->optStr($pr, 'currency', 5, 'properties.currency');
                if (isset($pr['content_ids'])) {
                    if (! is_array($pr['content_ids']) || ! array_is_list($pr['content_ids']) || count($pr['content_ids']) > 50 || array_filter($pr['content_ids'], fn ($i) => ! is_string($i) || mb_strlen($i) > 100)) {
                        $this->errors['properties.content_ids'][] = 'Invalid content_ids';
                    }
                }
                $this->optStr($pr, 'content_name', 300, 'properties.content_name');
                $this->optStr($pr, 'content_type', 40, 'properties.content_type');
                if (isset($pr['num_items']) && (! is_int($pr['num_items']) || $pr['num_items'] < 0)) {
                    $this->errors['properties.num_items'][] = 'Expected non-negative integer';
                }
                if (array_key_exists('order_id', $pr)) {
                    $this->optStr($pr, 'order_id', 100, 'properties.order_id');
                }
            }
        }
        if ($this->errors) {
            return Out::json(['error' => $this->errors], 400);
        }

        $resolved = EventDictionary::resolve($event);
        if (! $resolved) {
            return Out::json(['error' => 'unknown_event', 'event' => $event], 400);
        }
        ['key' => $key, 'def' => $def] = $resolved;
        $trusted = $req->isServiceRole();
        if ($def['serverOnly'] && ! $trusted) {
            return Out::json(['error' => 'server_only_event'], 403);
        }
        if ($eventId === null && $dedupe === null) {
            return Out::json(['error' => 'event_id_or_dedupe_key_required'], 400);
        }
        $eventId = $eventId ?? EventDictionary::buildEventId($key, $dedupe);
        $sb = Sb::admin();
        $ip = ($user['ip'] ?? null) ?: ($req->ip ?: null);
        $ua = ($user['user_agent'] ?? null) ?: ($req->header('user-agent') ?: null);
        $props = ['currency' => 'BDT'] + $props; // JS {currency:'BDT', ...properties}: later keys win
        if (array_key_exists('currency', $props) && ($raw['properties']['currency'] ?? null) !== null) {
            $props['currency'] = $raw['properties']['currency'];
        }
        if ($def['monetary'] && ! array_key_exists('value', $props)) {
            unset($props['currency']);
        }
        $value = $props['value'] ?? null;
        $contentIds = $props['content_ids'] ?? [];
        $platforms = $platforms ?? ['meta', 'tiktok', 'ga4'];
        $externalId = ($user['external_id'] ?? null) ?? $visitor;
        $jobs = [];
        if (in_array('meta', $platforms, true) && $def['meta']) {
            $jobs[] = ['platform' => 'meta', 'fn' => 'meta-capi', 'name' => $def['meta'], 'payload' => self::clean([
                'event_name' => $def['meta'], 'event_id' => $eventId, 'event_source_url' => $pageUrl, 'action_source' => $actionSource ?: 'website', '_source' => 'server',
                'user_data' => self::clean(['em' => $user['email'] ?? null, 'ph' => $user['phone'] ?? null, 'external_id' => $externalId, 'fn' => $user['first_name'] ?? null, 'ln' => $user['last_name'] ?? null,
                    'ct' => $user['city'] ?? null, 'fbp' => $user['fbp'] ?? null, 'fbc' => $user['fbc'] ?? null, 'client_ip_address' => $ip, 'client_user_agent' => $ua]),
                'custom_data' => U::obj($props)])];
        }
        if (in_array('tiktok', $platforms, true) && $def['tiktok']) {
            $jobs[] = ['platform' => 'tiktok', 'fn' => 'tiktok-events-api', 'name' => $def['tiktok'], 'payload' => self::clean([
                'event_name' => $def['tiktok'], 'event_id' => $eventId, 'event_source_url' => $pageUrl,
                'user_data' => self::clean(['email' => $user['email'] ?? null, 'phone' => $user['phone'] ?? null, 'external_id' => $externalId, 'ttclid' => $user['ttclid'] ?? null, 'ttp' => $user['ttp'] ?? null, 'ip' => $ip, 'user_agent' => $ua]),
                'properties' => self::clean(['value' => $value, 'currency' => $value !== null ? ($props['currency'] ?? null) : null,
                    'contents' => array_map(fn ($id) => ['content_id' => $id, 'content_type' => 'product'], $contentIds), 'content_type' => 'product'])])];
        }
        if (in_array('ga4', $platforms, true) && $def['ga4']) {
            $clientId = $gaClient ?: ($visitor ?: $eventId);
            $jobs[] = ['platform' => 'ga4', 'fn' => 'ga4-mp', 'name' => $def['ga4'], 'payload' => self::clean([
                'event_name' => $def['ga4'], 'event_id' => $eventId, 'client_id' => $clientId, 'page_location' => $pageUrl,
                'user_data' => U::obj(self::clean(['email' => $user['email'] ?? null, 'phone' => $user['phone'] ?? null])),
                'params' => self::clean(['value' => $value, 'currency' => $value !== null ? ($props['currency'] ?? null) : null,
                    'transaction_id' => $key === 'purchase' ? (($props['order_id'] ?? null) ?? $orderId) : null,
                    'items' => array_map(fn ($id) => self::clean(['item_id' => $id, 'item_name' => $props['content_name'] ?? null]), $contentIds)])])];
        }

        $results = [];
        foreach ($jobs as $j) {
            try {
                $r = Registry::invoke($j['fn'], $j['payload']);
                $data = $r->data;
                $skipped = is_array($data) && U::t($data['skipped'] ?? null);
                $ok = ! $r->error && is_array($data) && ($data['success'] ?? null) !== false && ($data['ok'] ?? null) !== false && ! U::t($data['error'] ?? null);
                if (! $ok && ! $skipped) {
                    $le = $r->error['message'] ?? (is_array($data) ? ($data['error'] ?? null) : null);
                    ResendQueue::enqueue($sb, ['platform' => $j['platform'], 'event_name' => $j['name'], 'event_id' => $eventId, 'payload' => $j['payload'], 'order_id' => $orderId,
                        'last_error' => is_scalar($le) ? (string) $le : ($le ? json_encode($le, Out::JSON_FLAGS) : 'send_failed'), 'last_response' => $data, 'actor' => $trusted ? 'server' : 'browser', 'visitor_id' => $visitor, 'session_id' => $session]);
                }
                $results[] = ['platform' => $j['platform'], 'status' => $skipped ? 'skipped' : ($ok ? 'sent' : 'queued')];
            } catch (\Throwable $e) {
                ResendQueue::enqueue($sb, ['platform' => $j['platform'], 'event_name' => $j['name'], 'event_id' => $eventId, 'payload' => $j['payload'], 'order_id' => $orderId, 'last_error' => $e->getMessage(), 'visitor_id' => $visitor, 'session_id' => $session]);
                $results[] = ['platform' => $j['platform'], 'status' => 'queued'];
            }
        }

        if ($visitor) {
            try {
                $sb->from('tracking_touchpoints')->insert([['visitor_id' => $visitor, 'session_id' => $session, 'event_name' => $key, 'event_id' => $eventId, 'page_url' => $pageUrl, 'properties' => U::obj($props)]])->get();
            } catch (\Throwable) {
            }
        }

        return Out::json(['ok' => true, 'event' => $key, 'event_id' => $eventId, 'results' => $results]);
    }
}
