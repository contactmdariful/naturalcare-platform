<?php

namespace App\Edge;

use App\Supa\Ctx;
use App\Supa\Http\RestController;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as SfResponse;

/**
 * In-process equivalent of supabase-js: `Sb::admin()->from('orders')->select('id')->eq('id', $x)->maybeSingle()`.
 * Calls go through the same RestController / Rpc code that serves /rest/v1 (so RLS, defaults,
 * triggers and PostgREST error codes behave identically), without an HTTP round trip.
 */
class Sb
{
    public function __construct(public Ctx $ctx) {}

    public static function admin(): self
    {
        return new self(Ctx::service());
    }

    public static function anon(array $headers = []): self
    {
        return new self(new Ctx('anon', null, [], $headers));
    }

    /** Client acting as the user whose access token is given (RLS applies). Null if the token is invalid. */
    public static function forToken(?string $token, array $headers = []): ?self
    {
        $ctx = self::ctxFromToken($token, $headers);

        return $ctx ? new self($ctx) : null;
    }

    public static function ctxFromToken(?string $token, array $headers = []): ?Ctx
    {
        if (! $token || substr_count($token, '.') !== 2) {
            return null;
        }
        $claims = \App\Supa\Jwt::decode($token);
        if ($claims === null) {
            return null;
        }
        $role = $claims['role'] ?? 'anon';
        if (! in_array($role, ['anon', 'authenticated', 'service_role'], true)) {
            return null;
        }

        return new Ctx($role, $role === 'authenticated' ? ($claims['sub'] ?? null) : null, $claims, $headers);
    }

    public function from(string $table): Q
    {
        return new Q($this, $table);
    }

    /** @param array<string,mixed> $args */
    public function rpc(string $fn, array $args = []): Res
    {
        $body = json_encode($args === [] ? new \stdClass : $args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $req = Request::create('/rest/v1/rpc/'.$fn, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
        $resp = Ctx::as($this->ctx, fn () => app(RestController::class)->rpc($req, $fn));

        return Res::from($resp);
    }

    /** Auth admin helpers (GoTrue admin API equivalents). */
    public function auth(): AuthAdmin
    {
        return new AuthAdmin;
    }

    /** Dispatch to another edge function in-process (supabase.functions.invoke). */
    public function invoke(string $name, array $body = [], array $headers = []): Res
    {
        return Registry::invoke($name, $body, $headers, $this->ctx);
    }
}
