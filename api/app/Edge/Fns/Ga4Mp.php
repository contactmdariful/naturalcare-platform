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

/** Port of ga4-mp: forwards allowed events to the GA4 Measurement Protocol with shared event_id/client_id for dedup. */
class Ga4Mp extends EdgeFn
{
    private const ALLOWED = ['view_item', 'begin_checkout', 'purchase', 'purchase_delivered', 'PageView', 'ViewContent', 'AddToCart', 'InitiateCheckout'];

    private static function sha(string $s): string
    {
        return Hash::sha256(mb_strtolower(trim($s)));
    }

    private function userData(mixed $u): ?array
    {
        if (! is_array($u)) {
            return null;
        }
        $o = [];
        if (! empty($u['email'])) {
            $o['sha256_email_address'] = self::sha((string) $u['email']);
        }
        if (! empty($u['phone'])) {
            $n = Hash::phone($u['phone']);
            if ($n !== '') {
                $o['sha256_phone_number'] = self::sha('+'.$n);
            }
        }
        if (! empty($u['name'])) {
            $parts = preg_split('/\s+/u', trim((string) $u['name']));
            if (! empty($parts[0])) {
                $o['sha256_first_name'] = self::sha($parts[0]);
            }
            if (count($parts) > 1) {
                $o['sha256_last_name'] = self::sha(implode(' ', array_slice($parts, 1)));
            }
        }

        return $o ?: null;
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'Method not allowed'], 405);
        }
        if (! $req->validJson() || ! is_array($b = $req->json())) {
            return Out::json(['error' => 'Invalid JSON body'], 400);
        }
        $name = $b['event_name'] ?? null;
        if (! $name || ! is_string($name)) {
            return Out::json(['error' => 'event_name is required'], 400);
        }
        if (! in_array($name, self::ALLOWED, true)) {
            return Out::json(['error' => 'event_name must be one of: '.implode(', ', self::ALLOWED)], 400);
        }
        if (empty($b['event_id']) || ! is_string($b['event_id'])) {
            return Out::json(['error' => 'event_id is required'], 400);
        }
        if (empty($b['client_id']) || ! is_string($b['client_id'])) {
            return Out::json(['error' => 'client_id is required'], 400);
        }
        $row = Sb::admin()->from('site_settings')->select('value')->eq('key', 'google_tracking_config')->maybeSingle();
        if ($row->error) {
            error_log('[ga4-mp] config load error '.json_encode($row->error));

            return Out::json(['error' => 'Failed to load config'], 500);
        }
        $cfg = $row->data['value'] ?? [];
        if (empty($cfg['ga4_mp_enabled'])) {
            return Out::json(['skipped' => true, 'reason' => 'ga4_mp_disabled']);
        }
        if (empty($cfg['ga4_measurement_id']) || empty($cfg['ga4_api_secret'])) {
            return Out::json(['error' => 'GA4 Measurement ID or API Secret is not configured'], 400);
        }
        $params = (is_array($b['params'] ?? null) ? $b['params'] : []) + [];
        $params['event_id'] = $b['event_id'];
        $params['engagement_time_msec'] = 1;
        if (! empty($b['page_location'])) {
            $params['page_location'] = $b['page_location'];
        }
        $mp = ['client_id' => $b['client_id'], 'timestamp_micros' => ($b['timestamp_micros'] ?? null) ?: U::nowMs() * 1000, 'non_personalized_ads' => false,
            'events' => [['name' => $name, 'params' => U::obj($params)]]];
        if ($ud = $this->userData($b['user_data'] ?? null)) {
            $mp['user_data'] = $ud;
        }
        $url = 'https://www.google-analytics.com/mp/collect?'.http_build_query(['measurement_id' => $cfg['ga4_measurement_id'], 'api_secret' => $cfg['ga4_api_secret']]);
        $r = Net::fetch($url, ['method' => 'POST', 'headers' => ['Content-Type' => 'application/json'], 'json' => $mp]);
        if ($r->status === 0) {
            return Out::json(['error' => $r->networkError ?: 'fetch failed'], 500);
        }
        $ok = $r->status === 204 || $r->status === 200;
        if (! $ok) {
            error_log("[ga4-mp] GA4 rejected {$r->status} {$r->text}");

            return Out::json(['success' => false, 'status' => $r->status, 'response' => $r->text], 502);
        }

        return Out::json(['success' => true, 'event_id' => $b['event_id']]);
    }
}
