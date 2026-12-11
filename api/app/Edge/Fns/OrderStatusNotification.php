<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Lib\ResendQueue;
use App\Edge\Lib\Sms;
use App\Edge\Lib\Tracking;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of order-status-notification: customer/admin SMS + Meta CAPI / TikTok EAPI lifecycle events. */
class OrderStatusNotification extends EdgeFn
{
    private const TEMPLATES = [
        'pending' => ['en' => 'Hello {name}, thank you for your order! Your order #{order_number} has been received and is being processed. We\'ll confirm it shortly. - {store_name}',
            'bn' => 'প্রিয় {name}, আপনার অর্ডারের জন্য ধন্যবাদ! আপনার অর্ডার #{order_number} সফলভাবে গ্রহণ করা হয়েছে এবং প্রক্রিয়াধীন রয়েছে। শীঘ্রই নিশ্চিত করা হবে। - {store_name}'],
        'confirmed' => ['en' => 'Great news {name}! Your order #{order_number} has been confirmed and is being prepared for shipping. - {store_name}',
            'bn' => 'সুখবর {name}! আপনার অর্ডার #{order_number} নিশ্চিত হয়েছে এবং শিপমেন্টের জন্য প্রস্তুত করা হচ্ছে। - {store_name}'],
        'shipped' => ['en' => 'Hello {name}, your order #{order_number} is on its way! Track here: {tracking_link} - {store_name}',
            'bn' => 'প্রিয় {name}, আপনার অর্ডার #{order_number} পাঠানো হয়েছে! ট্র্যাক করুন: {tracking_link} - {store_name}'],
        'out_for_delivery' => ['en' => 'Hello {name}, your order #{order_number} is out for delivery today. Please keep your phone nearby. - {store_name}',
            'bn' => 'প্রিয় {name}, আপনার অর্ডার #{order_number} আজ ডেলিভারি হবে। অনুগ্রহ করে ফোন কাছে রাখুন। - {store_name}'],
        'delivered' => ['en' => 'Hello {name}, your order #{order_number} has been delivered. Thank you for shopping with {store_name}!',
            'bn' => 'প্রিয় {name}, আপনার অর্ডার #{order_number} সফলভাবে ডেলিভারি হয়েছে। {store_name} এ কেনাকাটার জন্য ধন্যবাদ!'],
        'cancelled' => ['en' => 'Hello {name}, your order #{order_number} has been cancelled. For any questions please contact {store_name}.',
            'bn' => 'প্রিয় {name}, আপনার অর্ডার #{order_number} বাতিল করা হয়েছে। যেকোনো প্রশ্নের জন্য {store_name} এ যোগাযোগ করুন।'],
        'returned' => ['en' => 'Hello {name}, your order #{order_number} has been returned. Please contact {store_name} for assistance.',
            'bn' => 'প্রিয় {name}, আপনার অর্ডার #{order_number} ফেরত এসেছে। সহায়তার জন্য {store_name} এ যোগাযোগ করুন।'],
        'advance_payment_received' => ['en' => 'Hello {name}, we have received your advance payment for order #{order_number}. Your order is confirmed. - {store_name}',
            'bn' => 'প্রিয় {name}, আপনার অর্ডার #{order_number} এর জন্য অগ্রিম পেমেন্ট গ্রহণ করা হয়েছে। আপনার অর্ডার নিশ্চিত হয়েছে। - {store_name}'],
    ];

    private const EVENT_MAP = ['confirmed' => 'OrderConfirmed', 'shipped' => 'OrderShipping', 'delivered' => 'CompleteDelivery', 'cancelled' => 'CancelOrder', 'returned' => 'ReturnOrder'];

    private static function trackingLink(?string $courier, ?string $code, ?string $consignment, string $orderNumber, string $domain): string
    {
        if ($code && $courier) {
            switch (strtolower($courier)) {
                case 'steadfast':
                    return "https://steadfast.com.bd/t/{$code}";
                case 'pathao':
                    return 'https://merchant.pathao.com/tracking?consignment_id='.($consignment ?: $code);
                case 'redx':
                    return "https://redx.com.bd/track-parcel/?trackId={$code}";
            }
        }

        return "https://{$domain}/track-order?order={$orderNumber}";
    }

    private static function build(string $tpl, array $d): string
    {
        $safe = fn ($v, string $fb = '') => ($v === null || is_array($v) || is_object($v)) ? $fb : (string) $v;
        $out = strtr($tpl, ['{name}' => $safe($d['name'] ?? null, 'Customer'), '{order_number}' => $safe($d['order_number'] ?? null), '{tracking_code}' => $safe($d['tracking_code'] ?? null, 'N/A'),
            '{tracking_link}' => $safe($d['tracking_link'] ?? null), '{store_name}' => $safe($d['store_name'] ?? null, 'Our Store')]);
        $out = preg_replace('/\{[a-z_]+\}/i', '', $out);

        return trim(preg_replace('/\s{2,}/u', ' ', $out));
    }

    private function authorized(Req $req, Sb $sb): ?string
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
        $role = $sb->from('user_roles')->select('role')->eq('user_id', $uid)->in('role', ['admin', 'super_admin', 'manager', 'staff'])->maybeSingle()->data;

        return $role ? null : 'Admin access required';
    }

    private function logSms(Sb $sb, array $row): void
    {
        try {
            $sb->from('sms_logs')->insert([$row])->get();
        } catch (\Throwable $e) {
            error_log('Failed to log SMS: '.$e->getMessage());
        }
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
        try {
            if (! $req->validJson() || ! is_array($b = $req->json())) {
                throw new \RuntimeException('Unexpected end of JSON input');
            }
            $orderId = $b['order_id'] ?? null;
            $orderNumber = $b['order_number'] ?? null;
            $newStatus = $b['new_status'] ?? null;
            $trackingCode = $b['tracking_code'] ?? null;
            $force = ! empty($b['force']);
            $actor = $b['actor'] ?? null;

            // New orders ("pending") come from checkout without staff credentials; every other status needs staff / service role.
            if ($newStatus !== 'pending' && ($err = $this->authorized($req, $sb))) {
                return Out::json(['error' => $err, 'code' => 'unauthorized'], 401);
            }
            if ((! $orderId && ! $orderNumber) || ! $newStatus) {
                return Out::json(['error' => 'order_id or order_number, and new_status are required', 'code' => 'missing_params'], 400);
            }
            $template = self::TEMPLATES[$newStatus] ?? null;
            $cfg = $sb->from('site_settings')->select('value')->eq('key', 'sms_config')->maybeSingle()->data['value'] ?? null;
            $smsAvailable = $cfg && ! empty($cfg['is_enabled']) && ! empty($cfg['api_key']) && ! empty($cfg['sender_id']);

            $oq = $sb->from('orders')->select('id, order_number, customer_name, customer_phone, tracking_code, consignment_id, total, shipping_zone, courier_id');
            $oq = $orderId ? $oq->eq('id', $orderId) : $oq->eq('order_number', $orderNumber);
            $or = $oq->maybeSingle();
            if ($or->error || ! $or->data) {
                error_log('[order-status-notification] order lookup failed');

                return Out::json(['error' => 'Order not found', 'details' => $or->error['message'] ?? null], 404);
            }
            $order = $or->data;
            $courierCode = null;
            if (! empty($order['courier_id'])) {
                $courierCode = $sb->from('couriers')->select('code')->eq('id', $order['courier_id'])->maybeSingle()->data['code'] ?? null;
            }
            $si = $sb->from('site_settings')->select('value')->eq('key', 'site_info')->maybeSingle()->data['value'] ?? null;
            $storeName = ($si['name_en'] ?? null) ?: 'Our Store';
            $siteDomain = ($si['domain'] ?? null) ?: 'naturalcareltd.com';
            $effCode = $trackingCode ?: ($order['tracking_code'] ?? null);
            $link = self::trackingLink($courierCode, $effCode, $order['consignment_id'] ?? null, (string) $order['order_number'], $siteDomain);

            $customerSms = $smsAvailable ? ['success' => false, 'error' => 'Not sent'] : ['success' => false, 'skipped' => 'sms_not_configured'];
            $eventKey = "customer_sms:{$newStatus}";
            if ($smsAvailable && $template && in_array($newStatus, (array) ($cfg['notify_on'] ?? []), true)) {
                $already = false;
                if (! $force) {
                    $already = (bool) $sb->from('sms_dedupe')->select('id')->eq('order_id', $order['id'])->eq('event_key', $eventKey)->maybeSingle()->data;
                }
                if ($already) {
                    $customerSms = ['success' => false, 'skipped' => 'already_sent'];
                } else {
                    $lang = ($cfg['language'] ?? null) ?: 'en';
                    $msg = self::build($template[$lang] ?? $template['en'], ['name' => $order['customer_name'], 'order_number' => $order['order_number'], 'tracking_code' => $effCode,
                        'tracking_link' => $link, 'store_name' => $storeName]);
                    $r = Sms::send((string) $order['customer_phone'], $msg, (string) $cfg['api_key'], (string) $cfg['sender_id']);
                    $customerSms = ['success' => $r['success'], 'error' => $r['error'], 'response' => $r['response']];
                    $this->logSms($sb, ['order_id' => $order['id'], 'order_number' => $order['order_number'], 'phone' => $order['customer_phone'], 'phone_number' => $order['customer_phone'],
                        'message' => $msg, 'status' => $r['success'] ? 'sent' : 'failed', 'type' => 'customer', 'template' => $newStatus, 'event_key' => $eventKey, 'provider' => 'bulksmsbd',
                        'provider_response' => $r['response'], 'error_message' => $r['error'], 'sent_at' => $r['success'] ? U::iso() : null]);
                    if ($r['success']) {
                        try {
                            $sb->from('sms_dedupe')->insert([['order_id' => $order['id'], 'event_key' => $eventKey, 'phone' => $order['customer_phone']]])->get();
                        } catch (\Throwable $e) {
                            error_log('Failed to record sms_dedupe: '.$e->getMessage());
                        }
                    }
                }
            }

            $adminResults = [];
            if ($smsAvailable && $newStatus === 'pending' && ! empty($cfg['admin_notify_enabled']) && ! empty($cfg['admin_notify_phones'])) {
                $phones = array_values(array_filter(array_map('trim', explode(',', (string) $cfg['admin_notify_phones'])), fn ($p) => $p !== ''));
                $zone = ($order['shipping_zone'] ?? null) === 'inside_dhaka' ? 'ঢাকার ভিতরে' : 'ঢাকার বাইরে';
                $total = $order['total'];
                $am = "নতুন অর্ডার! #{$order['order_number']} - {$order['customer_name']} ({$order['customer_phone']}) - মোট: ৳{$total} - {$zone} - {$storeName}";
                foreach ($phones as $ap) {
                    try {
                        $r = Sms::send($ap, $am, (string) $cfg['api_key'], (string) $cfg['sender_id']);
                        $adminResults[] = ['phone' => $ap, 'success' => $r['success']];
                        $this->logSms($sb, ['order_id' => $order['id'], 'order_number' => $order['order_number'], 'phone' => $ap, 'phone_number' => $ap, 'message' => $am,
                            'status' => $r['success'] ? 'sent' : 'failed', 'type' => 'admin_alert', 'template' => 'new_order_admin', 'event_key' => "admin_alert:new_order:{$order['id']}",
                            'provider' => 'bulksmsbd', 'provider_response' => $r['response'], 'error_message' => $r['error'], 'sent_at' => $r['success'] ? U::iso() : null]);
                    } catch (\Throwable $e) {
                        error_log("Failed to send admin SMS to {$ap}: ".$e->getMessage());
                        $adminResults[] = ['phone' => $ap, 'success' => false];
                    }
                }
            }

            $meta = ['sent' => false, 'skipped' => 'not_applicable'];
            $tiktok = ['sent' => false, 'skipped' => 'not_applicable'];
            $eventName = self::EVENT_MAP[$newStatus] ?? null;
            if ($eventName) {
                try {
                    [$meta, $tiktok] = $this->fireEvents($sb, $order, $eventName, $force, $actor, $effCode, $link, $siteDomain);
                } catch (\Throwable $e) {
                    error_log('[order-status-notification] CAPI/EAPI error: '.$e->getMessage());
                    $meta = ['sent' => false, 'error' => $e->getMessage() ?: 'unknown'];
                }
            }

            return Out::json(['success' => $customerSms['success'] || (bool) array_filter($adminResults, fn ($r) => $r['success']), 'message' => 'Notification processed',
                'customer_sms' => $customerSms['success'], 'admin_sms' => $adminResults, 'meta_capi' => $meta, 'tiktok_eapi' => $tiktok, 'validation' => $meta['validation'] ?? null,
                'value_sent' => $meta['value_sent'] ?? null, 'currency_sent' => $meta['currency_sent'] ?? null]);
        } catch (\Throwable $e) {
            error_log('Notification error: '.$e->getMessage());

            return Out::json(['error' => 'Internal server error', 'details' => $e->getMessage()], 500);
        }
    }

    /** @return array{0:array,1:array} */
    private function fireEvents(Sb $sb, array $order, string $eventName, bool $force, mixed $actor, ?string $effCode, string $link, string $domain): array
    {
        $meta = ['sent' => false, 'skipped' => 'not_applicable'];
        $tiktok = ['sent' => false, 'skipped' => 'not_applicable'];
        $full = $sb->from('orders')->select('id, order_number, customer_name, customer_phone, customer_email, total, attribution_data, ip_address, user_agent, external_id')->eq('id', $order['id'])->maybeSingle()->data;
        $attr = is_array($full['attribution_data'] ?? null) ? $full['attribution_data'] : [];
        $base = ltrim(strtolower(preg_replace('/([A-Z])/', '_$1', $eventName)), '_');
        $eventId = "{$base}:{$order['id']}";
        $url = "https://{$domain}/track-order?order={$order['order_number']}";
        $value = Tracking::safeNumericValue($full['total'] ?? $order['total']) ?? 0;
        $name = (string) ($full['customer_name'] ?? '');
        $nameParts = $name === '' ? [] : explode(' ', $name);
        $undef = fn ($v) => ($v === null || $v === '' || $v === false) ? null : $v;

        // ---- Meta CAPI
        if ($force) {
            $sb->from('meta_status_events')->delete()->eq('order_id', $order['id'])->eq('event_name', $eventName)->get();
        }
        if ($sb->from('meta_status_events')->select('id')->eq('order_id', $order['id'])->eq('event_name', $eventName)->maybeSingle()->data) {
            $meta = ['sent' => false, 'skipped' => 'already_sent'];
        } else {
            $cd = ['currency' => 'BDT', 'value' => $value, 'order_number' => $order['order_number']];
            if ($eventName === 'OrderShipping') {
                $cd += ['tracking_code' => $undef($effCode), 'tracking_link' => $link];
            }
            $capi = ['event_name' => $eventName, 'event_id' => $eventId, 'event_source_url' => $url, 'event_time' => intdiv(U::nowMs(), 1000),
                'client_user_agent' => ($full['user_agent'] ?? null) ?: ($attr['client_user_agent'] ?? ''),
                'user_data' => array_filter(['ph' => $undef($full['customer_phone'] ?? null), 'em' => $undef($full['customer_email'] ?? null), 'fn' => $undef($nameParts[0] ?? null),
                    'ln' => $undef(implode(' ', array_slice($nameParts, 1))), 'fbp' => $undef($attr['fbp'] ?? null), 'fbc' => $undef($attr['fbc'] ?? null),
                    'external_id' => $undef(($attr['external_id'] ?? null) ?: ($full['customer_phone'] ?? null))], fn ($v) => $v !== null),
                'custom_data' => array_filter($cd, fn ($v) => $v !== null), '_source' => 'server', 'order_id' => $order['id']];
            $ip = $undef(($full['ip_address'] ?? null) ?: ($attr['client_ip'] ?? null));
            if ($ip !== null) {
                $capi['client_ip_address'] = $ip;
            }
            $r = Registry::invoke('meta-capi', $capi);
            $d = is_array($r->data) ? $r->data : [];
            if ($r->error) {
                $meta = ['sent' => false, 'error' => $r->error['message'] ?? 'invoke_failed'];
                ResendQueue::enqueue($sb, ['platform' => 'meta', 'event_name' => $eventName, 'event_id' => $eventId, 'payload' => $capi, 'order_id' => $order['id'],
                    'last_error' => $r->error['message'] ?? 'invoke_failed', 'last_response' => $r->data, 'actor' => $actor]);
            } else {
                $meta = ['sent' => ($d['success'] ?? null) !== false, 'validation' => $d['validation'] ?? null, 'value_sent' => $d['value_sent'] ?? null,
                    'currency_sent' => $d['currency_sent'] ?? null, 'code' => $d['code'] ?? null, 'reason' => $d['reason'] ?? null];
            }
            try {
                // meta_status_events has no event_id column (the original insert named one and was always rejected, so the
                // already_sent guard never worked); the id is kept in the payload instead.
                $sb->from('meta_status_events')->insert([['order_id' => $order['id'], 'event_name' => $eventName, 'status' => $r->error ? 'failed' : 'sent', 'payload' => ['event_id' => $eventId],
                    'response' => $r->data ?? ($r->error ? ['error' => $r->error['message'] ?? null] : null)]])->get();
            } catch (\Throwable $e) {
                error_log('[order-status-notification] meta_status_events log failed: '.$e->getMessage());
            }
        }

        // ---- TikTok EAPI
        if ($force) {
            $sb->from('tiktok_status_events')->delete()->eq('order_id', $order['id'])->eq('event_name', $eventName)->get();
        }
        if ($sb->from('tiktok_status_events')->select('id')->eq('order_id', $order['id'])->eq('event_name', $eventName)->maybeSingle()->data) {
            $tiktok = ['sent' => false, 'skipped' => 'already_sent'];
        } else {
            $props = ['currency' => 'BDT', 'value' => $value, 'order_id' => $order['order_number']];
            if ($eventName === 'OrderShipping' && $effCode) {
                $props['tracking_code'] = $effCode;
            }
            $tt = ['event_name' => $eventName, 'event_id' => $eventId, 'event_time' => intdiv(U::nowMs(), 1000), 'event_source_url' => $url,
                'user_data' => array_filter(['phone' => $undef($full['customer_phone'] ?? null), 'email' => $undef($full['customer_email'] ?? null),
                    'external_id' => $undef(($full['external_id'] ?? null) ?: ($full['customer_phone'] ?? null)), 'ttclid' => $undef($attr['ttclid'] ?? null), 'ttp' => $undef($attr['ttp'] ?? null),
                    'user_agent' => $undef($full['user_agent'] ?? null), 'ip' => $undef($full['ip_address'] ?? null)], fn ($v) => $v !== null), 'properties' => $props];
            $r = Registry::invoke('tiktok-events-api', $tt);
            $d = is_array($r->data) ? $r->data : [];
            $ok = ! $r->error && ($d['ok'] ?? null) === true;
            $errMsg = $r->error['message'] ?? ($d['error'] ?? 'tiktok_send_failed');
            $tiktok = $ok ? ['sent' => true] : ['sent' => false, 'error' => $errMsg];
            if (! $ok) {
                ResendQueue::enqueue($sb, ['platform' => 'tiktok', 'event_name' => $eventName, 'event_id' => $eventId, 'payload' => $tt, 'order_id' => $order['id'], 'last_error' => $errMsg,
                    'last_response' => $r->data, 'actor' => $actor]);
            }
            try {
                $sb->from('tiktok_status_events')->insert([['order_id' => $order['id'], 'event_name' => $eventName, 'status' => $ok ? 'sent' : 'failed', 'payload' => ['event_id' => $eventId],
                    'response' => $r->data ?? ($r->error ? ['error' => $r->error['message'] ?? null] : null)]])->get();
            } catch (\Throwable $e) {
                error_log('[order-status-notification] tiktok_status_events log failed: '.$e->getMessage());
            }
        }

        return [$meta, $tiktok];
    }
}
