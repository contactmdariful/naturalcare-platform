<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of cooldown-notify: sends the "order limit reset" SMS for due order_limit_notifications rows (service role only). */
class CooldownNotify extends EdgeFn
{
    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if (! $req->isServiceRole()) {
            return Out::json(['error' => 'Unauthorized'], 401);
        }
        try {
            $sb = Sb::admin();
            $r = $sb->from('order_limit_notifications')->select('*')->eq('is_sent', false)->lte('notify_at', U::iso())->limit(50)->get();
            if ($r->error) {
                return Out::json(['success' => false, 'message' => $r->error['message'] ?? ''], 500);
            }
            $rows = $r->data ?? [];
            if (! $rows) {
                return Out::json(['success' => true, 'sent' => 0, 'message' => 'No pending notifications']);
            }
            $site = $sb->from('site_settings')->select('value')->eq('key', 'site_info')->maybeSingle()->data['value'] ?? null;
            $store = (is_array($site) && U::t($site['name'] ?? null)) ? $site['name'] : 'আমাদের শপ';
            $sent = 0;
            $failed = 0;
            foreach ($rows as $n) {
                try {
                    $phone = (string) $n['phone'];
                    if (! str_starts_with($phone, '880')) {
                        $phone = '880'.preg_replace('/^0/', '', $phone, 1);
                    }
                    $name = U::t($n['customer_name'] ?? null) ? $n['customer_name'] : 'গ্রাহক';
                    $msg = "প্রিয় {$name}, আপনার অর্ডার লিমিট রিসেট হয়েছে! এখন আবার {$store} থেকে অর্ডার করতে পারবেন। ধন্যবাদ!";
                    $res = Registry::invoke('send-sms', ['phone' => $phone, 'message' => $msg, 'type' => 'cooldown_reset']);
                    if ($res->error) {
                        $failed++;

                        continue;
                    }
                    $sb->from('order_limit_notifications')->update(['is_sent' => true, 'sent_at' => U::iso()])->eq('id', $n['id'])->get();
                    $sent++;
                } catch (\Throwable $e) {
                    $failed++;
                }
            }

            return Out::json(['success' => true, 'sent' => $sent, 'failed' => $failed, 'total' => count($rows)]);
        } catch (\Throwable $e) {
            return Out::json(['success' => false, 'message' => $e->getMessage() ?: 'Unknown error'], 500);
        }
    }
}
