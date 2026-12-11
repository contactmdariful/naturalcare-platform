<?php

namespace App\Http;

use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Laravel's kernel turns on Symfony's `_method` override, which lets a POST
 * body field named `_method` change the HTTP method. Supabase RPCs have real
 * parameters with that name (confirm_advance_payment(_method => 'bKash')),
 * so the override must be off: the request method is always the real one.
 */
class Kernel extends \Illuminate\Foundation\Http\Kernel
{
    public function handle($request)
    {
        MethodOverride::off();
        $request->getMethod();   // freeze the real method before the parent re-enables the override

        return parent::handle($request);
    }
}

/** @internal subclass only to reach the protected static flag */
class MethodOverride extends SymfonyRequest
{
    public static function off(): void
    {
        static::$httpMethodParameterOverride = false;
    }
}
