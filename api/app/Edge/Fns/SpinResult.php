<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use Illuminate\Http\Response;

/** Port of spin-result. */
class SpinResult extends EdgeFn
{
    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return Out::json(['error' => 'Method not allowed'], 405);
        }
        $body = $req->json();
        if (! is_array($body)) {
            return Out::json(['error' => 'Invalid request'], 400);
        }
        $slug = $body['slug'] ?? null;
        $dev = $body['device_id'] ?? null;
        if (! is_string($slug) || ! preg_match('/^[a-z0-9][a-z0-9-]{1,59}$/', $slug) || ! is_string($dev)
            || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $dev)) {
            return Out::json(['error' => 'Invalid visitor or funnel'], 400);
        }
        $r = Sb::admin()->rpc('spin_funnel_result', ['_slug' => $slug, '_device_id' => $dev, '_claim' => ($body['claim'] ?? null) === true]);
        if ($r->error) {
            return Out::json(['error' => 'Could not save the spin. Please retry.'], 503);
        }

        return Out::json(['result' => $r->data]);
    }
}
