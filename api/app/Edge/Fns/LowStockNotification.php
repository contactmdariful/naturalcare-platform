<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Net;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of low-stock-notification: SMS the admin about critical / low stock variants (staff or service role). */
class LowStockNotification extends EdgeFn
{
    private static function fmt(string $phone): string
    {
        $c = (string) preg_replace('/\D/', '', $phone);
        if (str_starts_with($c, '0')) {
            $c = '88'.$c;
        }
        if (! str_starts_with($c, '88')) {
            $c = '88'.$c;
        }

        return $c;
    }

    /** @return array{success:bool,response:mixed,error:?string} */
    private static function send(string $phone, string $msg, string $key, string $sender): array
    {
        $res = Net::fetch('https://bulksmsbd.net/api/smsapi', ['method' => 'POST', 'form' => ['api_key' => $key, 'senderid' => $sender, 'number' => self::fmt($phone), 'message' => $msg]]);
        if ($res->status === 0) {
            return ['success' => false, 'response' => null, 'error' => $res->networkError ?: 'Unknown error'];
        }
        $j = $res->json();
        if (! is_array($j)) {
            return ['success' => false, 'response' => null, 'error' => 'Unexpected token in JSON'];
        }
        $code = $j['response_code'] ?? null;
        if ($code === 202 || $code === 200) {
            return ['success' => true, 'response' => $j, 'error' => null];
        }

        return ['success' => false, 'response' => $j, 'error' => ($j['error_message'] ?? null) ?: 'Failed with code: '.json_encode($code)];
    }

    private function lines(array $items, string $title, string $store, string $what): string
    {
        $list = implode("\n", array_map(function ($i) {
            $p = is_array($i['products'] ?? null) ? $i['products'] : [];
            $color = (is_array($i['colors'] ?? null) ? ($i['colors']['name'] ?? null) : null) ?: 'Default';

            return U::s($p['name_en'] ?? null)." ({$color}): {$i['stock']}";
        }, array_slice($items, 0, 5)));

        return "{$title} - {$store}\n\n".count($items)." item(s) {$what}:\n{$list}".(count($items) > 5 ? "\n...and ".(count($items) - 5).' more' : '');
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        $sb = Sb::admin();
        if (! str_starts_with((string) $req->header('authorization'), 'Bearer ')) {
            return Out::json(['error' => 'Missing Authorization header'], 401);
        }
        if (! $req->isServiceRole()) {
            $u = (new AuthAdmin)->getUser($req->bearer());
            $uid = $u['data']['user']['id'] ?? null;
            if ($u['error'] || ! $uid) {
                return Out::json(['error' => 'Invalid token'], 401);
            }
            if (! ($sb->from('user_roles')->select('role')->eq('user_id', $uid)->in('role', ['admin', 'staff'])->maybeSingle()->data ?? null)) {
                return Out::json(['error' => 'Admin access required'], 401);
            }
        }
        if ($req->method === 'POST' && $req->validJson() && is_array($b = $req->json()) && ($b['action'] ?? null) === 'setup-cron') {
            $bstHour = $b['hour'] ?? 9;
            $bstMin = $b['minute'] ?? 0;
            $utc = $bstHour - 6;
            if ($utc < 0) {
                $utc += 24;
            }
            $sb->rpc('cron_unschedule', ['job_name' => 'low-stock-daily-alert']);

            return Out::json(['success' => true, 'message' => 'Cron configuration ready', 'cron_expression' => "{$bstMin} {$utc} * * *",
                'utc_time' => str_pad((string) $utc, 2, '0', STR_PAD_LEFT).':'.str_pad((string) $bstMin, 2, '0', STR_PAD_LEFT).' UTC',
                'bst_time' => str_pad((string) $bstHour, 2, '0', STR_PAD_LEFT).':'.str_pad((string) $bstMin, 2, '0', STR_PAD_LEFT).' BST',
                'note' => 'To enable scheduled alerts, run the cron setup SQL in your Supabase dashboard']);
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'Method not allowed'], 405);
        }
        try {
            $cfg = $sb->from('site_settings')->select('value')->eq('key', 'inventory_alerts')->maybeSingle()->data['value'] ?? null;
            if (! is_array($cfg) || ! U::t($cfg['is_enabled'] ?? null)) {
                return Out::json(['message' => 'Inventory alerts are disabled']);
            }
            if (! U::t($cfg['admin_phone'] ?? null)) {
                return Out::json(['error' => 'Admin phone number not configured'], 400);
            }
            $sms = $sb->from('site_settings')->select('value')->eq('key', 'sms_config')->maybeSingle()->data['value'] ?? null;
            if (! is_array($sms) || ! U::t($sms['is_enabled'] ?? null) || ! U::t($sms['api_key'] ?? null)) {
                return Out::json(['error' => 'SMS service not configured or disabled'], 400);
            }
            $site = $sb->from('site_settings')->select('value')->eq('key', 'site_info')->maybeSingle()->data['value'] ?? null;
            $store = (is_array($site) && U::t($site['name_en'] ?? null)) ? $site['name_en'] : 'Store';
            $r = $sb->from('product_variants')->select('id, stock, colors ( name ), products!inner ( name_en, sku, is_active )')->eq('products.is_active', true)->lte('stock', $cfg['low_stock_threshold'] ?? 0)
                ->order('stock', ['ascending' => true])->get();
            if ($r->error) {
                throw new \RuntimeException($r->error['message'] ?? 'query failed');
            }
            $items = $r->data ?? [];
            if (! $items) {
                return Out::json(['message' => 'No low stock items found']);
            }
            $crit = array_values(array_filter($items, fn ($i) => $i['stock'] <= ($cfg['critical_stock_threshold'] ?? 0)));
            $low = array_values(array_filter($items, fn ($i) => $i['stock'] > ($cfg['critical_stock_threshold'] ?? 0)));
            $messages = [];
            if (U::t($cfg['notify_on_critical'] ?? null) && $crit) {
                $messages[] = $this->lines($crit, 'CRITICAL STOCK ALERT', $store, 'at critical level');
            }
            if (U::t($cfg['notify_on_low'] ?? null) && $low) {
                $messages[] = $this->lines($low, 'LOW STOCK ALERT', $store, 'running low');
            }
            if (! $messages) {
                return Out::json(['message' => 'No alerts to send based on configuration']);
            }
            $ok = 0;
            foreach ($messages as $m) {
                $res = self::send((string) $cfg['admin_phone'], $m, (string) $sms['api_key'], (string) ($sms['sender_id'] ?? ''));
                // sms_logs.phone is NOT NULL; the original omitted it so these log rows were always rejected
                $sb->from('sms_logs')->insert([['phone' => $cfg['admin_phone'], 'phone_number' => $cfg['admin_phone'], 'message' => $m, 'status' => $res['success'] ? 'sent' : 'failed', 'provider_response' => $res['response'],
                    'error_message' => $res['error'], 'sent_at' => $res['success'] ? U::iso() : null]])->get();
                $ok += $res['success'] ? 1 : 0;
            }

            return Out::json(['success' => $ok > 0, 'message' => "Sent {$ok}/".count($messages).' notifications', 'criticalCount' => count($crit), 'lowStockCount' => count($low)]);
        } catch (\Throwable $e) {
            error_log('Low stock notification error: '.$e->getMessage());

            return Out::json(['error' => 'Internal server error', 'details' => $e->getMessage()], 500);
        }
    }
}
