<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use Illuminate\Http\Response;

/** Port of webhook-replay: admin-only re-delivery of a stored pathao / courier webhook payload through the normal pipeline. */
class WebhookReplay extends EdgeFn
{
    public function handle(Req $req): Response
    {
        $cors = Out::$cors + ['Access-Control-Allow-Methods' => 'POST, OPTIONS'];
        if ($req->method === 'OPTIONS') {
            return new Response('ok', 200, $cors);
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'method not allowed'], 405);
        }
        if (! str_starts_with((string) $req->header('authorization'), 'Bearer ')) {
            return Out::json(['error' => 'unauthorized'], 401);
        }
        $u = (new AuthAdmin)->getUser($req->bearer());
        $uid = $u['data']['user']['id'] ?? null;
        if ($u['error'] || ! $uid) {
            return Out::json(['error' => 'unauthorized'], 401);
        }
        $admin = Sb::admin();
        $roles = $admin->from('user_roles')->select('role')->eq('user_id', $uid)->get()->data ?? [];
        if (! array_filter($roles, fn ($r) => in_array($r['role'] ?? null, ['super_admin', 'admin'], true))) {
            return Out::json(['error' => 'forbidden'], 403);
        }
        $b = $req->validJson() && is_array($j = $req->json()) ? $j : [];
        $type = $b['log_type'] ?? null;
        $logId = $b['log_id'] ?? null;
        if (! $type || ! $logId) {
            return Out::json(['error' => 'log_type and log_id required'], 400);
        }
        $h = ['x-webhook-replay' => Registry::serviceToken(), 'content-type' => 'application/json'];
        if ($type === 'pathao') {
            $r = $admin->from('pathao_webhook_logs')->select('id, payload, headers')->eq('id', $logId)->maybeSingle();
            if ($r->error || ! $r->data) {
                return Out::json(['error' => 'log not found'], 404);
            }
            $resp = Registry::handle('pathao-webhook', Req::internal('POST', $h, is_array($r->data['payload'] ?? null) ? $r->data['payload'] : []));
        } elseif ($type === 'courier') {
            $r = $admin->from('webhook_logs')->select('id, courier_code, payload')->eq('id', $logId)->maybeSingle();
            if ($r->error || ! $r->data) {
                return Out::json(['error' => 'log not found'], 404);
            }
            $inner = Req::internal('POST', $h, is_array($r->data['payload'] ?? null) ? $r->data['payload'] : []);
            $inner->sub = ($r->data['courier_code'] ?? null) ?: 'unknown';
            $resp = Registry::handle('courier-webhook', $inner);
        } else {
            return Out::json(['error' => 'invalid log_type'], 400);
        }
        $text = (string) $resp->getContent();
        $parsed = json_decode($text, true);
        $code = $resp->getStatusCode();

        return Out::json(['ok' => $code >= 200 && $code < 300, 'status' => $code, 'response' => json_last_error() === JSON_ERROR_NONE ? $parsed : $text]);
    }
}
