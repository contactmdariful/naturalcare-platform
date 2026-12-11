<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of log-access-event: audit sink for login/logout/module-access events. */
class LogAccessEvent extends EdgeFn
{
    private const ALLOWED = ['login_success', 'login_failed', 'logout', 'module_access', 'access_denied', 'password_reset_requested', 'password_reset_success'];

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        try {
            $body = $req->json();
            $body = is_array($body) ? $body : [];
            $action = (string) ($body['action'] ?? '');
            // Audit logging must never break a user flow: unknown actions are ignored with a 200.
            if (! in_array($action, self::ALLOWED, true)) {
                return Out::json(['ok' => false, 'ignored' => 'invalid action']);
            }
            $userId = null;
            if ($req->header('authorization')) {
                try {
                    $u = (new AuthAdmin)->getUser($req->bearer());
                    $userId = $u['data']['user']['id'] ?? null;
                } catch (\Throwable) {
                    $userId = null;
                }
            }
            $details = (is_array($body['details'] ?? null) ? $body['details'] : []) + [];
            $details['user_agent'] = $req->header('user-agent');
            foreach (['email' => 200, 'module' => 100, 'path' => 200, 'reason' => 200] as $k => $n) {
                if (! empty($body[$k])) {
                    $details[$k] = U::trunc((string) $body[$k], $n);
                }
            }
            // IP: the TCP peer address (forwarding headers are client-controlled and not trusted).
            $r = Sb::admin()->from('activity_logs')->insert([
                'user_id' => $userId, 'action' => $action, 'entity_type' => 'auth', 'details' => U::obj($details), 'ip_address' => $req->ip ?: null,
            ])->get();
            if ($r->error) {
                error_log('[log-access-event] insert failed '.($r->error['message'] ?? ''));

                return Out::json(['ok' => false, 'error' => $r->error['message'] ?? 'error']);
            }

            return Out::json(['ok' => true]);
        } catch (\Throwable $e) {
            error_log('[log-access-event] unexpected '.$e->getMessage());

            return Out::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }
}
