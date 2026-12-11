<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\Tracking;
use App\Edge\Net;
use App\Edge\NetRes;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of uddoktapay: test / create / mark_failed / verify / webhook for the UddoktaPay advance-payment gateway. */
class Uddoktapay extends EdgeFn
{
    private static function endpoint(string $apiUrl, string $path): string
    {
        return str_ends_with($apiUrl, '/api') ? "{$apiUrl}/{$path}" : rtrim($apiUrl, '/')."/api/{$path}";
    }

    private static function call(string $url, string $key, array $body): NetRes
    {
        return Net::fetch($url, ['method' => 'POST', 'headers' => ['RT-UDDOKTAPAY-API-KEY' => $key, 'Content-Type' => 'application/json', 'Accept' => 'application/json'], 'json' => $body]);
    }

    private static function baseUrl(Req $req): string
    {
        $u = $req->url ? parse_url($req->url) : null;
        if ($u && ! empty($u['host'])) {
            return ($u['scheme'] ?? 'https').'://'.$u['host'].(isset($u['port']) ? ':'.$u['port'] : '');
        }

        return rtrim((string) config('app.url'), '/');
    }

    private function sendPaymentFailedSms(Sb $sb, string $orderId, string $retryUrl): void
    {
        try {
            $o = $sb->from('orders')->select('id, order_number, customer_name, customer_phone, advance_payment_amount')->eq('id', $orderId)->single();
            if ($o->error || ! $o->data) {
                error_log("Order not found for SMS notification: {$orderId}");

                return;
            }
            $o = $o->data;
            $site = $sb->from('site_settings')->select('value')->eq('key', 'site_info')->maybeSingle()->data['value'] ?? null;
            $store = U::s(is_array($site) ? ($site['name_en'] ?? null) : null, is_array($site) ? ($site['name_bn'] ?? null) : null) ?: 'Natural Care';
            $amt = U::t($o['advance_payment_amount'] ?? null) ? $o['advance_payment_amount'] : 0;
            $msg = "প্রিয় {$o['customer_name']}, আপনার অর্ডার #{$o['order_number']} এর ৳{$amt} পেমেন্ট ব্যর্থ হয়েছে। আবার চেষ্টা করুন: {$retryUrl} - {$store}";
            Registry::invoke('send-sms', ['phone' => $o['customer_phone'], 'message' => $msg, 'order_id' => $o['id'], 'order_number' => $o['order_number']]);
        } catch (\Throwable $e) {
            error_log('Error sending payment failed SMS: '.$e->getMessage());
        }
    }

    private function sendConfirmedSms(string $orderNumber): void
    {
        try {
            Registry::invoke('order-status-notification', ['order_number' => $orderNumber, 'new_status' => 'confirmed']);
        } catch (\Throwable $e) {
            error_log('[uddoktapay] order-confirmed SMS failed: '.$e->getMessage());
        }
    }

    private function firePurchase(Sb $sb, string $orderId, string $orderNumber, mixed $amount, string $phone, string $name): void
    {
        try {
            $items = $sb->from('order_items')->select('product_id, quantity')->eq('order_id', $orderId)->get()->data ?? [];
            $ids = array_column($items, 'product_id');
            $num = 0;
            foreach ($items as $i) {
                $num += U::t($i['quantity'] ?? null) ? (int) $i['quantity'] : 1;
            }
            $num = $num ?: 1;
            $cfg = $sb->from('site_settings')->select('value')->eq('key', 'meta_tracking_config')->maybeSingle()->data['value'] ?? null;
            $site = (is_array($cfg) && ! empty($cfg['site_url'])) ? $cfg['site_url'] : 'https://naturalcareltd.com';
            Registry::invoke('meta-capi', ['event_name' => 'Purchase', 'event_id' => "purchase:{$orderNumber}", 'event_source_url' => "{$site}/order-success/{$orderNumber}", 'event_time' => time(),
                'user_data' => ['ph' => $phone, 'fn' => $name, 'country' => 'bd'],
                'custom_data' => ['value' => Tracking::safeNumericValue($amount) ?? 0, 'currency' => 'BDT', 'content_ids' => $ids, 'content_type' => 'product', 'num_items' => $num, 'order_id' => $orderNumber]]);
        } catch (\Throwable $e) {
            error_log('[uddoktapay] Failed to fire Purchase event: '.$e->getMessage());
        }
    }

    private static function amountOr(mixed $gw, mixed $fallback): mixed
    {
        return U::t($gw) ? (float) $gw : ($fallback ?: 0);
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        try {
            $sb = Sb::admin();
            $q = $req->query;
            $ps = $sb->from('site_settings')->select('value')->eq('key', 'payment_gateway')->maybeSingle();
            if ($ps->error) {
                error_log('Error fetching payment settings');

                return Out::json(['success' => false, 'message' => 'Failed to fetch payment settings'], 500);
            }
            $cfg = is_array($ps->data['value'] ?? null) ? $ps->data['value'] : null;
            $body = $req->validJson() && is_array($j = $req->json()) ? $j : [];
            $action = ($body['action'] ?? null) ?: ($q['action'] ?? null);

            if ($action === 'test') {
                $testKey = ($body['api_key'] ?? null) ?: ($cfg['uddoktapay_api_key'] ?? '');
                $testUrl = ($body['api_url'] ?? null) ?: ($cfg['uddoktapay_api_url'] ?? 'https://sandbox.uddoktapay.com/api');
                if (! $testKey) {
                    return Out::json(['success' => false, 'message' => 'API key required for test'], 400);
                }
                $res = self::call(self::endpoint($testUrl, 'verify-payment'), $testKey, ['invoice_id' => '__test__connection__']);
                if ($res->status === 0) {
                    return Out::json(['success' => false, 'message' => 'Could not reach UddoktaPay: '.($res->networkError ?: 'network error')]);
                }
                $parsed = json_decode($res->text, true);
                $msg = is_array($parsed) ? U::s($parsed['message'] ?? null) : '';
                if ($res->status === 401 || $res->status === 403 || preg_match('/api\s*do\s*not\s*match|unauthenticated|unauthorized|invalid api/i', $msg)) {
                    return Out::json(['success' => false, 'message' => 'Invalid API key — UddoktaPay rejected the credentials']);
                }
                if ($res->status >= 500) {
                    return Out::json(['success' => false, 'message' => "UddoktaPay server error ({$res->status})"]);
                }

                return Out::json(['success' => true, 'message' => 'Connection successful — credentials are valid']);
            }

            if (! U::t($cfg['is_enabled'] ?? null)) {
                return Out::json(['success' => false, 'message' => 'Online payments are not enabled'], 400);
            }
            $apiKey = $cfg['uddoktapay_api_key'] ?? null;
            $apiUrl = ($cfg['uddoktapay_api_url'] ?? null) ?: 'https://sandbox.uddoktapay.com/api';
            if (! $apiKey) {
                return Out::json(['success' => false, 'message' => 'UddoktaPay API key not configured. Please configure it in Settings > Payment Gateway.'], 500);
            }

            if ($action === 'create') {
                $orderId = $body['order_id'] ?? null;
                $amount = $body['amount'] ?? null;
                if (! U::t($orderId) || ! U::t($amount)) {
                    return Out::json(['success' => false, 'message' => 'Missing required fields'], 400);
                }
                $cancel = $body['cancel_url'] ?? null;
                $data = ['full_name' => ($body['customer_name'] ?? null) ?: 'Customer', 'email' => ($body['customer_email'] ?? null) ?: 'customer@example.com', 'amount' => (string) $amount,
                    'metadata' => ['order_id' => $orderId], 'redirect_url' => $body['redirect_url'] ?? null, 'return_type' => 'GET',
                    'webhook_url' => self::baseUrl($req).'/functions/v1/uddoktapay?action=webhook'];
                if (U::t($cancel)) {
                    $data['cancel_url'] = "{$cancel}?order_id={$orderId}";
                }
                if ($data['redirect_url'] === null) {
                    unset($data['redirect_url']); // JSON.stringify drops undefined
                }
                $res = self::call(self::endpoint($apiUrl, 'checkout-v2'), $apiKey, $data);
                $result = json_decode($res->text, true);
                if (! is_array($result)) {
                    throw new \RuntimeException($res->status === 0 ? ($res->networkError ?: 'fetch failed') : 'Unexpected token in JSON');
                }
                if (U::t($result['status'] ?? null) && U::t($result['payment_url'] ?? null)) {
                    $invoice = ($result['invoice_id'] ?? null) ?: (array_slice(explode('/', rtrim((string) $result['payment_url'], '/')), -1)[0] ?: null);
                    $sb->from('payments')->insert([['order_id' => $orderId, 'amount' => $amount, 'payment_method' => 'uddoktapay', 'transaction_id' => $invoice, 'status' => 'pending', 'gateway_response' => $result]])->get();
                    if ($invoice) {
                        $sb->rpc('record_gateway_invoice', ['_order_id' => $orderId, '_invoice_id' => (string) $invoice]);
                    }

                    return Out::json(['success' => true, 'payment_url' => $result['payment_url'], 'invoice_id' => $invoice]);
                }

                return Out::json(['success' => false, 'message' => ($result['message'] ?? null) ?: 'Failed to create payment'], 400);
            }

            if ($action === 'mark_failed') {
                $orderId = $body['order_id'] ?? null;
                $invoice = $body['invoice_id'] ?? null;
                if (! U::t($orderId) || ! U::t($invoice)) {
                    return Out::json(['success' => false, 'message' => 'Order ID and invoice ID required'], 400);
                }
                try {
                    $v = self::call(self::endpoint($apiUrl, 'verify-payment'), $apiKey, ['invoice_id' => $invoice]);
                    if ($v->status === 0) {
                        throw new \RuntimeException($v->networkError ?: 'fetch failed');
                    }
                    $vj = json_decode($v->text, true);
                    if (strtoupper(U::s(is_array($vj) ? ($vj['status'] ?? null) : null)) === 'COMPLETED') {
                        return Out::json(['success' => false, 'message' => 'Payment already completed'], 409);
                    }
                    $pay = $sb->from('payments')->select('order_id')->eq('transaction_id', $invoice)->maybeSingle()->data;
                    if (! $pay || $pay['order_id'] !== $orderId) {
                        return Out::json(['success' => false, 'message' => 'Invoice does not match order'], 403);
                    }
                } catch (\Throwable $e) {
                    error_log('[uddoktapay] mark_failed verify error: '.$e->getMessage());

                    return Out::json(['success' => false, 'message' => 'Verification failed'], 502);
                }
                $fail = $sb->rpc('record_gateway_payment_failure', ['_order_id' => $orderId, '_invoice_id' => (string) $invoice])->data;
                if (is_array($fail) && ($fail['skipped'] ?? null) === 'already_paid') {
                    return Out::json(['success' => true, 'message' => 'Advance already paid; failure ignored']);
                }
                if (U::t($body['retry_url'] ?? null) && is_array($fail) && U::t($fail['changed'] ?? null)) {
                    $this->sendPaymentFailedSms($sb, $orderId, $body['retry_url']);
                }

                return Out::json(['success' => true, 'message' => 'Payment marked as failed and SMS sent']);
            }

            if ($action === 'verify') {
                $invoice = $body['invoice_id'] ?? null;
                if (! U::t($invoice)) {
                    return Out::json(['success' => false, 'message' => 'Invoice ID required'], 400);
                }
                $res = self::call(self::endpoint($apiUrl, 'verify-payment'), $apiKey, ['invoice_id' => $invoice]);
                if ($res->status === 0) {
                    throw new \RuntimeException($res->networkError ?: 'fetch failed');
                }
                if (! $res->ok()) {
                    error_log("Verify payment HTTP error: {$res->status}");

                    return Out::json(['success' => false, 'message' => "Payment gateway error: {$res->status}"], 502);
                }
                $result = json_decode($res->text, true);
                if (! is_array($result)) {
                    return Out::json(['success' => false, 'message' => 'Invalid response from payment gateway'], 502);
                }
                $status = strtoupper(U::s($result['status'] ?? null));
                if ($status === 'COMPLETED') {
                    $pay = $sb->from('payments')->select('order_id, status')->eq('transaction_id', $invoice)->maybeSingle()->data;
                    if ($pay) {
                        $already = ($pay['status'] ?? null) === 'completed';
                        if (! $already) {
                            $sb->from('payments')->update(['status' => 'completed'])->eq('transaction_id', $invoice)->get();
                        }
                        $sb->rpc('confirm_advance_payment', ['_order_id' => $pay['order_id'], '_transaction_id' => (string) $invoice, '_source' => 'uddoktapay']);
                        $order = $sb->from('orders')->select('order_number, customer_name, customer_phone, total')->eq('id', $pay['order_id'])->single()->data;
                        if ($order && ! $already) {
                            $this->firePurchase($sb, $pay['order_id'], $order['order_number'], self::amountOr($result['amount'] ?? null, $order['total'] ?? 0), (string) ($order['customer_phone'] ?? ''), (string) ($order['customer_name'] ?? ''));
                            $this->sendConfirmedSms($order['order_number']);
                        }

                        return Out::json(['success' => true, 'status' => 'COMPLETED', 'order_number' => $order['order_number'] ?? null,
                            'amount' => U::t($result['amount'] ?? null) ? (float) $result['amount'] : null, 'already_processed' => $already]);
                    }

                    return Out::json(['success' => true, 'status' => 'COMPLETED', 'message' => 'Payment verified but no matching record found']);
                }

                return Out::json(['success' => false, 'status' => $status, 'message' => ($result['message'] ?? null) ?: 'Payment not completed']);
            }

            if ($action === 'webhook') {
                $incoming = $req->header('rt-uddoktapay-api-key') ?: $req->header('x-uddoktapay-api-key');
                if (! $incoming || $incoming !== $apiKey) {
                    error_log('[uddoktapay] webhook rejected — invalid or missing API key header');

                    return Out::json(['success' => false, 'message' => 'Unauthorized'], 401);
                }
                $wh = $body;
                if (U::t($wh['invoice_id'] ?? null)) {
                    $v = self::call(self::endpoint($apiUrl, 'verify-payment'), $apiKey, ['invoice_id' => $wh['invoice_id']]);
                    if ($v->status === 0) {
                        error_log('[uddoktapay] webhook verify-payment failed: '.$v->networkError);

                        return Out::json(['success' => false, 'message' => 'Verification failed'], 502);
                    }
                    $vj = json_decode($v->text, true);
                    $vj = is_array($vj) ? $vj : [];
                    $verified = strtoupper(U::s($vj['status'] ?? null));
                    if ($verified !== strtoupper(U::s($wh['status'] ?? null))) {
                        $wh['status'] = $verified;
                        if (U::t($vj['amount'] ?? null)) {
                            $wh['amount'] = $vj['amount'];
                        }
                    }
                }
                $orderId = is_array($wh['metadata'] ?? null) ? ($wh['metadata']['order_id'] ?? null) : null;
                if (($wh['status'] ?? null) === 'COMPLETED' && U::t($orderId)) {
                    $existing = $sb->from('orders')->select('advance_payment_status')->eq('id', $orderId)->maybeSingle()->data;
                    $alreadyPaid = ($existing['advance_payment_status'] ?? null) === 'paid';
                    $sb->rpc('confirm_advance_payment', ['_order_id' => $orderId, '_transaction_id' => (string) ($wh['invoice_id'] ?? ''), '_source' => 'uddoktapay_webhook']);
                    $order = $sb->from('orders')->select('order_number, customer_name, customer_phone, total')->eq('id', $orderId)->single()->data;
                    $sb->from('payments')->update(['status' => 'completed'])->eq('transaction_id', $wh['invoice_id'] ?? null)->get();
                    if ($order && ! $alreadyPaid) {
                        $this->firePurchase($sb, $orderId, $order['order_number'], self::amountOr($wh['amount'] ?? null, $order['total'] ?? 0), (string) ($order['customer_phone'] ?? ''), (string) ($order['customer_name'] ?? ''));
                        $this->sendConfirmedSms($order['order_number']);
                    }
                }

                return Out::json(['success' => true]);
            }

            return Out::json(['success' => false, 'message' => 'Invalid action'], 400);
        } catch (\Throwable $e) {
            error_log('UddoktaPay function error: '.$e->getMessage());

            return Out::json(['success' => false, 'message' => $e->getMessage() ?: 'Unknown error'], 500);
        }
    }
}
