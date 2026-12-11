<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\ResendQueue;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of tiktok-purchase-confirm: admin/service-triggered TikTok CompletePayment sender (forwards to tiktok-events-api). */
class TiktokPurchaseConfirm extends EdgeFn
{
    private const ALLOWED = ['confirmed', 'shipped', 'delivered'];

    private const BLOCKED = ['pending', 'cancelled', 'returned', 'refunded'];

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'Method not allowed'], 405);
        }
        $sb = Sb::admin();
        if ($err = MetaPurchaseConfirm::gate($req, $sb)) {
            return Out::json(['error' => $err], 401);
        }
        if (! $req->validJson() || ! is_array($b = $req->json())) {
            return Out::json(['error' => 'invalid_json'], 400);
        }
        $orderId = $b['order_id'] ?? null;
        $force = ! empty($b['force']);
        if (! U::t($orderId)) {
            return Out::json(['error' => 'order_id required', 'code' => 'missing_order_id'], 400);
        }
        $r = $sb->from('orders')->select('id, order_number, status, customer_name, customer_phone, customer_email, total, external_id, user_agent, ip_address, attribution_data, metadata, source_type, source_platform, source_campaign, source_adset, source_ad, '
            .'attribution_confidence, attribution_match_method, tiktok_purchase_event_id, tiktok_purchase_status, tiktok_purchase_sent_at')->eq('id', $orderId)->maybeSingle();
        $order = $r->data;
        if ($r->error || ! $order) {
            return Out::json(['error' => 'order_not_found', 'code' => 'order_not_found', 'details' => $r->error['message'] ?? null], 404);
        }
        $status = (string) $order['status'];
        if (in_array($status, self::BLOCKED, true)) {
            return Out::json(['success' => false, 'skipped' => true, 'code' => 'order_status_blocks_resend', 'status' => $status, 'message' => "Order is {$status} — TikTok CompletePayment cannot be resent."]);
        }
        if (! $force && $status !== 'confirmed') {
            return Out::json(['success' => false, 'skipped' => true, 'code' => 'order_not_confirmed', 'status' => $status, 'message' => "Order status is \"{$status}\". Use Force resend to override."]);
        }
        if ($force && ! in_array($status, self::ALLOWED, true)) {
            return Out::json(['success' => false, 'skipped' => true, 'code' => 'order_status_not_resendable', 'status' => $status, 'message' => "Order status \"{$status}\" is not resendable even with force."]);
        }
        if (($order['tiktok_purchase_status'] ?? null) === 'sent' && ! $force) {
            return Out::json(['success' => true, 'skipped' => true, 'code' => 'already_sent', 'reason' => 'already_sent', 'message' => 'TikTok CompletePayment already sent. Use Force to resend.', 'sent_at' => $order['tiktok_purchase_sent_at'] ?? null]);
        }
        $cfg = $sb->from('site_settings')->select('value')->eq('key', 'tiktok_tracking_config')->maybeSingle()->data['value'] ?? [];
        $cfg = is_array($cfg) ? $cfg : [];
        $enabled = ! empty($cfg['events_api_enabled']);
        $onConfirm = ($cfg['purchase_on_confirm_enabled'] ?? null) !== false;
        if (! $enabled || ! $onConfirm || empty($cfg['access_token']) || empty($cfg['pixel_id'])) {
            $code = ! $enabled ? 'tiktok_eapi_disabled' : (! $onConfirm ? 'feature_disabled' : 'tiktok_eapi_not_configured');

            return Out::json(['success' => false, 'skipped' => true, 'code' => $code, 'reason' => $code, 'message' => 'TikTok Events API is not configured for this project.']);
        }
        if ($force) {
            $sb->from('capi_dedupe')->delete()->eq('order_id', $order['id'])->eq('event_name', 'CompletePayment')->eq('provider', 'tiktok')->get();
        }
        $items = $sb->from('order_items')->select('product_id, product_name, product_price, quantity')->eq('order_id', $order['id'])->get()->data ?? [];
        $attr = is_array($order['attribution_data'] ?? null) ? $order['attribution_data'] : [];
        $orderNumber = ($order['order_number'] ?? null) ?: $order['id'];
        $eventId = ($order['tiktok_purchase_event_id'] ?? null) ?: "purchase:{$orderNumber}";
        $srcUrl = ($attr['event_source_url'] ?? null) ?: (($attr['landing_page_url'] ?? null) ?: (($attr['first_visited_url'] ?? null) ?: 'https://naturalcareltd.com'));
        $map = ['website' => 'web', 'messenger' => 'chat', 'whatsapp' => 'chat', 'phone_call' => 'phone', 'manual_admin' => 'offline', 'repeat_customer' => 'web'];
        $sourceType = $order['source_type'] ?? null;
        $eventSource = $map[$sourceType ?? ''] ?? 'web';
        if (! $force) {
            $dd = $sb->from('capi_dedupe')->select('id')->eq('order_id', $order['id'])->eq('event_name', 'CompletePayment')->eq('action_source', $eventSource)->eq('provider', 'tiktok')->maybeSingle()->data ?? null;
            if ($dd) {
                return Out::json(['success' => true, 'skipped' => true, 'code' => 'capi_dedupe_hit', 'reason' => 'capi_dedupe_hit', 'message' => 'Duplicate resend blocked. Use Force to override.', 'event_id' => $eventId]);
            }
        }
        $nn = fn (array $a) => array_filter($a, fn ($v) => $v !== null && $v !== '');
        $payload = ['event_name' => 'CompletePayment', 'event_id' => $eventId, 'event_time' => intdiv(U::nowMs(), 1000), 'event_source_url' => $srcUrl, 'event_source' => $eventSource,
            'user_data' => $nn(['phone' => $order['customer_phone'] ?? null, 'email' => $order['customer_email'] ?? null, 'external_id' => ($order['external_id'] ?? null) ?: ($order['customer_phone'] ?? null),
                'ttclid' => $attr['ttclid'] ?? null, 'ttp' => $attr['ttp'] ?? null, 'user_agent' => ($order['user_agent'] ?? null) ?: ($attr['user_agent'] ?? null), 'ip' => $order['ip_address'] ?? null]),
            'properties' => $nn(['currency' => 'BDT', 'value' => (float) ($order['total'] ?? 0), 'content_type' => 'product',
                'contents' => array_map(fn ($i) => ['content_id' => $i['product_id'], 'content_name' => $i['product_name'], 'price' => (float) ($i['product_price'] ?? 0), 'quantity' => $i['quantity']], $items),
                'order_id' => $orderNumber, 'source_type' => $sourceType, 'source_platform' => $order['source_platform'] ?? null, 'attribution_confidence' => $order['attribution_confidence'] ?? null,
                'attribution_match_method' => $order['attribution_match_method'] ?? null])];
        $inv = Registry::invoke('tiktok-events-api', $payload);
        $resp = is_array($inv->data) ? $inv->data : null;
        $invErr = $inv->error ? ($inv->error['message'] ?? 'invoke_failed') : null;
        if (! $invErr && ($resp['ok'] ?? null) === true) {
            $sb->from('orders')->update(['tiktok_purchase_status' => 'sent', 'tiktok_purchase_sent_at' => U::iso(), 'tiktok_purchase_event_id' => $eventId, 'tiktok_purchase_error' => null])->eq('id', $order['id'])->get();
            $sb->from('capi_dedupe')->insert([['order_id' => $order['id'], 'event_name' => 'CompletePayment', 'action_source' => $eventSource, 'provider' => 'tiktok']])->get();

            return Out::json(['success' => true, 'status' => 'sent', 'event_id' => $eventId, 'tiktok_response' => $resp['result'] ?? null]);
        }
        $errMsg = $invErr ?: (($resp['result']['message'] ?? null) ?: (($resp['error'] ?? null) ?: 'tiktok_send_failed'));
        $errMsg = is_string($errMsg) ? $errMsg : json_encode($errMsg);
        $sb->from('orders')->update(['tiktok_purchase_status' => 'failed', 'tiktok_purchase_event_id' => $eventId, 'tiktok_purchase_error' => mb_substr($errMsg, 0, 500)])->eq('id', $order['id'])->get();
        ResendQueue::enqueue($sb, ['platform' => 'tiktok', 'event_name' => 'CompletePayment', 'event_id' => $eventId, 'payload' => $payload, 'order_id' => $order['id'], 'last_error' => $errMsg,
            'last_response' => $resp['result'] ?? null, 'actor' => $b['actor'] ?? null]);

        return Out::json(['success' => false, 'status' => 'failed', 'code' => 'provider_error', 'event_id' => $eventId, 'error' => $errMsg, 'message' => "TikTok send failed: {$errMsg}", 'queued_retry' => true, 'tiktok_response' => $resp['result'] ?? null]);
    }
}
