<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Lib\ResendQueue;
use App\Edge\Lib\Tracking;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of meta-purchase-confirm: admin/service-triggered Facebook Purchase sender (forwards to meta-capi, dedupes, queues retries). */
class MetaPurchaseConfirm extends EdgeFn
{
    private const ALLOWED = ['confirmed', 'shipped', 'delivered'];

    private const BLOCKED = ['pending', 'cancelled', 'returned', 'refunded'];

    /** Shared admin gate: service role, or a user holding admin/super_admin/manager/staff. Returns error text or null. */
    public static function gate(Req $req, Sb $sb): ?string
    {
        if (! str_starts_with((string) $req->header('authorization'), 'Bearer ')) {
            return 'Missing Authorization header';
        }
        if ($req->isServiceRole()) {
            return null;
        }
        $u = (new AuthAdmin)->getUser($req->bearer());
        $uid = $u['data']['user']['id'] ?? null;
        if ($u['error'] || ! $uid) {
            return 'Invalid token';
        }
        // limit(1)+get instead of maybeSingle: a user with several roles must not be locked out by a "multiple rows" error
        $r = $sb->from('user_roles')->select('role')->eq('user_id', $uid)->in('role', ['admin', 'super_admin', 'manager', 'staff'])->limit(1)->get()->data ?? [];

        return $r ? null : 'Admin access required';
    }

    private static function pick(array $a, string ...$keys): ?string
    {
        foreach ($keys as $k) {
            if (! empty($a[$k])) {
                return (string) $a[$k];
            }
        }

        return null;
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'Method not allowed'], 405);
        }
        $sb = Sb::admin();
        if ($err = self::gate($req, $sb)) {
            return Out::json(['error' => $err], 401);
        }
        if (! $req->validJson() || ! is_array($b = $req->json())) {
            return Out::json(['error' => 'invalid_json'], 400);
        }
        $orderId = $b['order_id'] ?? null;
        $force = ! empty($b['force']);
        $actor = $b['actor'] ?? null;
        if (! U::t($orderId)) {
            return Out::json(['error' => 'order_id required', 'code' => 'missing_order_id'], 400);
        }

        $r = $sb->from('orders')->select('id, order_number, status, customer_name, customer_phone, customer_email, total, fbp, fbc, external_id, user_agent, ip_address, attribution_data, metadata, '
            .'source_type, source_platform, source_campaign, source_adset, source_ad, source_session_id, attribution_confidence, attribution_match_method, '
            .'order_source, traffic_source, traffic_medium, campaign_name, purchase_event_id, purchase_event_status, purchase_event_sent_at')->eq('id', $orderId)->maybeSingle();
        $order = $r->data;
        if ($r->error || ! $order) {
            return Out::json(['error' => 'order_not_found', 'code' => 'order_not_found', 'details' => $r->error['message'] ?? null], 404);
        }
        $status = (string) $order['status'];
        if (in_array($status, self::BLOCKED, true)) {
            return Out::json(['success' => false, 'skipped' => true, 'code' => 'order_status_blocks_resend', 'reason' => "order_status_{$status}_blocks_resend", 'status' => $status,
                'message' => "Order is {$status} — Meta Purchase cannot be resent for this state."]);
        }
        if (! $force && $status !== 'confirmed') {
            return Out::json(['success' => false, 'skipped' => true, 'code' => 'order_not_confirmed', 'reason' => 'order_not_confirmed', 'status' => $status,
                'message' => "Order status is \"{$status}\". Use Force resend to override."]);
        }
        if ($force && ! in_array($status, self::ALLOWED, true)) {
            return Out::json(['success' => false, 'skipped' => true, 'code' => 'order_status_not_resendable', 'status' => $status, 'message' => "Order status \"{$status}\" is not resendable even with force."]);
        }
        // A Purchase is sent exactly once per order: never again after success, not even with force (a second send would be counted as a second purchase).
        if (($order['purchase_event_status'] ?? null) === 'sent') {
            return Out::json(['success' => true, 'skipped' => true, 'code' => 'already_sent', 'reason' => 'already_sent', 'message' => 'Meta Purchase already sent for this order.', 'sent_at' => $order['purchase_event_sent_at'] ?? null]);
        }
        $lock = \Illuminate\Support\Facades\Cache::lock('meta-purchase:'.$order['id'], 60);
        if (! $lock->get()) {
            return Out::json(['success' => true, 'skipped' => true, 'code' => 'in_progress', 'reason' => 'in_progress', 'message' => 'Meta Purchase is already being sent for this order.']);
        }
        try {
            $fresh = $sb->from('orders')->select('purchase_event_status, purchase_event_sent_at')->eq('id', $order['id'])->maybeSingle()->data;
            if (($fresh['purchase_event_status'] ?? null) === 'sent') {
                return Out::json(['success' => true, 'skipped' => true, 'code' => 'already_sent', 'reason' => 'already_sent', 'message' => 'Meta Purchase already sent for this order.', 'sent_at' => $fresh['purchase_event_sent_at'] ?? null]);
            }

            return $this->send($req, $sb, $order, $force, $actor);
        } finally {
            $lock->release();
        }
    }

    private function send(Req $req, Sb $sb, array $order, bool $force, mixed $actor): Response
    {
        if ($force) {
            $sb->from('capi_dedupe')->delete()->eq('order_id', $order['id'])->eq('event_name', 'Purchase')->eq('provider', 'meta')->get();
        }

        $cfg = $sb->from('site_settings')->select('value')->eq('key', 'meta_tracking_config')->maybeSingle()->data['value'] ?? [];
        $cfg = is_array($cfg) ? $cfg : [];
        $capiEnabled = ! empty($cfg['server_capi_enabled']);
        $onConfirm = ($cfg['purchase_on_confirm_enabled'] ?? null) !== false;
        $pixel = $cfg['pixel_id'] ?? null;
        $dataset = $cfg['dataset_id'] ?? null;
        $token = $cfg['capi_access_token'] ?? null;
        $testCode = ! empty($cfg['test_event_code']) ? $cfg['test_event_code'] : null;
        if (! $capiEnabled || ! $onConfirm || ! $token || ! ($dataset || $pixel)) {
            $sb->from('orders')->update(['purchase_event_status' => 'skipped', 'purchase_event_error' => 'capi_not_configured'])->eq('id', $order['id'])->get();
            $code = ! $capiEnabled ? 'server_capi_disabled' : (! $onConfirm ? 'feature_disabled' : 'capi_not_configured');

            return Out::json(['success' => false, 'skipped' => true, 'code' => $code, 'reason' => $code, 'message' => 'Meta CAPI is not configured for this project.']);
        }

        $items = $sb->from('order_items')->select('product_id, product_name, product_price, quantity')->eq('order_id', $order['id'])->get()->data ?? [];
        $attr = is_array($order['attribution_data'] ?? null) ? $order['attribution_data'] : [];
        $meta = is_array($order['metadata'] ?? null) ? $order['metadata'] : [];
        $attrSource = 'order_attribution';
        $matchedAb = null;
        $matchedSid = null;
        $vIp = null;
        $vUa = null;
        $callAt = null;

        $d = (string) preg_replace('/\D/', '', (string) ($order['customer_phone'] ?? ''));
        $phone = $d === '' ? '' : (str_starts_with($d, '880') ? $d : (str_starts_with($d, '0') ? '880'.substr($d, 1) : '880'.$d));

        $sa = is_array($meta['source_attribution'] ?? null) ? $meta['source_attribution'] : [];
        $adminPicked = ($sa['attribution_source'] ?? null) === 'admin_selected_call_match';
        if ($adminPicked) {
            $attr = array_merge($attr, array_filter([
                'fbp' => $sa['fbp'] ?? null ?: ($attr['fbp'] ?? null), 'fbc' => $sa['fbc'] ?? null ?: ($attr['fbc'] ?? null), 'fbclid' => $sa['fbclid'] ?? null ?: ($attr['fbclid'] ?? null),
                'utm_campaign' => $sa['campaign_name'] ?? null ?: ($attr['utm_campaign'] ?? null), 'utm_content' => $sa['adset_name'] ?? null ?: ($attr['utm_content'] ?? null),
                'utm_term' => $sa['ad_name'] ?? null ?: ($attr['utm_term'] ?? null), 'user_agent' => $sa['original_user_agent'] ?? null ?: ($attr['user_agent'] ?? null),
            ], fn ($v) => $v !== null));
            $attrSource = 'admin_selected_call_match';
            $vIp = ($sa['original_ip'] ?? null) ?: null;
            $vUa = ($sa['original_user_agent'] ?? null) ?: null;
            $attr['landing_page_slug'] = ($sa['landing_page_slug'] ?? null) ?: ($attr['landing_page_slug'] ?? null);
        }

        $hasFb = ! empty($attr['fbp']) || ! empty($attr['fbc']) || ! empty($order['fbp']) || ! empty($order['fbc']);
        if (! $adminPicked && ! $hasFb && $phone !== '') {
            $since = U::iso(U::nowMs() - 28 * 86400000);
            // abandoned_checkouts has no `metadata` column in the live schema (original select always failed); the attribution lives in `attribution`
            $ab = ($sb->from('abandoned_checkouts')->select('id, attribution, ip_address, user_agent')->eq('customer_phone', $phone)->gte('created_at', $since)->order('updated_at', ['ascending' => false])->limit(1)->get()->data ?? [])[0] ?? null;
            $abAttr = is_array($ab['attribution'] ?? null) ? $ab['attribution'] : null;
            if ($abAttr && (! empty($abAttr['fbp']) || ! empty($abAttr['fbc']) || ! empty($abAttr['fbclid']) || ! empty($abAttr['utm_source']))) {
                $attr = $attr + $abAttr;
                foreach ($abAttr as $k => $v) {
                    if (! isset($attr[$k]) || $attr[$k] === null || $attr[$k] === '') {
                        $attr[$k] = $v;
                    }
                }
                $attrSource = 'matched_by_phone';
                $matchedAb = $ab['id'] ?? null;
                $vIp = ($ab['ip_address'] ?? null) ?: null;
                $vUa = ($ab['user_agent'] ?? null) ?: null;
            }
            if ($attrSource === 'order_attribution' || $attrSource === 'matched_by_phone') {
                $vis = ($sb->from('visitor_attributions')->select('session_id, fbp, fbc, fbclid, utm_source, utm_medium, utm_campaign, utm_content, utm_term, landing_page_url, landing_page_slug, ip_address, user_agent, call_clicked, call_clicked_at, last_seen_at')
                    ->eq('customer_phone', $phone)->gte('last_seen_at', $since)->order('call_clicked', ['ascending' => false])->order('last_seen_at', ['ascending' => false])->limit(1)->get()->data ?? [])[0] ?? null;
                if ($vis && (! empty($vis['fbp']) || ! empty($vis['fbc']) || ! empty($vis['fbclid']))) {
                    foreach (['fbp', 'fbc', 'fbclid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'landing_page_url', 'user_agent'] as $k) {
                        $attr[$k] = ($vis[$k] ?? null) ?: ($attr[$k] ?? null);
                    }
                    $attr['event_source_url'] = ($vis['landing_page_url'] ?? null) ?: ($attr['event_source_url'] ?? null);
                    $attrSource = ! empty($vis['call_clicked']) ? 'matched_by_phone_call' : 'matched_by_visit';
                    $matchedSid = $vis['session_id'] ?? null;
                    $vIp = $vIp ?: ($vis['ip_address'] ?? null);
                    $vUa = $vUa ?: ($vis['user_agent'] ?? null);
                    $callAt = $vis['call_clicked_at'] ?? null;
                    $attr['landing_page_slug'] = ($vis['landing_page_slug'] ?? null) ?: ($attr['landing_page_slug'] ?? null);
                }
            }
            if ($attrSource === 'order_attribution') {
                $attrSource = 'manual_no_match';
            }
        }

        $orderNumber = ($order['order_number'] ?? null) ?: $order['id'];
        $base = ! empty($order['purchase_event_id']) ? explode(':resend-', (string) $order['purchase_event_id'])[0] : '';
        $base = $base !== '' ? $base : "purchase:{$orderNumber}";
        $eventId = $base; // constant per order so Meta deduplicates any retry
        $srcUrl = self::pick($attr, 'event_source_url', 'landing_page_url', 'first_visited_url') ?: 'https://naturalcareltd.com';

        $userData = array_filter(['fbp' => ($order['fbp'] ?? null) ?: ($attr['fbp'] ?? null), 'fbc' => ($order['fbc'] ?? null) ?: ($attr['fbc'] ?? null), 'ph' => $order['customer_phone'] ?? null,
            'fn' => $order['customer_name'] ?? null, 'em' => ($order['customer_email'] ?? null) ?: null, 'country' => 'bd', 'external_id' => ($order['external_id'] ?? null) ?: null], fn ($v) => $v !== null);

        $strength = ['matched_by_phone_call' => 'strong', 'matched_by_checkout' => 'strong', 'matched_by_phone' => 'medium', 'admin_selected_call_match' => 'admin_selected', 'mapped_by_landing_page_weak' => 'weak', 'manual_no_match' => 'none'];
        $sAttrSrc = ($sa['attribution_source'] ?? null) ?: $attrSource;
        $or = fn (...$v) => array_values(array_filter($v, fn ($x) => $x !== null && $x !== '' && $x !== false))[0] ?? null;
        $cd = [
            'currency' => 'BDT', 'value' => Tracking::safeNumericValue($order['total'] ?? null) ?? 0, 'content_type' => 'product',
            'content_ids' => array_values(array_filter(array_column($items, 'product_id'))), 'content_name' => $items[0]['product_name'] ?? null,
            'contents' => array_map(fn ($i) => ['id' => $i['product_id'], 'quantity' => $i['quantity'], 'item_price' => (float) ($i['product_price'] ?? 0)], $items),
            'num_items' => array_sum(array_map(fn ($i) => (int) ($i['quantity'] ?? 0), $items)), 'order_id' => $orderNumber, 'order_number' => $orderNumber,
            'order_source' => $or($order['order_source'] ?? null, $sa['order_source'] ?? null), 'traffic_source' => $or($order['traffic_source'] ?? null, $sa['traffic_source'] ?? null),
            'traffic_medium' => $or($order['traffic_medium'] ?? null, $sa['traffic_medium'] ?? null), 'campaign_id' => $or($sa['campaign_id'] ?? null, $attr['campaign_id'] ?? null),
            'campaign_name' => $or($order['source_campaign'] ?? null, $order['campaign_name'] ?? null, $sa['campaign_name'] ?? null, $attr['campaign_name'] ?? null, $attr['utm_campaign'] ?? null),
            'adset_id' => $or($sa['adset_id'] ?? null, $attr['adset_id'] ?? null), 'adset_name' => $or($order['source_adset'] ?? null, $sa['adset_name'] ?? null, $attr['adset_name'] ?? null, $attr['utm_content'] ?? null),
            'ad_id' => $or($sa['ad_id'] ?? null, $attr['ad_id'] ?? null), 'ad_name' => $or($order['source_ad'] ?? null, $sa['ad_name'] ?? null, $attr['ad_name'] ?? null, $attr['utm_term'] ?? null),
            'placement' => $or($attr['placement'] ?? null), 'landing_page_slug' => $or($sa['landing_page_slug'] ?? null, $attr['landing_page_slug'] ?? null), 'product_slug' => $or($sa['product_slug'] ?? null),
            'attribution_source' => $or($sa['attribution_source'] ?? null, $attrSource), 'attribution_strength' => $or($sa['attribution_strength'] ?? null, $strength[$sAttrSrc] ?? null),
        ];

        $actionMap = ['website' => 'website', 'messenger' => 'chat', 'whatsapp' => 'chat', 'phone_call' => 'phone_call', 'manual_admin' => 'physical_store', 'repeat_customer' => 'website'];
        $sourceType = $order['source_type'] ?? null;
        $matchedWeb = $attrSource !== 'manual_no_match' && (! empty($attr['fbp']) || ! empty($attr['fbc']) || ! empty($order['fbp']) || ! empty($order['fbc']))
            && ($vUa || ! empty($order['user_agent']) || ! empty($attr['user_agent']));
        $actionSource = $matchedWeb ? 'website' : ($actionMap[$sourceType ?? ''] ?? 'website');

        if (! $force) {
            $dd = $sb->from('capi_dedupe')->select('id')->eq('order_id', $order['id'])->eq('event_name', 'Purchase')->eq('action_source', $actionSource)->eq('provider', 'meta')->maybeSingle()->data ?? null;
            if ($dd) {
                return Out::json(['success' => true, 'skipped' => true, 'code' => 'capi_dedupe_hit', 'reason' => 'capi_dedupe_hit', 'message' => 'Duplicate resend blocked. Use Force to override.', 'event_id' => $eventId]);
            }
        }
        $cd['source_type'] = $sourceType ?: null;
        $cd['source_platform'] = ($order['source_platform'] ?? null) ?: null;
        $cd['attribution_confidence'] = ($order['attribution_confidence'] ?? null) ?: null;
        $cd['attribution_match_method'] = ($order['attribution_match_method'] ?? null) ?: null;
        $cd = array_filter($cd, fn ($v) => $v !== null);

        $payload = array_filter(['event_name' => 'Purchase', 'event_id' => $eventId, 'event_time' => intdiv(U::nowMs(), 1000), 'event_source_url' => $srcUrl, 'action_source' => $actionSource,
            'user_data' => $userData, 'custom_data' => $cd, 'client_user_agent' => $or($vUa, $order['user_agent'] ?? null, $attr['user_agent'] ?? null), 'client_ip_address' => $or($vIp, $order['ip_address'] ?? null),
            'test_event_code' => $testCode, '_source' => 'db_trigger'], fn ($v) => $v !== null);

        $inv = Registry::invoke('meta-capi', $payload);
        $resp = is_array($inv->data) ? $inv->data : null;
        $invErr = $inv->error ? ($inv->error['message'] ?? 'invoke_failed') : null;
        $sentOk = ! $invErr && ($resp['success'] ?? null) === true;

        $createdVia = $meta['created_via'] ?? 'secure_checkout';
        $oSource = $meta['order_source'] ?? ($createdVia === 'admin_manual' ? 'phone_call' : 'website_checkout');
        $now = U::iso();
        $match = ['order_source' => $oSource, 'attribution_source' => $attrSource, 'matched_abandoned_id' => $matchedAb, 'matched_session_id' => $matchedSid, 'fbp' => ($attr['fbp'] ?? null) ?: ($order['fbp'] ?? null),
            'fbc' => ($attr['fbc'] ?? null) ?: ($order['fbc'] ?? null), 'fbclid' => ($attr['fbclid'] ?? null) ?: null, 'utm_source' => ($attr['utm_source'] ?? null) ?: null, 'utm_medium' => ($attr['utm_medium'] ?? null) ?: null,
            'utm_campaign' => ($attr['utm_campaign'] ?? null) ?: null, 'utm_content' => ($attr['utm_content'] ?? null) ?: null, 'utm_term' => ($attr['utm_term'] ?? null) ?: null,
            'landing_page_url' => ($attr['landing_page_url'] ?? null) ?: null, 'landing_page_slug' => ($attr['landing_page_slug'] ?? null) ?: null, 'event_source_url' => $srcUrl, 'call_clicked_at' => $callAt,
            'original_user_agent' => $or($vUa, $order['user_agent'] ?? null), 'original_ip' => $or($vIp, $order['ip_address'] ?? null), 'matched_at' => $now];
        $proof = ['at' => $now, 'ok' => $sentOk, 'test_event_code_used' => $testCode, 'events_received' => $resp['meta_response']['events_received'] ?? null,
            'fbtrace_id' => $or($resp['fbtrace_id'] ?? null, $resp['meta_response']['fbtrace_id'] ?? null), 'attribution_source' => $attrSource,
            'has_fbp_fbc' => $hasFb || ! empty($attr['fbp']) || ! empty($attr['fbc']), 'error' => $sentOk ? null : ($invErr ?: ($resp['meta_response']['error']['message'] ?? null))];
        $merged = array_merge($meta, ['attribution_match' => $match, 'meta_purchase' => $proof]);

        if ($sentOk) {
            $sb->from('orders')->update(['purchase_event_status' => 'sent', 'purchase_event_sent_at' => $now, 'purchase_event_id' => $eventId, 'purchase_event_error' => null, 'metadata' => $merged])->eq('id', $order['id'])->get();
            $sb->from('capi_dedupe')->insert([['order_id' => $order['id'], 'event_name' => 'Purchase', 'action_source' => $actionSource, 'provider' => 'meta']])->get();

            return Out::json(['success' => true, 'status' => 'sent', 'event_id' => $eventId, 'action_source' => $actionSource, 'meta_response' => $resp['meta_response'] ?? null, 'proof' => $proof]);
        }
        $errMsg = $invErr ?: ($resp['meta_response']['error']['message'] ?? null) ?: ($resp['reason'] ?? null) ?: 'capi_send_failed';
        $sb->from('orders')->update(['purchase_event_status' => 'failed', 'purchase_event_id' => $eventId, 'purchase_event_error' => mb_substr((string) $errMsg, 0, 500), 'metadata' => $merged])->eq('id', $order['id'])->get();
        ResendQueue::enqueue($sb, ['platform' => 'meta', 'event_name' => 'Purchase', 'event_id' => $eventId, 'payload' => $payload, 'order_id' => $order['id'], 'last_error' => $errMsg,
            'last_response' => $resp['meta_response'] ?? null, 'actor' => $actor]);

        return Out::json(['success' => false, 'status' => 'failed', 'code' => 'provider_error', 'event_id' => $eventId, 'error' => $errMsg, 'message' => "Meta CAPI send failed: {$errMsg}", 'queued_retry' => true,
            'meta_response' => $resp['meta_response'] ?? null]);
    }
}
