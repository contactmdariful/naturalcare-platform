<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use Illuminate\Http\Response;

/** Port of track-order: public order lookup by order number, whitelisted fields only. */
class TrackOrder extends EdgeFn
{
    /** The original selected columns that do not exist in the live schema (courier, discount, customer_city, shipping_thana) so it always failed;
     *  this list is the same whitelist mapped onto the real columns. */
    private const SAFE_ORDER_FIELDS = 'id, order_number, status, payment_status, payment_method, tracking_code, tracking_url, courier_name, courier_id, '
        .'consignment_id, shipped_at, delivered_at, subtotal, shipping_cost, shipping_charge, discount_amount, total, customer_name, shipping_district, '
        .'shipping_area, created_at, updated_at';

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'Method not allowed'], 405);
        }
        try {
            if (! $req->validJson() || ! is_array($b = $req->json())) {
                return Out::json(['error' => 'Internal server error'], 500);
            }
            $orderNumber = $b['order_number'] ?? null;
            if (! $orderNumber || ! is_string($orderNumber) || trim($orderNumber) === '') {
                return Out::json(['error' => 'Order ID is required'], 400);
            }
            $sb = Sb::admin();
            $result = $sb->from('orders')->select(self::SAFE_ORDER_FIELDS)->eq('order_number', trim($orderNumber))->eq('is_deleted', false)
                ->order('created_at', ['ascending' => false])->get();
            if ($result->error) {
                error_log('Orders query error: '.json_encode($result->error));

                return Out::json(['error' => 'Failed to fetch orders'], 500);
            }
            $orders = $result->data;
            if (! $orders) {
                return Out::json(['orders' => []]);
            }
            $orderIds = array_column($orders, 'id');
            $items = $sb->from('order_items')->select('*')->in('order_id', $orderIds)->get()->data ?? [];
            $productIds = array_values(array_unique(array_map(fn ($i) => $i['product_id'], $items)));
            $images = $sb->from('product_images')->select('product_id, image_url, sort_order')->in('product_id', $productIds)
                ->order('sort_order', ['ascending' => true])->get()->data ?? [];
            $imageMap = [];
            foreach ($images as $img) {
                if (empty($imageMap[$img['product_id']])) {
                    $imageMap[$img['product_id']] = $img['image_url'];
                }
            }
            $out = [];
            foreach ($orders as $order) {
                $its = [];
                foreach ($items as $item) {
                    if ($item['order_id'] === $order['id']) {
                        $its[] = $item + ['image_url' => null];
                        $its[count($its) - 1]['image_url'] = $imageMap[$item['product_id']] ?? null;
                    }
                }
                $out[] = $order + ['items' => $its];
            }

            return Out::json(['orders' => $out]);
        } catch (\Throwable $e) {
            error_log('Track order error: '.$e->getMessage());

            return Out::json(['error' => 'Internal server error'], 500);
        }
    }
}
