<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\DeliveredFanout;
use App\Edge\Lib\PathaoStatus;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of courier-webhook: Steadfast / Pathao / RedX status webhooks → apply_courier_event + SMS + delivered fan-out. */
class CourierWebhook extends EdgeFn
{
    private static function safeId(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        $s = trim((string) $v);
        if (mb_strlen($s) < 4) {
            return '';
        }

        return preg_match('/^[A-Za-z0-9_\-]+$/', $s) ? $s : '';
    }

    private static function num(mixed $v): int|float|null
    {
        return U::t($v) ? (U::num($v) ?? null) : null;
    }

    private static function parse(string $courier, array $b): array
    {
        $now = U::iso();
        switch ($courier) {
            case 'pathao':
                return ['courier' => 'pathao', 'consignment_id' => U::s($b['consignment_id'] ?? null, $b['order_id'] ?? null), 'tracking_code' => U::s($b['tracking_code'] ?? null, $b['invoice'] ?? null),
                    'status' => U::s($b['status'] ?? null, $b['delivery_status'] ?? null), 'message' => U::s($b['message'] ?? null, $b['remarks'] ?? null),
                    'timestamp' => U::s($b['updated_at'] ?? null, $b['timestamp'] ?? null, $now)];
            case 'steadfast':
                return ['courier' => 'steadfast', 'consignment_id' => U::s($b['consignment_id'] ?? null, $b['cn_id'] ?? null), 'tracking_code' => U::s($b['tracking_code'] ?? null, $b['invoice'] ?? null),
                    'status' => U::s($b['status'] ?? null, $b['delivery_status'] ?? null), 'message' => U::s($b['note'] ?? null, $b['message'] ?? null),
                    'timestamp' => U::s($b['updated_at'] ?? null, $b['timestamp'] ?? null, $now)];
            default:
                $p = is_array($b['parcel'] ?? null) && U::t($b['parcel']) ? $b['parcel'] : $b;

                return ['courier' => 'redx', 'consignment_id' => U::s($p['tracking_id'] ?? null, $p['parcel_id'] ?? null, $b['tracking_id'] ?? null), 'tracking_code' => U::s($p['tracking_id'] ?? null, $b['tracking_id'] ?? null),
                    'status' => U::s($p['status'] ?? null, $b['status'] ?? null, $p['parcel_status'] ?? null), 'message' => U::s($p['message'] ?? null, $b['message'] ?? null, $p['remarks'] ?? null),
                    'timestamp' => U::s($p['updated_at'] ?? null, $b['timestamp'] ?? null, $now)];
        }
    }

    private static function courier(Req $req, array $b): ?string
    {
        foreach (['pathao', 'steadfast', 'redx'] as $c) {
            if ($req->header("x-{$c}-signature")) {
                return $c;
            }
        }
        $parts = explode('/', trim($req->sub, '/'));
        $last = (string) end($parts);
        if (in_array($last, ['pathao', 'steadfast', 'redx'], true)) {
            return $last;
        }
        if (U::t($b['courier'] ?? null)) {
            return strtolower((string) $b['courier']);
        }
        if (U::t($b['source'] ?? null)) {
            return strtolower((string) $b['source']);
        }
        if (U::t($b['consignment_id'] ?? null) && U::t($b['merchant_order_id'] ?? null)) {
            return 'pathao';
        }
        if (U::t($b['cn_id'] ?? null) || U::t($b['consignment_id'] ?? null)) {
            return 'steadfast';
        }
        if (U::t($b['parcel'] ?? null) || U::t($b['tracking_id'] ?? null)) {
            return 'redx';
        }

        return null;
    }

    private static function verify(Req $req, string $body, string $courier, ?string $secret): bool
    {
        // Admin replay bypass: only honoured when the header carries a service-role token (webhook-replay checks admin auth first).
        $replay = (string) $req->header('x-webhook-replay');
        if ($replay !== '') {
            $c = Sb::ctxFromToken($replay);
            if ($c !== null && $c->role === 'service_role') {
                return true;
            }
        }
        if (! $secret) {
            error_log("No API secret configured for {$courier}, rejecting webhook");

            return false;
        }
        if ($courier === 'steadfast') {
            $token = trim(str_replace('Bearer ', '', (string) $req->header('authorization')));

            return $token !== '' && hash_equals($secret, $token);
        }
        $sig = $req->header("x-{$courier}-signature") ?: $req->header('x-webhook-signature');
        if (! $sig) {
            error_log("No signature header found for {$courier}, rejecting webhook");

            return false;
        }

        return hash_equals(hash_hmac('sha256', $body, $secret), str_replace('sha256=', '', $sig));
    }

    private function log(Sb $sb, Req $req, array $d): void
    {
        try {
            $h = [];
            foreach ($req->headers as $k => $v) {
                if (! str_contains($k, 'authorization') && $k !== 'x-webhook-replay') {
                    $h[$k] = $v;
                }
            }
            $sb->from('webhook_logs')->insert([['courier_code' => $d['courier_code'], 'payload' => $d['payload'], 'order_id' => $d['order_id'] ?? null, 'order_number' => $d['order_number'] ?? null,
                'status_received' => ($d['status_received'] ?? null) ?: null, 'status_mapped' => ($d['status_mapped'] ?? null) ?: null, 'processing_result' => $d['processing_result'],
                'error_message' => ($d['error_message'] ?? null) ?: null, 'request_headers' => U::obj($h), 'response_sent' => $d['response_sent'] ?? null,
                'ip_address' => $req->ip ?: 'unknown', 'processed_at' => U::iso()]])->get();
        } catch (\Throwable $e) {
            error_log('Failed to log webhook: '.$e->getMessage());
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
            $text = $req->raw;
            $b = json_decode($text, true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($b)) {
                $resp = ['error' => 'Invalid JSON payload'];
                $this->log($sb, $req, ['courier_code' => 'unknown', 'payload' => ['raw' => mb_substr($text, 0, 1000)], 'processing_result' => 'error', 'error_message' => 'Invalid JSON payload', 'response_sent' => $resp]);

                return Out::json($resp, 400);
            }
            $courier = self::courier($req, $b);
            if (! $courier) {
                $resp = ['error' => 'Unable to determine courier source'];
                $this->log($sb, $req, ['courier_code' => 'unknown', 'payload' => $b, 'processing_result' => 'error', 'error_message' => 'Unable to determine courier source', 'response_sent' => $resp]);

                return Out::json($resp, 400);
            }
            $secret = null;
            if ($courier === 'steadfast') {
                $cps = $sb->from('courier_provider_settings')->select('credentials, enabled')->eq('provider', 'steadfast')->maybeSingle()->data;
                $tok = is_array($cps['credentials'] ?? null) && is_string($cps['credentials']['webhook_token'] ?? null) ? trim($cps['credentials']['webhook_token']) : '';
                if (($cps['enabled'] ?? null) && $tok !== '') {
                    $secret = $tok;
                }
            } else {
                try {
                    $secret = $sb->from('couriers')->select('api_secret')->eq('code', $courier)->eq('is_active', true)->maybeSingle()->data['api_secret'] ?? null;
                } catch (\Throwable) {
                    $secret = null;
                }
            }
            if (! self::verify($req, $text, $courier, $secret)) {
                error_log('Invalid webhook signature');
                $resp = ['error' => 'Invalid signature'];
                $this->log($sb, $req, ['courier_code' => $courier, 'payload' => $b, 'processing_result' => 'error', 'error_message' => 'Invalid webhook signature', 'response_sent' => $resp]);

                return Out::json($resp, 401);
            }
            if (! in_array($courier, ['pathao', 'steadfast', 'redx'], true)) {
                $resp = ['error' => 'Unknown courier'];
                $this->log($sb, $req, ['courier_code' => $courier, 'payload' => $b, 'processing_result' => 'error', 'error_message' => 'Unknown courier type', 'response_sent' => $resp]);

                return Out::json($resp, 400);
            }
            $payload = self::parse($courier, $b);
            $cid = self::safeId($payload['consignment_id']);
            $trk = self::safeId($payload['tracking_code']);
            $fields = 'id, status, order_number, payment_status, delivered_at, cancelled_at, consignment_id, customer_phone, customer_name, customer_email, total, fbp, fbc, external_id, attribution_data';
            $order = null;
            if ($cid) {
                $order = $sb->from('orders')->select($fields)->eq('consignment_id', $cid)->maybeSingle()->data;
            }
            if (! $order && $trk) {
                $order = $sb->from('orders')->select($fields)->eq('tracking_code', $trk)->maybeSingle()->data;
            }
            if (! $order && $trk) {
                $order = $sb->from('orders')->select($fields)->eq('order_number', $trk)->maybeSingle()->data;
            }
            if (! $order) {
                $resp = ['success' => true, 'message' => 'Order not found, webhook acknowledged', 'consignment_id' => $cid ?: null];
                $this->log($sb, $req, ['courier_code' => $courier, 'payload' => $b, 'status_received' => $payload['status'], 'processing_result' => 'order_not_found',
                    'error_message' => "No order found for consignment={$cid} tracking={$trk}", 'response_sent' => $resp]);

                return Out::json($resp);
            }
            $norm = PathaoStatus::normalize($payload['status']);
            $internal = PathaoStatus::toInternal($norm, $order['status']);
            $newStatus = $order['status'];
            $updErr = null;
            try {
                $res = PathaoStatus::apply($sb, ['orderId' => $order['id'], 'consignmentId' => $cid ?: null, 'internalStatus' => $internal, 'rawStatus' => $payload['status'], 'provider' => $courier, 'source' => 'courier_webhook']);
                if (! empty($res['applied']) && ! empty($res['status'])) {
                    $newStatus = $res['status'];
                }
            } catch (\Throwable $e) {
                $updErr = $e->getMessage();
            }
            if ($updErr !== null) {
                error_log("Error updating order: {$updErr}");
                $resp = ['error' => 'Failed to update order', 'details' => $updErr];
                $this->log($sb, $req, ['courier_code' => $courier, 'payload' => $b, 'order_id' => $order['id'], 'order_number' => $order['order_number'], 'status_received' => $payload['status'],
                    'status_mapped' => $newStatus, 'processing_result' => 'error', 'error_message' => "Failed to update order: {$updErr}", 'response_sent' => $resp]);

                return Out::json($resp, 500);
            }
            if ($newStatus !== $order['status']) {
                try {
                    Registry::invoke('order-status-notification', ['order_id' => $order['id'], 'new_status' => $newStatus, 'tracking_code' => $payload['tracking_code']]);
                } catch (\Throwable $e) {
                    error_log('Failed to trigger SMS notification: '.$e->getMessage());
                }
                if ($newStatus === 'delivered') {
                    try {
                        DeliveredFanout::fire($sb, $order);
                    } catch (\Throwable) {
                    }
                }
            }
            $resp = ['success' => true, 'order_id' => $order['id'], 'order_number' => $order['order_number'], 'previous_status' => $order['status'], 'new_status' => $newStatus, 'courier_status' => $payload['status']];
            $this->log($sb, $req, ['courier_code' => $courier, 'payload' => $b, 'order_id' => $order['id'], 'order_number' => $order['order_number'], 'status_received' => $payload['status'],
                'status_mapped' => $newStatus, 'processing_result' => $newStatus !== $order['status'] ? 'success' : 'no_change', 'response_sent' => $resp]);

            return Out::json($resp);
        } catch (\Throwable $e) {
            error_log('Webhook processing error: '.$e->getMessage());
            $resp = ['error' => 'Internal server error', 'details' => $e->getMessage()];
            $this->log($sb, $req, ['courier_code' => 'unknown', 'payload' => ['error' => 'Failed to parse'], 'processing_result' => 'error', 'error_message' => $e->getMessage(), 'response_sent' => $resp]);

            return Out::json($resp, 500);
        }
    }
}
