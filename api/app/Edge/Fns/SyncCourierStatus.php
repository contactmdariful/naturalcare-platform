<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\PathaoStatus;
use App\Edge\Net;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use Illuminate\Http\Response;

/** Port of sync-courier-status: polls Steadfast/Pathao/RedX for shipped orders (service role only). */
class SyncCourierStatus extends EdgeFn
{
    private const STEADFAST = ['pending' => 'shipped', 'in_review' => 'shipped', 'in_transit' => 'shipped', 'hold' => 'shipped', 'unknown' => 'shipped', 'delivered' => 'delivered',
        'delivered_approval_pending' => 'delivered', 'partial_delivered' => 'delivered', 'partial_delivered_approval_pending' => 'delivered', 'cancelled' => 'cancelled',
        'cancelled_approval_pending' => 'cancelled', 'unknown_approval_pending' => 'shipped'];
    private const PATHAO = ['Pending' => 'shipped', 'Picked' => 'shipped', 'In Transit' => 'shipped', 'Out for Delivery' => 'shipped', 'Hold' => 'shipped', 'Delivered' => 'delivered',
        'Partial Delivery' => 'delivered', 'Returned' => 'returned', 'Return In Transit' => 'returned', 'Returned to Merchant' => 'returned', 'Cancelled' => 'cancelled'];
    private const REDX = ['Pending' => 'shipped', 'Pickup' => 'shipped', 'In Transit' => 'shipped', 'Delivered' => 'delivered', 'Return' => 'returned', 'Return In Transit' => 'returned', 'Cancelled' => 'cancelled'];

    private static function get(string $url, array $headers): \App\Edge\NetRes
    {
        $r = Net::fetch($url, ['headers' => $headers]);
        if ($r->status === 0) {
            throw new \RuntimeException($r->networkError ?: 'fetch failed');
        }

        return $r;
    }

    /** @return array{0:string,1:?string} */
    private function track(array $c, string $code, string $cid, ?string $trk): array
    {
        switch ($code) {
            case 'steadfast':
                if (empty($c['api_key']) || empty($c['api_secret'])) {
                    throw new \RuntimeException('Steadfast credentials missing');
                }
                $url = $trk ? "https://portal.packzy.com/api/v1/status_by_trackingcode/{$trk}" : "https://portal.packzy.com/api/v1/status_by_cid/{$cid}";
                $r = self::get($url, ['Api-Key' => $c['api_key'], 'Secret-Key' => $c['api_secret']]);
                if (! $r->ok()) {
                    throw new \RuntimeException("Steadfast API error {$r->status}: ".mb_substr($r->text, 0, 200));
                }
                $st = ($r->json()['delivery_status'] ?? null) ?: 'unknown';

                return [$st, self::STEADFAST[$st] ?? null];
            case 'pathao':
                if (empty($c['api_key']) || empty($c['api_secret'])) {
                    throw new \RuntimeException('Pathao credentials missing');
                }
                $t = Net::fetch('https://api-hermes.pathao.com/aladdin/api/v1/issue-token', ['method' => 'POST', 'headers' => ['Content-Type' => 'application/json'],
                    'json' => ['client_id' => $c['api_key'], 'client_secret' => $c['api_secret'], 'grant_type' => 'client_credentials']]);
                if (! $t->ok()) {
                    throw new \RuntimeException('Pathao auth failed');
                }
                $r = self::get("https://api-hermes.pathao.com/aladdin/api/v1/orders/{$cid}/info", ['Authorization' => 'Bearer '.($t->json()['access_token'] ?? ''), 'Accept' => 'application/json']);
                if (! $r->ok()) {
                    throw new \RuntimeException("Pathao tracking failed: {$r->status}");
                }
                $st = ($r->json()['data']['order_status'] ?? null) ?: 'unknown';

                return [$st, self::PATHAO[$st] ?? null];
            default: // redx
                if (empty($c['api_key'])) {
                    throw new \RuntimeException('RedX credentials missing');
                }
                $r = self::get("https://openapi.redx.com.bd/v1.0.0-beta/parcel/track/{$cid}", ['API-ACCESS-TOKEN' => "Bearer {$c['api_key']}"]);
                if (! $r->ok()) {
                    throw new \RuntimeException("RedX tracking failed: {$r->status}");
                }
                $st = ($r->json()['parcel']['status'] ?? null) ?: 'unknown';

                return [$st, self::REDX[$st] ?? null];
        }
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if (! $req->isServiceRole()) {
            return Out::json(['error' => 'Unauthorized'], 401);
        }
        $sb = Sb::admin();
        $results = ['updated' => 0, 'errors' => 0, 'skipped' => 0, 'details' => []];
        try {
            $single = null;
            if ($req->method === 'POST') {
                $b = $req->validJson() ? $req->json() : null;
                if (is_array($b) && is_string($b['order_id'] ?? null)) {
                    $single = $b['order_id'];
                }
            }
            $q = $sb->from('orders')->select('id, order_number, status, consignment_id, tracking_code, courier_id, payment_status')->eq('is_deleted', false)
                ->not('consignment_id', 'is', null)->not('consignment_id', 'eq', '');
            $q = $single ? $q->eq('id', $single) : $q->eq('status', 'shipped');
            $r = $q->get();
            if ($r->error) {
                throw new \RuntimeException('Failed to fetch orders: '.($r->error['message'] ?? ''));
            }
            $orders = $r->data ?? [];
            if (! $orders) {
                return Out::json(['success' => true, 'message' => 'No orders to sync'] + $results);
            }
            $couriers = $sb->from('couriers')->select('id, code, api_key, api_secret')->eq('is_active', true)->get()->data ?? [];
            if (! $couriers) {
                throw new \RuntimeException('No active couriers found');
            }
            $map = [];
            foreach ($couriers as $c) {
                $map[$c['id']] = $c;
            }
            foreach ($orders as $o) {
                try {
                    $c = ! empty($o['courier_id']) ? ($map[$o['courier_id']] ?? null) : null;
                    if (! $c) {
                        $results['skipped']++;
                        $results['details'][] = "{$o['order_number']}: no courier config";

                        continue;
                    }
                    $code = strtolower($c['code']);
                    if (! in_array($code, ['steadfast', 'pathao', 'redx'], true)) {
                        $results['skipped']++;
                        $results['details'][] = "{$o['order_number']}: unsupported courier {$c['code']}";

                        continue;
                    }
                    [$courierStatus, $mapped] = $this->track($c, $code, (string) $o['consignment_id'], $o['tracking_code'] ?? null);
                    if ($mapped && $mapped !== $o['status']) {
                        try {
                            $res = PathaoStatus::apply($sb, ['orderId' => $o['id'], 'consignmentId' => $o['consignment_id'], 'internalStatus' => $mapped, 'rawStatus' => $courierStatus, 'provider' => $code, 'source' => 'courier_sync']);
                            if (empty($res['applied'])) {
                                $results['skipped']++;
                                $results['details'][] = "{$o['order_number']}: not applied (".($res['reason'] ?? '').')';

                                continue;
                            }
                        } catch (\Throwable $e) {
                            $results['errors']++;
                            $results['details'][] = "{$o['order_number']}: update failed - ".$e->getMessage();

                            continue;
                        }
                        $results['updated']++;
                        $results['details'][] = "{$o['order_number']}: {$o['status']} -> {$mapped} (courier: {$courierStatus})";
                        try {
                            Registry::invoke('order-status-notification', ['order_id' => $o['id'], 'new_status' => $mapped, 'tracking_code' => $o['tracking_code'] ?? null]);
                        } catch (\Throwable $e) {
                            error_log("SMS notification failed for {$o['order_number']}: ".$e->getMessage());
                        }
                    } else {
                        $results['skipped']++;
                    }
                    usleep(300000);
                } catch (\Throwable $e) {
                    $results['errors']++;
                    $results['details'][] = "{$o['order_number']}: ".($e->getMessage() ?: 'Unknown error');
                }
            }

            return Out::json(['success' => true] + $results);
        } catch (\Throwable $e) {
            error_log('Sync courier status error: '.$e->getMessage());

            return Out::json(['success' => false, 'error' => $e->getMessage() ?: 'Unknown error'] + $results, 500);
        }
    }
}
