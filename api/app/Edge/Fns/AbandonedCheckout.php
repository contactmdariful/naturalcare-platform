<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of abandoned-checkout: save / abandon / heartbeat / cleanup / expire. */
class AbandonedCheckout extends EdgeFn
{
    private static function norm(mixed $phone): string
    {
        $d = preg_replace('/\D/', '', (string) ($phone ?: ''));
        if (preg_match('/^880\d{10}$/', $d)) {
            return $d;
        }
        if (preg_match('/^0\d{10}$/', $d)) {
            return '880'.substr($d, 1);
        }
        if (preg_match('/^\d{10}$/', $d)) {
            return '880'.$d;
        }

        return $d;
    }

    private static function valid(string $n): bool
    {
        return (bool) preg_match('/^8801[3-9]\d{8}$/', $n);
    }

    private static function completion(array $p): int
    {
        $filled = 0;
        foreach (['name', 'phone', 'address', 'district', 'shipping_zone', 'product_id'] as $f) {
            $v = $p[$f] ?? null;
            if ((is_string($v) && strlen(trim($v)) > 0) || is_int($v) || is_float($v)) {
                $filled++;
            }
        }

        return (int) round($filled / 6 * 100);
    }

    private static function trimStr(mixed $v, int $n): ?string
    {
        return is_string($v) ? mb_substr(trim($v), 0, $n) : null;
    }

    private static function lp($q, mixed $id)
    {
        return $id ? $q->eq('landing_page_id', $id) : $q->is('landing_page_id', null);
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        try {
            $sb = Sb::admin();
            $body = $req->validJson() ? $req->json() : [];
            $body = is_array($body) ? $body : [];
            $action = $body['action'] ?? null;
            $now = fn () => U::iso();

            if ($action === 'save') {
                $session = $body['session_id'] ?? null;
                if (! $session || ! is_string($session) || mb_strlen($session) < 8) {
                    return Out::json(['success' => false, 'message' => 'session_id required'], 400);
                }
                $np = self::norm($body['phone'] ?? '');
                if (! self::valid($np)) {
                    return Out::json(['success' => false, 'message' => 'invalid phone'], 400);
                }
                $name = $body['name'] ?? null;
                $address = $body['address'] ?? null;
                $district = $body['district'] ?? null;
                $meaningful = (is_string($name) && mb_strlen(trim($name)) >= 2 ? 1 : 0) + (is_string($address) && mb_strlen(trim($address)) >= 5 ? 1 : 0)
                    + (is_string($district) && mb_strlen(trim($district)) > 0 ? 1 : 0);
                if ($meaningful < 1) {
                    return Out::json(['success' => true, 'skipped' => true, 'reason' => 'not_meaningful']);
                }
                // A late save (debounced timer) right after the order was placed must not re-create an incomplete lead.
                $justOrdered = \Illuminate\Support\Facades\DB::table('orders')->whereIn('customer_phone', array_values(array_unique([$np, '0'.substr($np, 3)])))
                    ->where('is_deleted', false)->where('created_at', '>=', gmdate('Y-m-d H:i:s', time() - 600))->exists();
                if ($justOrdered) {
                    return Out::json(['success' => true, 'skipped' => true, 'reason' => 'order_just_placed']);
                }
                $qty = U::num(array_key_exists('quantity', $body) ? $body['quantity'] : 'x');
                $payload = ['name' => self::trimStr($name, 200), 'phone' => $np, 'address' => self::trimStr($address, 1000), 'district' => self::trimStr($district, 120),
                    'city' => self::trimStr($body['city'] ?? null, 120), 'product_id' => ($body['product_id'] ?? null) ?: null, 'quantity' => $qty === null ? 1 : $qty,
                    'shipping_zone' => is_string($body['shipping_zone'] ?? null) ? $body['shipping_zone'] : null];
                $completion = self::completion($payload);
                $lpId = $body['landing_page_id'] ?? null;

                $q = $sb->from('abandoned_checkouts')->select('id, updated_at, status')->eq('phone', $np)->in('status', ['draft', 'incomplete'])
                    ->order('updated_at', ['ascending' => false])->limit(1);
                $existing = self::lp($q, $lpId)->maybeSingle()->data;
                if ($existing) {
                    $age = U::nowMs() - (U::ms($existing['updated_at']) ?? 0);
                    if ($age < 8000) {
                        return Out::json(['success' => true, 'rateLimited' => true, 'id' => $existing['id']]);
                    }
                }
                $total = U::num($body['total'] ?? 'x');
                $row = ['session_id' => $session, 'phone' => $np, 'name' => $payload['name'], 'address' => $payload['address'], 'city' => $payload['city'],
                    'district' => $payload['district'], 'product_id' => $payload['product_id'], 'quantity' => $payload['quantity'], 'total' => $total === null ? 0 : $total,
                    'landing_page_id' => $lpId ?: null, 'landing_page_slug' => ($body['landing_page_slug'] ?? null) ?: null, 'partial_payload' => $payload,
                    'completion_percent' => $completion, 'status' => 'draft', 'admin_status' => 'new', 'device_id' => ($body['device_id'] ?? null) ?: null,
                    'user_agent' => $req->header('user-agent') ?: null, 'ip_address' => $req->ip ?: null, 'attribution' => U::obj(is_array($body['attribution'] ?? null) ? $body['attribution'] : []),
                    'last_activity_at' => $now()];
                if ($existing) {
                    $sb->from('abandoned_checkouts')->update($row + ['abandoned_at' => null])->eq('id', $existing['id'])->get();

                    return Out::json(['success' => true, 'id' => $existing['id'], 'updated' => true]);
                }
                $ins = $sb->from('abandoned_checkouts')->insert([$row])->select('id')->single();
                if ($ins->error) {
                    return Out::json(['success' => false, 'message' => $ins->error['message'] ?? 'error']);
                }

                return Out::json(['success' => true, 'id' => $ins->data['id'] ?? null, 'created' => true]);
            }

            if ($action === 'abandon') {
                $np = self::norm($body['phone'] ?? '');
                if (! self::valid($np)) {
                    return Out::json(['success' => false, 'message' => 'invalid phone'], 400);
                }
                $q = $sb->from('abandoned_checkouts')->update(['status' => 'incomplete', 'abandoned_at' => $now()])->eq('phone', $np)->eq('status', 'draft');
                self::lp($q, $body['landing_page_id'] ?? null)->get();

                return Out::json(['success' => true]);
            }

            if ($action === 'heartbeat') {
                $np = self::norm($body['phone'] ?? '');
                if (! self::valid($np)) {
                    return Out::json(['success' => false]);
                }
                $q = $sb->from('abandoned_checkouts')->update(['last_activity_at' => $now()])->eq('phone', $np)->in('status', ['draft', 'incomplete']);
                self::lp($q, $body['landing_page_id'] ?? null)->get();

                return Out::json(['success' => true]);
            }

            if ($action === 'cleanup') {
                $np = self::norm($body['phone'] ?? '');
                if (! self::valid($np)) {
                    return Out::json(['success' => false]);
                }
                $orderId = $body['order_id'] ?? null;
                $lpId = $body['landing_page_id'] ?? null;
                if ($orderId) {
                    $lq = $sb->from('abandoned_checkouts')->select('id')->eq('phone', $np)->in('status', ['draft', 'incomplete'])->is('converted_order_id', null)
                        ->order('created_at', ['ascending' => false])->limit(1);
                    $latest = self::lp($lq, $lpId)->get()->data;
                    if (! empty($latest[0])) {
                        $sb->from('abandoned_checkouts')->update(['status' => 'converted', 'admin_status' => 'converted', 'converted_order_id' => $orderId])
                            ->eq('id', $latest[0]['id'])->is('converted_order_id', null)->get();
                    }
                }
                $cq = $sb->from('abandoned_checkouts')->update(['status' => 'converted', 'admin_status' => 'converted'])->eq('phone', $np)
                    ->in('status', ['draft', 'incomplete'])->is('converted_order_id', null);
                if ($orderId) {
                    $cq = self::lp($cq, $lpId);
                }
                $cq->get();

                return Out::json(['success' => true]);
            }

            if ($action === 'expire') {
                $draftCutoff = U::iso(U::nowMs() - 90 * 1000);
                $incCutoff = U::iso(U::nowMs() - 7 * 24 * 3600 * 1000);
                $flipped = $sb->from('abandoned_checkouts')->update(['status' => 'incomplete', 'abandoned_at' => $now()])->eq('status', 'draft')
                    ->lt('last_activity_at', $draftCutoff)->select('id')->get()->data;
                $expired = $sb->from('abandoned_checkouts')->update(['status' => 'expired'])->eq('status', 'incomplete')
                    ->lt('last_activity_at', $incCutoff)->select('id')->get()->data;

                return Out::json(['success' => true, 'flipped_to_incomplete' => count($flipped ?? []), 'expired' => count($expired ?? [])]);
            }

            return Out::json(['success' => false, 'message' => 'Unknown action'], 400);
        } catch (\Throwable $e) {
            error_log('Abandoned checkout error: '.$e->getMessage());

            return Out::json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
