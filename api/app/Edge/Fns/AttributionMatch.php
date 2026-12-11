<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of attribution-match: admin-only canonical matcher (session → call click → messenger lead → repeat customer → landing slug). */
class AttributionMatch extends EdgeFn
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

    private static function platform(array $r, string $fallback): string
    {
        if (! empty($r['source_platform'])) {
            return $r['source_platform'];
        }
        if (! empty($r['ttclid'])) {
            return 'tiktok';
        }
        if (! empty($r['fbclid']) || ! empty($r['fbc']) || ! empty($r['fbp'])) {
            return 'facebook';
        }

        return $fallback;
    }

    private static function result(string $type, string $platform, ?array $r, string $method, string $conf, bool $fromRow = true): array
    {
        return ['source_type' => $type, 'source_platform' => $platform, 'source_campaign' => $r['campaign_name'] ?? null, 'source_adset' => null, 'source_ad' => null,
            'source_session_id' => $r['session_id'] ?? null, 'landing_page_slug' => $r['landing_page_slug'] ?? null, 'fbp' => $r['fbp'] ?? null, 'fbc' => $r['fbc'] ?? null,
            'fbclid' => $r['fbclid'] ?? null, 'ttclid' => $r['ttclid'] ?? null, 'match_method' => $method, 'confidence' => $conf];
    }

    private static function empty(string $type, string $platform, ?string $slug, string $method, string $conf): array
    {
        return ['source_type' => $type, 'source_platform' => $platform, 'source_campaign' => null, 'source_adset' => null, 'source_ad' => null, 'source_session_id' => null, 'landing_page_slug' => $slug,
            'fbp' => null, 'fbc' => null, 'fbclid' => null, 'ttclid' => null, 'match_method' => $method, 'confidence' => $conf];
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
        $admin = Sb::admin();
        if (! $admin->rpc('is_admin', ['_user_id' => $uid])->data) {
            return Out::json(['error' => 'forbidden'], 403);
        }
        if (! $req->validJson() || ! is_array($b = $req->json())) {
            return Out::json(['error' => 'invalid_json'], 400);
        }
        $phone = self::phone((string) ($b['phone'] ?? ''));
        $sid = U::t($b['session_id'] ?? null) ? (string) $b['session_id'] : null;
        $hint = U::t($b['source_hint'] ?? null) ? (string) $b['source_hint'] : null;
        $slug = U::t($b['landing_page_slug'] ?? null) ? (string) $b['landing_page_slug'] : null;
        $now = U::nowMs();
        $since24 = U::iso($now - 86400000);
        $since7 = U::iso($now - 7 * 86400000);
        $since30 = U::iso($now - 30 * 86400000);
        $first = fn ($q) => ($q->get()->data ?? [])[0] ?? null;
        $msgType = fn (array $r) => $hint ?: (($r['source_platform'] ?? null) === 'whatsapp' ? 'whatsapp' : 'messenger');

        if ($sid) {
            $r = $first($admin->from('messenger_leads')->select('*')->eq('session_id', $sid)->order('created_at', ['ascending' => false])->limit(1));
            if ($r) {
                return Out::json(self::result($msgType($r), self::platform($r, 'facebook'), $r, 'session', 'high'));
            }
            $r = $first($admin->from('call_click_events')->select('*')->eq('session_id', $sid)->order('created_at', ['ascending' => false])->limit(1));
            if ($r) {
                return Out::json(self::result('phone_call', self::platform($r, 'direct'), $r, 'session', 'high'));
            }
        }
        if ($phone !== '') {
            $r = $first($admin->from('call_click_events')->select('*')->eq('phone', $phone)->gte('created_at', $since24)->order('created_at', ['ascending' => false])->limit(1));
            if ($r) {
                return Out::json(self::result('phone_call', self::platform($r, 'direct'), $r, 'call_session', 'high'));
            }
            $r = $first($admin->from('messenger_leads')->select('*')->eq('phone', $phone)->gte('created_at', $since7)->order('created_at', ['ascending' => false])->limit(1));
            if ($r) {
                return Out::json(self::result($msgType($r), self::platform($r, 'facebook'), $r, 'messenger', 'medium'));
            }
            $prior = $first($admin->from('orders')->select('id,source_platform,source_campaign,landing_page_id')->eq('customer_phone', preg_replace('/^880/', '0', $phone))->eq('status', 'delivered')
                ->gte('created_at', $since30)->order('created_at', ['ascending' => false])->limit(1));
            if ($prior) {
                return Out::json(['source_type' => 'repeat_customer', 'source_platform' => ($prior['source_platform'] ?? null) ?: 'direct', 'source_campaign' => ($prior['source_campaign'] ?? null) ?: null,
                    'source_adset' => null, 'source_ad' => null, 'source_session_id' => null, 'landing_page_slug' => null, 'fbp' => null, 'fbc' => null, 'fbclid' => null, 'ttclid' => null, 'match_method' => 'repeat', 'confidence' => 'medium']);
            }
        }
        if ($slug) {
            return Out::json(self::empty($hint ?: 'manual_admin', 'unknown', $slug, 'landing', 'weak'));
        }

        return Out::json(self::empty($hint ?: 'manual_admin', 'unknown', null, 'none', 'none'));
    }
}
