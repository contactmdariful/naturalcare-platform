<?php

namespace App\Http\Controllers;

use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use Illuminate\Http\Request;

/** /functions/v1/{name} — Supabase Edge Functions runtime replacement. */
class EdgeController
{
    public function __invoke(Request $request, string $name, ?string $rest = null)
    {
        if ($request->isMethod('OPTIONS')) {
            return Out::options();
        }

        return Registry::handle($name, Req::fromLaravel($request));
    }
}
