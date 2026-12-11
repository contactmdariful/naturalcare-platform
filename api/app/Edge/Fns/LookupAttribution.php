<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Lib\OrderSource;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of lookup-attribution: staff lookup of the best visitor_attributions match for a phone number (permission manage_orders). */
class LookupAttribution extends EdgeFn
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

    private static function input(array $r): array
    {
        return ['fbclid' => $r['fbclid'] ?? null, 'fbp' => $r['fbp'] ?? null, 'fbc' => $r['fbc'] ?? null, 'utm_source' => $r['utm_source'] ?? null, 'utm_medium' => $r['utm_medium'] ?? null,
            'utm_campaign' => $r['utm_campaign'] ?? null, 'utm_content' => $r['utm_content'] ?? null, 'utm_term' => $r['utm_term'] ?? null, 'referrer' => $r['referrer'] ?? null,
            'user_agent' => $r['user_agent'] ?? null, 'ip_address' => $r['ip_address'] ?? null, 'landing_page_slug' => $r['landing_page_slug'] ?? null, 'product_slug' => $r['product_slug'] ?? null];
    }

    private static function candidate(array $r): array
    {
        $sa = OrderSource::build('phone_call', 'admin_selected_call_match', self::input($r));
        $sa['campaign_id'] = ($r['campaign_id'] ?? null) ?: null;
        $sa['adset_id'] = ($r['adset_id'] ?? null) ?: null;
        $sa['ad_id'] = ($r['ad_id'] ?? null) ?: null;

        return ['session_id' => $r['session_id'] ?? null, 'landing_page_slug' => $r['landing_page_slug'] ?? null, 'landing_page_url' => $r['landing_page_url'] ?? null, 'product_slug' => $r['product_slug'] ?? null,
            'product_name' => $r['product_name'] ?? null, 'traffic_source' => $sa['traffic_source'], 'traffic_medium' => $sa['traffic_medium'], 'campaign_name' => $r['utm_campaign'] ?? null,
            'campaign_id' => $r['campaign_id'] ?? null, 'adset_id' => $r['adset_id'] ?? null, 'ad_id' => $r['ad_id'] ?? null, 'device_type' => $sa['device_type'], 'call_clicked_at' => $r['call_clicked_at'] ?? null,
            'call_button_location' => ($r['call_button_location'] ?? null) ?: (($r['last_call_button_location'] ?? null) ?: null), 'clicked_phone_number' => ($r['clicked_phone_number'] ?? null) ?: null,
            'last_seen_at' => $r['last_seen_at'] ?? null, 'has_fbclid' => ! empty($r['fbclid']), 'has_fbp' => ! empty($r['fbp']), 'has_fbc' => ! empty($r['fbc']), 'source_attribution' => $sa];
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'method_not_allowed'], 405);
        }
        if (! str_starts_with((string) $req->header('authorization'), 'Bearer ')) {
            return Out::json(['error' => 'unauthorized'], 401);
        }
        $u = (new AuthAdmin)->getUser($req->bearer());
        $uid = $u['data']['user']['id'] ?? null;
        if ($u['error'] || ! $uid) {
            return Out::json(['error' => 'unauthorized'], 401);
        }
        $db = Sb::admin();
        if (! $db->rpc('has_permission', ['_user_id' => $uid, '_permission' => 'manage_orders'])->data) {
            return Out::json(['error' => 'forbidden'], 403);
        }
        if (! $req->validJson() || ! is_array($body = $req->json())) {
            return Out::json(['error' => 'invalid_json'], 400);
        }
        $phone = self::phone((string) ($body['phone'] ?? ''));
        $productId = U::t($body['product_id'] ?? null) ? (string) $body['product_id'] : null;
        $slug = U::t($body['landing_page_slug'] ?? null) ? (string) $body['landing_page_slug'] : null;
        if ($phone === '') {
            return Out::json(['error' => 'phone_required'], 400);
        }
        $since28 = U::iso(U::nowMs() - 28 * 86400000);
        $since7 = U::iso(U::nowMs() - 7 * 86400000);

        $rows = $db->from('visitor_attributions')->select('*')->eq('customer_phone', $phone)->gte('last_seen_at', $since28)->order('last_seen_at', ['ascending' => false])->limit(20)->get()->data ?? [];
        $calls = $db->from('call_click_events')->select('*')->eq('normalized_phone', $phone)->gte('clicked_at', $since28)->order('clicked_at', ['ascending' => false])->limit(10)->get()->data ?? [];
        $have = array_flip(array_column($rows, 'session_id'));
        $missing = array_values(array_filter(array_column($calls, 'session_id'), fn ($s) => $s && ! isset($have[$s])));
        $boost = function (array &$r) use ($calls) {
            foreach ($calls as $e) {
                if (($e['session_id'] ?? null) === ($r['session_id'] ?? null)) {
                    $r['call_clicked'] = true;
                    $r['call_clicked_at'] = ($r['call_clicked_at'] ?? null) ?: ($e['clicked_at'] ?? null);
                    $r['call_button_location'] = ($r['call_button_location'] ?? null) ?: ($e['button_location'] ?? null);
                    break;
                }
            }
        };
        if ($missing) {
            foreach ($db->from('visitor_attributions')->select('*')->in('session_id', $missing)->get()->data ?? [] as $r) {
                $boost($r);
                $rows[] = $r;
            }
        }
        foreach ($rows as &$r) {
            $boost($r);
        }
        unset($r);

        $match = null;
        $sa = OrderSource::build('phone_call', 'manual_no_match', ['user_agent' => null, 'ip_address' => null]);
        if ($rows) {
            $scored = array_map(function ($r) use ($productId) {
                $s = 1;
                if (! empty($r['call_clicked']) || ! empty($r['whatsapp_clicked'])) {
                    $s += 5;
                }
                if (! empty($r['fbclid']) || ! empty($r['fbc']) || ! empty($r['fbp'])) {
                    $s += 3;
                }
                if ($productId && ($r['product_id'] ?? null) === $productId) {
                    $s += 2;
                }

                return ['r' => $r, 'score' => $s];
            }, $rows);
            usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);
            $best = $scored[0]['r'];
            $sa = OrderSource::build('phone_call', ! empty($best['call_clicked']) ? 'matched_by_phone_call' : 'matched_by_phone', self::input($best));
            $sa['campaign_id'] = ($best['campaign_id'] ?? null) ?: ($sa['campaign_id'] ?: null);
            $sa['adset_id'] = ($best['adset_id'] ?? null) ?: null;
            $sa['ad_id'] = ($best['ad_id'] ?? null) ?: null;
            $match = ['session_id' => $best['session_id'] ?? null, 'call_clicked' => $best['call_clicked'] ?? null, 'call_clicked_at' => $best['call_clicked_at'] ?? null,
                'call_button_location' => ($best['call_button_location'] ?? null) ?: (($best['last_call_button_location'] ?? null) ?: null), 'clicked_phone_number' => ($best['clicked_phone_number'] ?? null) ?: null,
                'landing_page_url' => $best['landing_page_url'] ?? null, 'landing_page_slug' => $best['landing_page_slug'] ?? null, 'first_seen_at' => $best['first_seen_at'] ?? null, 'last_seen_at' => $best['last_seen_at'] ?? null,
                'campaign_name' => $best['utm_campaign'] ?? null, 'campaign_id' => $best['campaign_id'] ?? null, 'adset_id' => $best['adset_id'] ?? null, 'ad_id' => $best['ad_id'] ?? null,
                'has_fbclid' => ! empty($best['fbclid']), 'has_fbp' => ! empty($best['fbp']), 'has_fbc' => ! empty($best['fbc']), 'attribution_strength' => $sa['attribution_strength'],
                'matched_via_call_event' => (bool) array_filter($calls, fn ($e) => ($e['session_id'] ?? null) === ($best['session_id'] ?? null))];
        }

        $candRows = $db->from('visitor_attributions')->select('*')->or("and(call_clicked.eq.true,call_clicked_at.gte.{$since7}),and(whatsapp_clicked.eq.true,whatsapp_clicked_at.gte.{$since7})")
            ->order('last_seen_at', ['ascending' => false])->limit(20)->get()->data ?? [];
        $seen = [];
        $cands = [];
        foreach ($candRows as $r) {
            if (! empty($r['customer_phone']) && $r['customer_phone'] !== $phone) {
                continue;
            }
            if (isset($seen[$r['session_id']])) {
                continue;
            }
            $seen[$r['session_id']] = true;
            $cands[] = $r;
        }
        $candidates = array_map([self::class, 'candidate'], array_slice($cands, 0, 8));

        $weak = null;
        if (! $match && ! $candidates && ($slug || $productId)) {
            $q = $db->from('landing_campaign_map')->select('*')->eq('is_active', true)->limit(1);
            if ($slug) {
                $q = $q->eq('landing_page_slug', $slug);
            }
            if ($productId) {
                $q = $q->eq('product_id', $productId);
            }
            $m = ($q->get()->data ?? [])[0] ?? null;
            if ($m) {
                $w = OrderSource::build('phone_call', 'mapped_by_landing_page_weak', ['utm_source' => 'facebook', 'utm_campaign' => $m['campaign_name'] ?? null, 'utm_content' => $m['adset_name'] ?? null,
                    'utm_term' => $m['ad_name'] ?? null, 'landing_page_slug' => $m['landing_page_slug'] ?? null, 'user_agent' => null, 'ip_address' => null]);
                $w['campaign_id'] = ($m['campaign_id'] ?? null) ?: null;
                $w['adset_id'] = ($m['adset_id'] ?? null) ?: null;
                $w['ad_id'] = ($m['ad_id'] ?? null) ?: null;
                $w['traffic_medium'] = 'unknown';
                $weak = ['landing_page_slug' => $m['landing_page_slug'] ?? null, 'campaign_id' => $m['campaign_id'] ?? null, 'campaign_name' => $m['campaign_name'] ?? null, 'adset_id' => $m['adset_id'] ?? null,
                    'adset_name' => $m['adset_name'] ?? null, 'ad_id' => $m['ad_id'] ?? null, 'ad_name' => $m['ad_name'] ?? null, 'notes' => $m['notes'] ?? null, 'source_attribution' => $w];
            }
        }

        return Out::json(['match' => $match, 'source_attribution' => $sa, 'candidates' => $candidates, 'weak_mapping' => $weak]);
    }
}
