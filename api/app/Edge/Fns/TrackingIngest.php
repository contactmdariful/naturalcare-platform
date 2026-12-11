<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of tracking-ingest: first-party visitor / session / touchpoint ingestion (public endpoint, zod-style validation). */
class TrackingIngest extends EdgeFn
{
    private const TOUCH = ['source' => 200, 'medium' => 200, 'campaign' => 300, 'content' => 300, 'term' => 300, 'utm_id' => 200, 'fbclid' => 500, 'ttclid' => 500, 'gclid' => 500, 'channel' => 50, 'landing_page' => 2000, 'referrer' => 2000, 'ts' => 'num'];

    private const SESSION = ['landing_page' => 2000, 'referrer' => 2000, 'user_agent' => 500, 'device_type' => 20, 'fbp' => 300, 'fbc' => 500, 'ttp' => 300];

    private array $errors = [];

    /** optional+nullable string, max length */
    private function str(mixed $v, int $max, string $path): void
    {
        if ($v === null) {
            return;
        }
        if (! is_string($v)) {
            $this->errors[$path][] = 'Expected string, received '.gettype($v);
        } elseif (mb_strlen($v) > $max) {
            $this->errors[$path][] = "String must contain at most {$max} character(s)";
        }
    }

    /** @return array<string,mixed>|null stripped known keys */
    private function shape(mixed $v, array $spec, string $path): ?array
    {
        if ($v === null) {
            return null;
        }
        if (! is_array($v) || (array_is_list($v) && $v !== [])) {
            $this->errors[$path][] = 'Expected object';

            return null;
        }
        $out = [];
        foreach ($spec as $k => $max) {
            if (! array_key_exists($k, $v)) {
                continue;
            }
            if ($max === 'num') {
                if ($v[$k] !== null && ! is_int($v[$k]) && ! is_float($v[$k])) {
                    $this->errors["{$path}.{$k}"][] = 'Expected number';

                    continue;
                }
            } elseif ($k === 'ts') {
                continue;
            } else {
                $this->str($v[$k], $max, "{$path}.{$k}");
            }
            $out[$k] = $v[$k];
        }

        return $out;
    }

    private static function normPhone(?string $p): ?string
    {
        $d = (string) preg_replace('/\D/', '', (string) $p);
        if (preg_match('/^8801[3-9]\d{8}$/', $d)) {
            return '0'.substr($d, 3);
        }
        if (preg_match('/^01[3-9]\d{8}$/', $d)) {
            return $d;
        }

        return null;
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
        $type = $raw['type'] ?? null;
        if (! in_array($type, ['session', 'track', 'identify'], true)) {
            $this->errors['type'][] = "Invalid enum value. Expected 'session' | 'track' | 'identify'";
        }
        foreach (['visitor_id', 'session_id'] as $k) {
            $v = $raw[$k] ?? null;
            if (! is_string($v)) {
                $this->errors[$k][] = 'Required';
            } elseif (mb_strlen($v) < 8 || mb_strlen($v) > 100) {
                $this->errors[$k][] = mb_strlen($v) < 8 ? 'String must contain at least 8 character(s)' : 'String must contain at most 100 character(s)';
            }
        }
        $this->str($raw['device_id'] ?? null, 100, 'device_id');
        $first = $this->shape($raw['first_touch'] ?? null, self::TOUCH, 'first_touch');
        $last = $this->shape($raw['last_touch'] ?? null, self::TOUCH, 'last_touch');
        $session = $this->shape($raw['session'] ?? null, self::SESSION, 'session');
        $event = null;
        if (($raw['event'] ?? null) !== null) {
            $e = $raw['event'];
            if (! is_array($e)) {
                $this->errors['event'][] = 'Expected object';
            } else {
                if (! is_string($e['name'] ?? null) || mb_strlen($e['name']) < 1 || mb_strlen($e['name']) > 100) {
                    $this->errors['event.name'][] = 'Invalid event name';
                }
                $this->str($e['event_id'] ?? null, 200, 'event.event_id');
                $this->str($e['page_url'] ?? null, 2000, 'event.page_url');
                if (isset($e['properties']) && ! is_array($e['properties'])) {
                    $this->errors['event.properties'][] = 'Expected object';
                }
                $event = ['name' => $e['name'] ?? null, 'event_id' => $e['event_id'] ?? null, 'page_url' => $e['page_url'] ?? null, 'properties' => $e['properties'] ?? null];
            }
        }
        $identity = null;
        if (($raw['identity'] ?? null) !== null) {
            $i = $raw['identity'];
            if (! is_array($i)) {
                $this->errors['identity'][] = 'Expected object';
            } else {
                $this->str($i['phone'] ?? null, 20, 'identity.phone');
                $cid = $i['customer_id'] ?? null;
                if ($cid !== null && (! is_string($cid) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $cid))) {
                    $this->errors['identity.customer_id'][] = 'Invalid uuid';
                }
                if (isset($i['traits']) && ! is_array($i['traits'])) {
                    $this->errors['identity.traits'][] = 'Expected object';
                }
                $identity = ['phone' => $i['phone'] ?? null, 'customer_id' => $cid, 'traits' => $i['traits'] ?? null];
            }
        }
        if ($this->errors) {
            return Out::json(['error' => $this->errors], 400);
        }

        $db = Sb::admin();
        $now = U::iso();
        $ip = $req->ip ?: null;
        $vid = $raw['visitor_id'];
        $sid = $raw['session_id'];
        try {
            $existing = $db->from('tracking_visitors')->select('visitor_id, first_touch, session_count')->eq('visitor_id', $vid)->maybeSingle()->data ?? null;
            if (! $existing) {
                $db->from('tracking_visitors')->insert([['visitor_id' => $vid, 'device_id' => $raw['device_id'] ?? null, 'first_touch' => U::obj($first ?? []), 'last_touch' => U::obj($last ?? $first ?? []), 'session_count' => 0]])->get();
            } else {
                $patch = ['last_seen_at' => $now];
                if ($last !== null) {
                    $patch['last_touch'] = U::obj($last);
                }
                if (U::t($raw['device_id'] ?? null)) {
                    $patch['device_id'] = $raw['device_id'];
                }
                $db->from('tracking_visitors')->update($patch)->eq('visitor_id', $vid)->get();
            }

            if ($type === 'session') {
                $lt = $last ?? [];
                $sess = $db->from('tracking_sessions')->select('session_id')->eq('session_id', $sid)->maybeSingle()->data ?? null;
                if (! $sess) {
                    $db->from('tracking_sessions')->insert([['session_id' => $sid, 'visitor_id' => $vid, 'landing_page' => $session['landing_page'] ?? null, 'referrer' => $session['referrer'] ?? null,
                        'utm_source' => $lt['source'] ?? null, 'utm_medium' => $lt['medium'] ?? null, 'utm_campaign' => $lt['campaign'] ?? null, 'utm_content' => $lt['content'] ?? null, 'utm_term' => $lt['term'] ?? null, 'utm_id' => $lt['utm_id'] ?? null,
                        'fbclid' => $lt['fbclid'] ?? null, 'ttclid' => $lt['ttclid'] ?? null, 'gclid' => $lt['gclid'] ?? null, 'fbp' => $session['fbp'] ?? null, 'fbc' => $session['fbc'] ?? null, 'ttp' => $session['ttp'] ?? null,
                        'channel' => $lt['channel'] ?? null, 'user_agent' => $session['user_agent'] ?? null, 'device_type' => $session['device_type'] ?? null, 'ip_address' => $ip]])->get();
                    $db->from('tracking_visitors')->update(['session_count' => (int) ($existing['session_count'] ?? 0) + 1])->eq('visitor_id', $vid)->get();
                    $clickId = ($lt['fbclid'] ?? null) ?: (($lt['ttclid'] ?? null) ?: (($lt['gclid'] ?? null) ?: null));
                    $db->from('tracking_touchpoints')->insert([['visitor_id' => $vid, 'session_id' => $sid, 'event_name' => 'session_start', 'channel' => $lt['channel'] ?? null, 'source' => $lt['source'] ?? null, 'medium' => $lt['medium'] ?? null,
                        'campaign' => $lt['campaign'] ?? null, 'content' => $lt['content'] ?? null, 'term' => $lt['term'] ?? null, 'click_id' => $clickId,
                        'click_id_type' => ! empty($lt['fbclid']) ? 'fbclid' : (! empty($lt['ttclid']) ? 'ttclid' : (! empty($lt['gclid']) ? 'gclid' : null)), 'page_url' => $session['landing_page'] ?? null]])->get();
                }

                return Out::json(['ok' => true]);
            }

            $db->from('tracking_sessions')->upsert([['session_id' => $sid, 'visitor_id' => $vid, 'last_activity_at' => $now]], ['onConflict' => 'session_id', 'ignoreDuplicates' => false])->get();

            if ($type === 'track' && $event) {
                $r = $db->from('tracking_touchpoints')->insert([['visitor_id' => $vid, 'session_id' => $sid, 'event_name' => $event['name'], 'event_id' => $event['event_id'], 'page_url' => $event['page_url'], 'properties' => U::obj($event['properties'] ?? [])]])->get();
                if ($r->error && ($r->error['code'] ?? null) !== '23505') {
                    throw new \RuntimeException($r->error['message'] ?? 'insert failed');
                }
                $s2 = $db->from('tracking_sessions')->select('event_count')->eq('session_id', $sid)->maybeSingle()->data ?? null;
                $db->from('tracking_sessions')->update(['event_count' => (int) ($s2['event_count'] ?? 0) + 1])->eq('session_id', $sid)->get();

                return Out::json(['ok' => true]);
            }

            if ($type === 'identify' && $identity) {
                $patch = [];
                $phone = self::normPhone($identity['phone']);
                if ($phone) {
                    $patch['phone'] = $phone;
                }
                if (U::t($identity['customer_id'])) {
                    $patch['customer_id'] = $identity['customer_id'];
                }
                if ($identity['traits'] !== null) {
                    $patch['traits'] = U::obj($identity['traits']);
                }
                if ($patch) {
                    $db->from('tracking_visitors')->update($patch)->eq('visitor_id', $vid)->get();
                }

                return Out::json(['ok' => true]);
            }

            return Out::json(['ok' => true]);
        } catch (\Throwable $e) {
            error_log('tracking-ingest '.$e->getMessage());

            return Out::json(['error' => 'ingest_failed'], 500);
        }
    }
}
