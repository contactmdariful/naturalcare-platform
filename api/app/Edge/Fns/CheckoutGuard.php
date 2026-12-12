<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\CheckoutRestrictions as CR;
use App\Edge\Lib\Velocity;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use Illuminate\Http\Response;

/** Port of checkout-guard: public, read-only checkout pre-flight. */
class CheckoutGuard extends EdgeFn
{
    private function readContact(Sb $sb): array
    {
        $result = ['whatsapp' => '', 'call_center' => ''];
        try {
            $footer = $sb->from('footer_settings')->select('whatsapp_number, contact_phone')->limit(1)->maybeSingle()->data;
            $cc = $sb->from('site_settings')->select('value')->eq('key', 'call_center_config')->maybeSingle()->data;
            $result['whatsapp'] = (string) (($footer['whatsapp_number'] ?? null) ?: ($footer['contact_phone'] ?? null) ?: '');
            $result['call_center'] = (string) ((is_array($cc['value'] ?? null) ? ($cc['value']['number'] ?? null) : null) ?: ($footer['contact_phone'] ?? null) ?: '');
        } catch (\Throwable $e) {
            error_log('contact settings read failed: '.$e->getMessage());
        }

        return $result;
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['success' => false, 'error' => 'Method not allowed'], 405);
        }
        $sb = Sb::admin();
        if (! $req->validJson()) {
            return Out::json(['success' => false, 'error' => 'Invalid JSON'], 400);
        }
        $body = $req->json();
        $body = is_array($body) ? $body : [];

        $deviceId = CR::sanitizeDeviceId($body['device_id'] ?? null);
        $phone = CR::normalizeBDPhone($body['phone'] ?? null);
        $ip = $req->ip ?: null;
        $productIds = CR::sanitizeProductIds($body['product_ids'] ?? null);

        $decision = CR::evaluate($sb, ['phone' => $phone ?: null, 'deviceId' => $deviceId, 'ip' => $ip, 'productIds' => $productIds, 'fp' => $body['device_fp'] ?? null]);
        $contact = $this->readContact($sb);
        $velocityCfg = Velocity::readConfig($sb);
        // Advisory only — the preflight never records an attempt.
        $velocity = Velocity::evaluate($sb, $phone ?: null, $deviceId, $velocityCfg);

        return Out::json([
            'success' => true,
            'restriction' => [
                'allowed' => $decision['allowed'], 'code' => $decision['code'], 'matched_by' => $decision['matched_by'],
                'message' => CR::message($decision['code']), 'retry_after_seconds' => $decision['retry_after_seconds'],
                'orders' => array_map(fn ($o) => ['order_number' => $o['order_number'], 'status' => $o['status'], 'created_at' => $o['created_at']], $decision['orders']),
            ],
            'velocity' => [
                'enabled' => $velocityCfg['enabled'], 'exceeded' => $velocity['exceeded'], 'attempts' => $velocity['attempts'],
                'max_attempts' => $velocityCfg['maxAttempts'], 'window_minutes' => $velocityCfg['windowMinutes'],
                'action' => $velocityCfg['action'], 'retry_after_seconds' => $velocity['retry_after_seconds'],
            ],
            'courier' => null,
            'contact' => $contact,
        ]);
    }
}
