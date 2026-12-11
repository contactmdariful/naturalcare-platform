<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Lib\Sms;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of sms-retry: re-sends failed sms_logs rows with exponential backoff. Service role only. */
class SmsRetry extends EdgeFn
{
    private const MAX_RETRIES = 5;
    private const BATCH = 25;
    private const BACKOFF = [2, 5, 15, 60, 240];

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if (! $req->isServiceRole()) {
            return Out::json(['error' => 'unauthorized'], 401);
        }
        $sb = Sb::admin();
        $t0 = U::nowMs();
        $cfg = $sb->from('site_settings')->select('value')->eq('key', 'sms_config')->maybeSingle()->data['value'] ?? null;
        if (empty($cfg['api_key']) || empty($cfg['sender_id']) || ($cfg['is_enabled'] ?? null) === false) {
            return Out::json(['skipped' => true, 'reason' => 'sms_disabled_or_unconfigured']);
        }
        $now = U::iso();
        $r = $sb->from('sms_logs')->select('id, phone, phone_number, message, order_id, order_number, retry_count, next_retry_at, created_at')->eq('status', 'failed')
            ->lt('retry_count', self::MAX_RETRIES)->or("next_retry_at.is.null,next_retry_at.lte.$now")->order('created_at', ['ascending' => true])->limit(self::BATCH)->get();
        if ($r->error) {
            error_log('fetch failed rows error: '.json_encode($r->error));

            return Out::json(['error' => $r->error['message'] ?? 'error'], 500);
        }
        $rows = $r->data ?? [];
        $res = ['scanned' => count($rows), 'sent' => 0, 'failed' => 0, 'exhausted' => 0, 'skipped' => 0];
        foreach ($rows as $row) {
            // send-sms stores the number in phone_number only; the original read just `phone` and so permanently failed those rows.
            $phone = ($row['phone'] ?? null) ?: ($row['phone_number'] ?? null);
            if (! $phone || empty($row['message'])) {
                $res['skipped']++;
                $sb->from('sms_logs')->update(['status' => 'failed_permanent', 'error_message' => 'missing phone or message', 'last_retry_at' => U::iso()])->eq('id', $row['id'])->get();

                continue;
            }
            $out = Sms::send((string) $phone, (string) $row['message'], (string) $cfg['api_key'], (string) $cfg['sender_id']);
            $next = (int) ($row['retry_count'] ?? 0) + 1;
            $ts = U::iso();
            if ($out['success']) {
                $res['sent']++;
                $sb->from('sms_logs')->update(['status' => 'sent', 'retry_count' => $next, 'last_retry_at' => $ts, 'sent_at' => $ts, 'provider_response' => $out['response'],
                    'error_message' => null, 'next_retry_at' => null])->eq('id', $row['id'])->get();
            } elseif ($next >= self::MAX_RETRIES) {
                $res['exhausted']++;
                $sb->from('sms_logs')->update(['status' => 'failed_permanent', 'retry_count' => $next, 'last_retry_at' => $ts, 'provider_response' => $out['response'],
                    'error_message' => $out['error'], 'next_retry_at' => null])->eq('id', $row['id'])->get();
            } else {
                $res['failed']++;
                $mins = self::BACKOFF[min($next, count(self::BACKOFF) - 1)];
                $sb->from('sms_logs')->update(['status' => 'failed', 'retry_count' => $next, 'last_retry_at' => $ts, 'next_retry_at' => U::iso(U::nowMs() + $mins * 60000),
                    'provider_response' => $out['response'], 'error_message' => $out['error']])->eq('id', $row['id'])->get();
            }
        }

        return Out::json(['ok' => true] + $res + ['elapsed_ms' => U::nowMs() - $t0]);
    }
}
