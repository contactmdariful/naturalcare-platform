<?php

namespace App\Supa\Rpc;

use App\Supa\Ctx;
use App\Supa\PgError;

/**
 * /rest/v1/rpc/{fn} dispatcher. Each ported Postgres function is a static
 * method on a class in this namespace, registered in REGISTRY with its
 * named parameters (and defaults) so argument matching behaves like
 * PostgREST: unknown function or unknown/missing argument -> PGRST202.
 */
class Rpc
{
    /** fn => [class, method, params(name => default|REQUIRED)] */
    public const REQUIRED = "\0required";

    private static function registry(): array
    {
        return [
            // filled in as functions are ported
        ];
    }

    public static function has(string $fn): bool
    {
        return isset(self::registry()[$fn]);
    }

    public static function call(string $fn, array $args, Ctx $ctx): mixed
    {
        $def = self::registry()[$fn] ?? null;
        $sig = '('.implode(', ', array_keys($args)).')';
        if ($def === null) {
            throw new PgError('PGRST202', "Could not find the function public.$fn$sig in the schema cache",
                'Searched for the function public.'.$fn.' with parameters '.implode(', ', array_keys($args)).' or with a single unnamed json/jsonb parameter, but no matches were found in the schema cache.', status: 404);
        }
        [$class, $method, $params] = $def;
        $call = [];
        foreach ($params as $name => $default) {
            if (array_key_exists($name, $args)) {
                $call[$name] = $args[$name];
            } elseif ($default !== self::REQUIRED) {
                $call[$name] = $default;
            } else {
                throw new PgError('PGRST202', "Could not find the function public.$fn$sig in the schema cache", status: 404);
            }
        }
        foreach (array_keys($args) as $k) {
            if (! array_key_exists($k, $params)) {
                throw new PgError('PGRST202', "Could not find the function public.$fn$sig in the schema cache", status: 404);
            }
        }

        return Ctx::as($ctx, fn () => $class::$method($ctx, ...$call));
    }
}
