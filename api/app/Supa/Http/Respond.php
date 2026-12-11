<?php

namespace App\Supa\Http;

use App\Supa\PgError;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class Respond
{
    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public static function json(mixed $data, int $status = 200, array $headers = []): Response
    {
        return new Response($data === null ? '' : json_encode($data, self::JSON_FLAGS), $status,
            ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    public static function error(\Throwable $e): Response
    {
        if ($e instanceof PgError) {
            return self::json($e->toArray(), $e->httpStatus());
        }
        if ($e instanceof \Illuminate\Database\QueryException) {
            $pg = PgError::fromQueryException($e);

            return self::json($pg->toArray(), $pg->httpStatus());
        }
        report($e);
        $msg = config('app.debug') ? $e->getMessage() : 'Internal server error';

        return self::json(['code' => 'XX000', 'details' => null, 'hint' => null, 'message' => $msg], 500);
    }

    /** All Prefer header tokens, e.g. ['return'=>'representation','count'=>'exact'] */
    public static function prefer(Request $r): array
    {
        $out = [];
        foreach ($r->headers->all('prefer') as $h) {
            foreach (explode(',', $h) as $tok) {
                $tok = trim($tok);
                if ($tok === '') {
                    continue;
                }
                [$k, $v] = array_pad(explode('=', $tok, 2), 2, '');
                $out[strtolower(trim($k))] = trim($v);
            }
        }

        return $out;
    }

    /**
     * Raw query string pairs, keeping repeated keys (id=gte.1&id=lte.5) which
     * PHP's $_GET would collapse.
     *
     * @return list<array{0:string,1:string}>
     */
    public static function pairs(Request $r): array
    {
        $qs = (string) $r->server('QUERY_STRING');
        $out = [];
        foreach ($qs === '' ? [] : explode('&', $qs) as $part) {
            if ($part === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
            $out[] = [urldecode($k), urldecode($v)];
        }

        return $out;
    }

    public static function wantsObject(Request $r): bool
    {
        return str_contains(strtolower((string) $r->header('Accept')), 'application/vnd.pgrst.object+json');
    }
}
