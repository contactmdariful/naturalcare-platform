<?php

namespace App\Edge\Fns;

use App\Edge\Bg;
use App\Edge\EdgeFn;
use App\Edge\Lib\DeliveredFanout;
use App\Edge\Lib\PathaoStatus;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of pathao-webhook: verifies the merchant secret, always answers 202 and processes the update in the background. */
class PathaoWebhook extends EdgeFn
{
    private const SECRET_HEADER = 'x-pathao-merchant-webhook-integration-secret';

    private static function resolveOrderId(Sb $sb, ?string $cid, ?string $merchantId): ?string
    {
        if ($cid && mb_strlen($cid) >= 4) {
            $ship = $sb->from('pathao_shipments')->select('order_id')->eq('pathao_consignment_id', $cid)->maybeSingle()->data;
            if (! empty($ship['order_id'])) {
                return (string) $ship['order_id'];
            }
            $o = $sb->from('orders')->select('id')->eq('consignment_id', $cid)->maybeSingle()->data;
            if (! empty($o['id'])) {
                return (string) $o['id'];
            }
        }
        if ($merchantId && mb_strlen($merchantId) >= 4) {
            foreach (['order_number', 'legacy_order_number'] as $col) {
                $o = $sb->from('orders')->select('id')->eq($col, $merchantId)->maybeSingle()->data;
                if (! empty($o['id'])) {
                    return (string) $o['id'];
                }
            }
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $merchantId)) {
                $o = $sb->from('orders')->select('id')->eq('id', $merchantId)->maybeSingle()->data;
                if (! empty($o['id'])) {
                    return (string) $o['id'];
                }
            }
        }

        return null;
    }

    /** Shared with webhook-replay: runs the same pipeline against a stored payload. */
    public static function process(Sb $sb, string $logId, array $body): void
    {
        $upd = fn (array $u) => $sb->from('pathao_webhook_logs')->update($u)->eq('id', $logId)->get();
        try {
            $event = U::s($body['event'] ?? null);
            $cid = U::t($body['consignment_id'] ?? null) ? U::s($body['consignment_id']) : (U::t($body['order_id'] ?? null) ? U::s($body['order_id']) : '');
            $merchant = U::t($body['merchant_order_id'] ?? null) ? U::s($body['merchant_order_id']) : null;
            $raw = U::s($body['order_status'] ?? null, $body['status'] ?? null);
            if ($event === 'webhook_integration') {
                $upd(['processed' => true]);

                return;
            }
            if (! $cid && ! $merchant) {
                $upd(['processed' => true, 'error' => 'missing consignment id and merchant_order_id']);

                return;
            }
            if ($cid) {
                $sb->from('pathao_shipments')->update(['pathao_status' => $raw, 'delivery_status' => $raw, 'updated_at' => U::iso()])->eq('pathao_consignment_id', $cid)->get();
            }
            $orderId = self::resolveOrderId($sb, $cid ?: null, $merchant);
            if (! $orderId) {
                $upd(['processed' => true, 'consignment_id' => $cid ?: null, 'error' => 'could not resolve local order']);

                return;
            }
            $order = $sb->from('orders')->select('id, order_number, status, payment_status, delivered_at, cancelled_at, consignment_id, customer_phone, customer_name, customer_email, total, fbp, fbc, external_id, attribution_data')
                ->eq('id', $orderId)->maybeSingle()->data;
            $settings = $sb->from('pathao_settings')->select('webhook_enabled, webhook_auto_update_status')->limit(1)->maybeSingle()->data;
            if (! $order) {
                $upd(['processed' => true, 'consignment_id' => $cid ?: null, 'error' => 'order not found']);

                return;
            }
            $internal = PathaoStatus::toInternal(PathaoStatus::normalize($raw), $order['status']);
            if ($cid && empty($order['consignment_id'])) {
                $sb->from('orders')->update(['consignment_id' => $cid])->eq('id', $orderId)->get();
            }
            $enabled = ($settings['webhook_enabled'] ?? null) !== false;
            $auto = ($settings['webhook_auto_update_status'] ?? null) !== false;
            $changed = null;
            $res = PathaoStatus::apply($sb, ['orderId' => $orderId, 'consignmentId' => $cid ?: null, 'internalStatus' => $enabled && $auto ? $internal : null, 'rawStatus' => $raw,
                'provider' => 'pathao', 'source' => 'pathao_webhook']);
            if (! empty($res['applied']) && ! empty($res['status'])) {
                $changed = $res['status'];
            }
            if ($changed) {
                try {
                    Registry::invoke('order-status-notification', ['order_id' => $orderId, 'new_status' => $changed]);
                } catch (\Throwable) {
                }
            }
            if ($changed === 'delivered' && $order['status'] !== 'delivered') {
                try {
                    DeliveredFanout::fire($sb, $order);
                } catch (\Throwable) {
                }
            }
            $upd(['processed' => true, 'consignment_id' => $cid ?: null]);
        } catch (\Throwable $e) {
            $upd(['processed' => false, 'error' => $e->getMessage()]);
        }
    }

    public function handle(Req $req): Response
    {
        $cors = Out::$cors + ['Access-Control-Allow-Headers' => 'authorization, x-client-info, apikey, content-type, '.self::SECRET_HEADER, 'Access-Control-Allow-Methods' => 'POST, OPTIONS'];
        if ($req->method === 'OPTIONS') {
            return new Response('ok', 200, $cors);
        }
        $sb = Sb::admin();
        $replayTok = (string) $req->header('x-webhook-replay');
        $isReplay = false;
        if ($replayTok !== '') {
            $c = Sb::ctxFromToken($replayTok);
            $isReplay = $c !== null && $c->role === 'service_role';
        }
        $incoming = $req->header(self::SECRET_HEADER) ?: ($req->header('x-pathao-signature') ?: '');
        $expected = (string) ($sb->from('pathao_settings')->select('webhook_secret')->limit(1)->maybeSingle()->data['webhook_secret'] ?? '');
        $verified = $isReplay || ($expected !== '' && $incoming !== '' && hash_equals($expected, $incoming));

        $body = $req->validJson() && is_array($j = $req->json()) ? $j : [];
        $headers = [];
        foreach ($req->headers as $k => $v) {
            if ($k !== 'authorization' && $k !== 'x-webhook-replay') {
                $headers[$k] = $v;
            }
        }
        if ($isReplay) {
            $headers['x-webhook-replay'] = 'true';
        }
        $log = $sb->from('pathao_webhook_logs')->insert([['event' => U::s($body['event'] ?? null, $body['order_status'] ?? null).($isReplay ? ' (replay)' : ''), 'headers' => U::obj($headers),
            'payload' => U::obj($body), 'verified' => $verified, 'consignment_id' => U::t($body['consignment_id'] ?? null) ? U::s($body['consignment_id']) : null]])->select('id')->single()->data;

        $rh = $cors + ['Content-Type' => 'application/json'];
        if ($expected !== '') {
            $rh['X-Pathao-Merchant-Webhook-Integration-Secret'] = $expected;
        }
        if ($verified && ($body['event'] ?? null) !== 'webhook_integration' && $log) {
            $id = (string) $log['id'];
            Bg::defer(function () use ($id, $body) {
                self::process(Sb::admin(), $id, $body);
            });
        }

        return new Response(json_encode(['accepted' => true, 'verified' => $verified, 'replay' => $isReplay]), 202, $rh);
    }
}
