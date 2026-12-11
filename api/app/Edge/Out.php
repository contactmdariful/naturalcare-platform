<?php

namespace App\Edge;

use Illuminate\Http\Response;

/** Response helpers matching the edge functions' `new Response(JSON.stringify(...), { headers })`. */
class Out
{
    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public static array $cors = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Headers' => 'authorization, x-client-info, apikey, content-type, x-supabase-client-platform, x-supabase-client-platform-version, x-supabase-client-runtime, x-supabase-client-runtime-version',
    ];

    public static function json(mixed $data, int $status = 200, array $headers = []): Response
    {
        return new Response(json_encode($data, self::JSON_FLAGS), $status, $headers + ['Content-Type' => 'application/json'] + self::$cors);
    }

    public static function text(string $body, int $status = 200, array $headers = []): Response
    {
        return new Response($body, $status, $headers + ['Content-Type' => 'text/plain'] + self::$cors);
    }

    public static function options(array $extra = []): Response
    {
        return new Response('', 200, self::$cors + $extra);
    }
}
