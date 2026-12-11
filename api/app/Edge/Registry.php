<?php

namespace App\Edge;

use App\Supa\Ctx;
use App\Supa\Jwt;
use Illuminate\Http\Response;

/** Maps /functions/v1/{name} to the PHP port, and lets ports call each other in-process. */
class Registry
{
    /** @return array<string,class-string<EdgeFn>> */
    public static function map(): array
    {
        return config('edge.functions', []);
    }

    public static function resolve(string $name): ?EdgeFn
    {
        $class = self::map()[$name] ?? null;

        return $class ? app($class) : null;
    }

    public static function handle(string $name, Req $req): Response
    {
        $fn = self::resolve($name);
        if (! $fn) {
            return Out::json(['code' => 'NOT_FOUND', 'message' => 'Requested function was not found'], 404);
        }
        try {
            return $fn->handle($req);
        } catch (\Throwable $e) {
            report($e);

            return Out::json(['error' => config('app.debug') ? $e->getMessage() : 'Internal server error'], 500);
        }
    }

    /** supabase.functions.invoke(name, {body, headers}) equivalent, in-process. */
    public static function invoke(string $name, array $body = [], array $headers = [], ?Ctx $as = null): Res
    {
        $h = array_change_key_case($headers, CASE_LOWER) + ['content-type' => 'application/json'];
        if (! isset($h['authorization'])) {
            $h['authorization'] = 'Bearer '.self::serviceToken();
        }
        $resp = self::handle($name, Req::internal('POST', $h, $body));
        $res = new Res;
        $res->status = $resp->getStatusCode();
        $content = (string) $resp->getContent();
        $json = $content === '' ? null : json_decode($content, true);
        if ($res->status >= 400) {
            $res->error = ['message' => 'Edge Function returned a non-2xx status code', 'context' => $json];
        } else {
            $res->data = $json ?? ($content !== '' ? $content : null);
        }

        return $res;
    }

    /** Long-lived service_role JWT (this backend's SUPABASE_SERVICE_ROLE_KEY equivalent). */
    public static function serviceToken(): string
    {
        return Jwt::encode(['iss' => 'supabase', 'role' => 'service_role', 'iat' => time(), 'exp' => time() + 3600]);
    }
}
