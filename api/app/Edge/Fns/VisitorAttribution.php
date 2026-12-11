<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of visitor-attribution: captures ad → landing → call/WhatsApp click sessions (public endpoint with an origin allow-list). */
class VisitorAttribution extends EdgeFn
{
    private const ORIGINS = ['https://naturalcareltd.com', 'https://www.naturalcareltd.com', 'https://naturelcareltd.com', 'https://www.naturelcareltd.com', 'https://staging.naturalcareltd.com'];

    private const PATTERNS = ['#^https://[a-z0-9-]+\.lovable\.app$#i', '#^https://[a-z0-9-]+\.lovableproject\.com$#i', '#^http://localhost:\d+$#i', '#^http://127\.0\.0\.1:\d+$#i'];

    private static function cors(Req $req): array
    {
        $o = (string) $req->header('origin');
        $ok = in_array($o, self::ORIGINS, true);
        foreach (self::PATTERNS as $re) {
            $ok = $ok || (bool) preg_match($re, $o);
        }

        return ['Access-Control-Allow-Origin' => $ok ? $o : 'https://naturalcareltd.com',
            'Access-Control-Allow-Headers' => 'authorization, x-client-info, apikey, content-type, x-supabase-client-platform, x-supabase-client-platform-version, x-supabase-client-runtime, x-supabase-client-runtime-version',
            'Access-Control-Allow-Methods' => 'POST, OPTIONS', 'Access-Control-Allow-Credentials' => 'true', 'Access-Control-Max-Age' => '86400', 'Vary' => 'Origin'];
    }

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

    private static function device(?string $ua): ?string
    {
        if (! $ua) {
            return null;
        }
        $s = strtolower($ua);
        if (preg_match('/ipad|tablet/', $s)) {
            return 'tablet';
        }
        if (preg_match('/mobile|iphone|android|silk|opera mini|blackberry/', $s)) {
            return 'mobile';
        }

        return 'desktop';
    }

    private static function f(mixed $v): ?string
    {
        return U::t($v) ? (is_scalar($v) ? (string) $v : null) : null;
    }

    private function row(array $body, Req $req): array
    {
        $a = is_array($body['attribution'] ?? null) ? $body['attribution'] : [];
        $ua = self::f($a['user_agent'] ?? null) ?? ($req->header('user-agent') ?: null);
        $g = fn (string $k) => self::f($a[$k] ?? null);

        return ['session_id' => (string) $body['session_id'], 'fbp' => $g('fbp'), 'fbc' => $g('fbc'), 'fbclid' => $g('fbclid'), 'utm_source' => $g('utm_source'), 'utm_medium' => $g('utm_medium'),
            'utm_campaign' => $g('utm_campaign'), 'utm_content' => $g('utm_content'), 'utm_term' => $g('utm_term'), 'landing_page_url' => $g('landing_page_url'),
            'event_source_url' => $g('event_source_url') ?? $g('landing_page_url'), 'campaign_id' => $g('campaign_id'), 'adset_id' => $g('adset_id'), 'ad_id' => $g('ad_id'),
            'landing_page_slug' => self::f($body['landing_page_slug'] ?? null), 'product_id' => self::f($body['product_id'] ?? null), 'product_slug' => self::f($body['product_slug'] ?? null),
            'product_name' => self::f($body['product_name'] ?? null), 'referrer' => $g('referrer'), 'ip_address' => $req->ip ?: null, 'user_agent' => $ua, 'device_type' => self::device($ua)];
    }

    private function fireContact(Sb $sb, array $o): array
    {
        $cfg = $sb->from('site_settings')->select('value')->eq('key', 'meta_tracking_config')->maybeSingle()->data['value'] ?? [];
        $cfg = is_array($cfg) ? $cfg : [];
        if (! U::t($cfg['server_capi_enabled'] ?? null)) {
            return ['skipped' => 'capi_disabled'];
        }
        if (! U::t($cfg['capi_access_token'] ?? null)) {
            return ['skipped' => 'no_token'];
        }
        $c = fn (array $a) => array_filter($a, fn ($v) => $v !== null);
        $payload = $c(['event_name' => 'Contact', 'event_id' => $o['eventId'], 'event_time' => time(), 'event_source_url' => $o['landingPageUrl'] ?: 'https://naturalcareltd.com',
            'user_data' => $c(['fbp' => $o['fbp'] ?: null, 'fbc' => $o['fbc'] ?: null, 'ph' => $o['phone'] ?: null, 'country' => 'bd']),
            'custom_data' => $c(['currency' => 'BDT', 'content_type' => 'product', 'content_ids' => $o['productId'] ? [$o['productId']] : null, 'content_name' => $o['productName'] ?: ($o['landingPageSlug'] ?: 'call_button'),
                'landing_page_slug' => $o['landingPageSlug'], 'phone_number_clicked' => $o['phoneClicked'], 'button_location' => $o['buttonLocation'], 'traffic_source' => $o['trafficSource'],
                'campaign_name' => $o['campaignName'], 'adset_name' => $o['adsetName'], 'ad_name' => $o['adName']]),
            'client_user_agent' => $o['userAgent'] ?: null, 'client_ip_address' => $o['ip'] ?: null, 'test_event_code' => ($cfg['test_event_code'] ?? null) ?: null, '_source' => 'call_click']);
        try {
            $r = Registry::invoke('meta-capi', $payload);
            if ($r->error) {
                return ['error' => $r->error['message']];
            }

            return ['ok' => true, 'data' => $r->data];
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage() ?: 'invoke_failed'];
        }
    }

    public function handle(Req $req): Response
    {
        $cors = self::cors($req);
        if ($req->method === 'OPTIONS') {
            return new Response('', 204, $cors);
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'method_not_allowed'], 405, $cors);
        }
        if (! $req->validJson() || ! is_array($body = $req->json())) {
            return Out::json(['error' => 'invalid_json'], 400, $cors);
        }
        $action = $body['action'] ?? null;
        if (! U::t($action)) {
            return Out::json(['error' => 'action_required'], 400, $cors);
        }
        $sb = Sb::admin();

        if ($action === 'link_phone') {
            $sid = (string) ($body['session_id'] ?? '');
            $phone = self::phone((string) ($body['customer_phone'] ?? ''));
            if ($sid === '' || $phone === '') {
                return Out::json(['error' => 'session_and_phone_required'], 400, $cors);
            }
            $sb->from('visitor_attributions')->update(['customer_phone' => $phone, 'last_seen_at' => U::iso()])->eq('session_id', $sid)->get();

            return Out::json(['success' => true], 200, $cors);
        }
        if (! in_array($action, ['track_visit', 'track_call_click', 'track_whatsapp_click'], true)) {
            return Out::json(['error' => 'unknown_action'], 400, $cors);
        }
        if (! U::t($body['session_id'] ?? null) || mb_strlen((string) $body['session_id']) < 8) {
            return Out::json(['error' => 'session_id_required'], 400, $cors);
        }

        $row = $this->row($body, $req);
        $phone = U::t($body['customer_phone'] ?? null) ? self::phone((string) $body['customer_phone']) : null;
        $btn = self::f($body['button_location'] ?? null);
        $existing = $sb->from('visitor_attributions')->select('id, customer_phone, call_clicked')->eq('session_id', $row['session_id'])->maybeSingle()->data ?? null;
        $now = U::iso();
        $isCall = $action === 'track_call_click';
        $isWa = $action === 'track_whatsapp_click';
        $clicked = self::f($body['clicked_phone_number'] ?? null);

        $patch = ['last_seen_at' => $now];
        foreach ($row as $k => $v) {
            if ($k !== 'session_id' && $v !== null && $v !== '') {
                $patch[$k] = $v;
            }
        }
        if ($phone) {
            $patch['customer_phone'] = $phone;
        }
        if ($isCall) {
            $patch['call_clicked'] = true;
            $patch['call_clicked_at'] = $now;
            if ($clicked) {
                $patch['clicked_phone_number'] = $clicked;
            }
            if ($btn) {
                $patch['call_button_location'] = $btn;
                $patch['last_call_button_location'] = $btn;
            }
        }
        if ($isWa) {
            $patch['whatsapp_clicked'] = true;
            $patch['whatsapp_clicked_at'] = $now;
            if ($clicked) {
                $patch['clicked_whatsapp_number'] = $clicked;
            }
            if ($btn) {
                $patch['whatsapp_button_location'] = $btn;
                $patch['last_whatsapp_button_location'] = $btn;
            }
        }
        $saveError = null;
        try {
            $e = $existing ? $sb->from('visitor_attributions')->update($patch)->eq('id', $existing['id'])->get()->error
                : $sb->from('visitor_attributions')->insert([['session_id' => $row['session_id']] + $patch + ['first_seen_at' => $now]])->get()->error;
            $saveError = $e['message'] ?? null;
        } catch (\Throwable $e) {
            $saveError = $e->getMessage() ?: 'save_failed';
        }

        $ctx = fn (string $eventId) => ['eventId' => $eventId, 'fbp' => $row['fbp'], 'fbc' => $row['fbc'], 'ip' => $row['ip_address'], 'userAgent' => $row['user_agent'], 'phone' => $phone ?: ($existing['customer_phone'] ?? null),
            'productId' => $row['product_id'], 'productName' => $row['product_name'], 'landingPageUrl' => $row['landing_page_url'], 'landingPageSlug' => $row['landing_page_slug'], 'phoneClicked' => $clicked,
            'buttonLocation' => $btn, 'trafficSource' => $row['utm_source'], 'campaignName' => $row['utm_campaign'], 'adsetName' => $row['utm_content'], 'adName' => $row['utm_term']];

        $callLogError = null;
        $callEventId = null;
        $capi = null;
        if ($isCall) {
            try {
                $ins = $sb->from('call_click_events')->insert([['session_id' => $row['session_id'], 'phone_number' => $clicked, 'normalized_phone' => $phone ?: null, 'landing_page_slug' => $row['landing_page_slug'],
                    'product_slug' => $row['product_slug'], 'product_id' => $row['product_id'], 'button_location' => $btn, 'fbclid' => $row['fbclid'], 'fbc' => $row['fbc'], 'fbp' => $row['fbp'],
                    'utm_source' => $row['utm_source'], 'utm_medium' => $row['utm_medium'], 'utm_campaign' => $row['utm_campaign'], 'utm_content' => $row['utm_content'], 'utm_term' => $row['utm_term'],
                    'campaign_id' => $row['campaign_id'], 'adset_id' => $row['adset_id'], 'ad_id' => $row['ad_id'], 'event_source_url' => $row['event_source_url'], 'user_agent' => $row['user_agent'],
                    'ip_address' => $row['ip_address'], 'event_id' => self::f($body['event_id'] ?? null)]])->select('id')->maybeSingle();
                $callLogError = $ins->error['message'] ?? null;
                $callEventId = $ins->data['id'] ?? null;
            } catch (\Throwable $e) {
                $callLogError = $e->getMessage() ?: 'log_failed';
            }
            $eventId = (string) (($body['event_id'] ?? null) ?: "call_click:{$row['session_id']}:".U::nowMs());
            $capi = $this->fireContact($sb, $ctx($eventId));
            if ($callEventId) {
                try {
                    $sb->from('call_click_events')->update(['meta_contact_sent' => ($capi['ok'] ?? null) === true, 'meta_response' => $capi, 'error_message' => ($capi['error'] ?? null) ?: ($callLogError ?: $saveError)])->eq('id', $callEventId)->get();
                } catch (\Throwable) {
                }
            }
        }

        $waLogError = null;
        if ($isWa) {
            $eventId = (string) (($body['event_id'] ?? null) ?: "contact_whatsapp:{$row['session_id']}:".U::nowMs());
            $waId = null;
            try {
                $ins = $sb->from('whatsapp_click_events')->upsert([['session_id' => $row['session_id'], 'event_id' => $eventId, 'phone' => $clicked, 'phone_number' => $clicked, 'normalized_phone' => $phone ?: null,
                    'url' => $row['event_source_url'] ?: $row['landing_page_url'], 'landing_page_slug' => $row['landing_page_slug'], 'product_slug' => $row['product_slug'], 'product_id' => $row['product_id'],
                    'product_name' => $row['product_name'], 'button_location' => $btn, 'message_preview' => self::f($body['message_preview'] ?? null), 'fbclid' => $row['fbclid'], 'fbc' => $row['fbc'], 'fbp' => $row['fbp'],
                    'ttclid' => self::f($body['ttclid'] ?? null), 'ttp' => self::f($body['ttp'] ?? null), 'utm_source' => $row['utm_source'], 'utm_medium' => $row['utm_medium'], 'utm_campaign' => $row['utm_campaign'],
                    'utm_content' => $row['utm_content'], 'utm_term' => $row['utm_term'], 'campaign_id' => $row['campaign_id'], 'adset_id' => $row['adset_id'], 'ad_id' => $row['ad_id'], 'referrer' => $row['referrer'],
                    'event_source_url' => $row['event_source_url'], 'user_agent' => $row['user_agent'], 'ip_address' => $row['ip_address'], 'device_type' => $row['device_type']]],
                    ['onConflict' => 'event_id', 'ignoreDuplicates' => false])->select('id')->maybeSingle();
                $waLogError = $ins->error['message'] ?? null;
                $waId = $ins->data['id'] ?? null;
            } catch (\Throwable $e) {
                $waLogError = $e->getMessage() ?: 'log_failed';
            }
            $capi = $this->fireContact($sb, $ctx($eventId));
            if ($waId) {
                try {
                    $sb->from('whatsapp_click_events')->update(['meta_contact_sent' => ($capi['ok'] ?? null) === true, 'meta_response' => $capi, 'error_message' => ($capi['error'] ?? null) ?: ($waLogError ?: $saveError)])->eq('id', $waId)->get();
                } catch (\Throwable) {
                }
            }
        }

        return Out::json(['success' => true, 'action' => $action, 'save_error' => $saveError, 'call_log_error' => $callLogError, 'wa_log_error' => $waLogError, 'capi' => $capi], 200, $cors);
    }
}
