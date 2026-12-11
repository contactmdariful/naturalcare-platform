<?php

namespace App\Edge;

use Illuminate\Http\Response;

/** Base class of a ported edge function. */
abstract class EdgeFn
{
    abstract public function handle(Req $req): Response;

    /** Standard OPTIONS answer; call at the top of handle() when the original did. */
    protected function preflight(Req $req): ?Response
    {
        return $req->method === 'OPTIONS' ? Out::options() : null;
    }
}
