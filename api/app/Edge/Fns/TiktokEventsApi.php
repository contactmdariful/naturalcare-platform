<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\Hash;
use App\Edge\Net;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of tiktok-events-api: server-side TikTok Events API v1.3 (always HTTP 200 so tracking never blocks checkout). */
class TiktokEventsApi extends EdgeFn
{
    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        try {
            if (! $req->validJson() || ! is_array($b = $req->json())) {
                return Out::json(['ok' => false, 'error' => 'Unexpected end of JSON input']);
            }
            if (empty($b['event_name']) || empty($b['event_id'])) {
                return Out::json(['ok' => false, 'error' => 'event_name and event_id required'], 400);
            }
            $sb = Sb::admin();
            $row = $sb->from('site_settings')->select('value')->eq('key', 'tiktok_tracking_config')->maybeSingle()->data;
            $cfg = $row['value'] ?? null;
            if (! $cfg || empty($cfg['events_api_enabled']) || empty($cfg['pixel_id']) || empty($cfg['access_token'])) {
                return Out::json(['ok' => true, 'skipped' => 'eapi_disabled_or_missing_credentials']);
            }
            $ud = is_array($b['user_data'] ?? null) ? $b['user_data'] : [];
            $ip = ($ud['ip'] ?? null) ?: ($req->ip ?: null);
            $ua = $ud['user_agent'] ?? null;
            $user = [];
            if (! empty($ud['email'])) {
                $user['email'] = Hash::sha256(Hash::email($ud['email']));
            }
            if (! empty($ud['phone'])) {
                $user['phone'] = Hash::sha256(Hash::phone($ud['phone']));
            }
            if (! empty($ud['external_id'])) {
                $user['external_id'] = Hash::sha256(Hash::externalId($ud['external_id']));
            }
            if (! empty($ud['ttclid'])) {
                $user['ttclid'] = $ud['ttclid'];
            }
            if (! empty($ud['ttp'])) {
                $user['ttp'] = $ud['ttp'];
            }
            if ($ip) {
                $user['ip'] = $ip;
            }
            if ($ua) {
                $user['user_agent'] = $ua;
            }
            $et = $b['event_time'] ?? null;
            $eventTime = (int) floor($et ? U::n0($et) : U::nowMs() / 1000);
            $entry = ['event' => $b['event_name'], 'event_time' => $eventTime, 'event_id' => $b['event_id'], 'user' => U::obj($user),
                'properties' => U::obj(is_array($b['properties'] ?? null) ? $b['properties'] : []), 'page' => U::obj(isset($b['event_source_url']) ? ['url' => $b['event_source_url']] : [])];
            $payload = ['event_source' => 'web', 'event_source_id' => $cfg['pixel_id'], 'data' => [$entry]];
            if (! empty($cfg['test_event_code'])) {
                $payload['test_event_code'] = $cfg['test_event_code'];
            }
            $res = Net::fetch('https://business-api.tiktok.com/open_api/v1.3/event/track/', ['method' => 'POST', 'headers' => ['Access-Token' => $cfg['access_token'], 'Content-Type' => 'application/json'], 'json' => $payload]);
            if ($res->status === 0) {
                throw new \RuntimeException($res->networkError ?: 'fetch failed');
            }
            $result = $res->json();
            $result = is_array($result) ? $result : [];
            $apiOk = $res->ok() && (! array_key_exists('code', $result) || $result['code'] === 0);
            if (! empty($cfg['debug_enabled']) || ! $apiOk) {
                error_log('[tiktok-events-api] '.$b['event_name'].' '.$res->status.' '.json_encode($result, Out::JSON_FLAGS));
            }

            return Out::json(['ok' => $apiOk, 'status' => $res->status, 'result' => U::obj($result)]);
        } catch (\Throwable $e) {
            error_log('[tiktok-events-api] error '.$e->getMessage());

            return Out::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }
}
