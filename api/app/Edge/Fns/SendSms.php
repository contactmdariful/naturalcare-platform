<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Lib\Sms;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of send-sms: staff/service-role only; logs to sms_logs and sends via BulkSMSBD. */
class SendSms extends EdgeFn
{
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

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'Method not allowed'], 405);
        }
        $sb = Sb::admin();
        if ($err = $this->authorized($req, $sb)) {
            return Out::json(['error' => $err], 401);
        }
        try {
            if (! $req->validJson() || ! is_array($b = $req->json())) {
                throw new \RuntimeException('Unexpected end of JSON input');
            }
            $phone = $b['phone'] ?? null;
            $message = $b['message'] ?? null;
            $orderId = $b['order_id'] ?? null;
            if (! $phone || ! $message) {
                return Out::json(['error' => 'Phone and message are required'], 400);
            }
            // sms_logs.phone is NOT NULL; the original inserted only phone_number so its log row was always rejected.
            $log = $sb->from('sms_logs')->insert([['order_id' => $orderId ?: null, 'order_number' => ($b['order_number'] ?? null) ?: null, 'phone' => $phone, 'phone_number' => $phone, 'message' => $message,
                'status' => 'pending', 'type' => ($b['type'] ?? null) ?: ($orderId ? 'order' : 'manual'), 'provider' => 'bulksmsbd']])->select('id')->single();
            if ($log->error) {
                error_log('Failed to create log entry: '.json_encode($log->error));
            }
            $logId = $log->data['id'] ?? null;

            $cfgRow = $sb->from('site_settings')->select('value')->eq('key', 'sms_config')->maybeSingle()->data;
            $cfg = $cfgRow['value'] ?? null;
            if (! $cfg || empty($cfg['is_enabled'])) {
                if ($logId) {
                    $sb->from('sms_logs')->update(['status' => 'failed', 'error_message' => ! $cfg ? 'SMS not configured' : 'SMS notifications are disabled'])->eq('id', $logId)->get();
                }

                return Out::json(['error' => 'SMS service not configured or disabled'], 400);
            }
            $r = Sms::send((string) $phone, (string) $message, (string) ($cfg['api_key'] ?? ''), (string) ($cfg['sender_id'] ?? ''));
            if ($logId) {
                $sb->from('sms_logs')->update(['status' => $r['success'] ? 'sent' : 'failed', 'provider_response' => $r['response'], 'error_message' => $r['error'],
                    'sent_at' => $r['success'] ? U::iso() : null])->eq('id', $logId)->get();
            }
            if (! $r['success']) {
                return Out::json(['error' => $r['error'], 'details' => $r['response']], 500);
            }

            return Out::json(['success' => true, 'response' => $r['response']]);
        } catch (\Throwable $e) {
            error_log('SMS send error: '.$e->getMessage());

            return Out::json(['error' => 'Internal server error', 'details' => $e->getMessage()], 500);
        }
    }
}
