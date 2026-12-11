<?php

namespace App\Edge;

use Illuminate\Support\Facades\Http;

/** fetch() equivalent for outbound calls (never throws on HTTP errors; network errors become status 0). */
class Net
{
    /**
     * @param array{method?:string,headers?:array,body?:string|array|null,json?:mixed,form?:array,timeout?:float|int} $o
     */
    public static function fetch(string $url, array $o = []): NetRes
    {
        $method = strtoupper($o['method'] ?? 'GET');
        try {
            $req = Http::withHeaders($o['headers'] ?? [])->timeout((float) ($o['timeout'] ?? 25))->connectTimeout(10)->withoutRedirecting();
            if (! empty($o['follow'])) {
                $req = Http::withHeaders($o['headers'] ?? [])->timeout((float) ($o['timeout'] ?? 25))->connectTimeout(10);
            }
            $send = ['body' => null];
            if (array_key_exists('form', $o)) {
                $resp = $req->asForm()->send($method, $url, ['form_params' => $o['form']]);
            } elseif (array_key_exists('json', $o)) {
                $resp = $req->withBody(json_encode($o['json'], Out::JSON_FLAGS), 'application/json')->send($method, $url);
            } elseif (isset($o['body']) && $o['body'] !== null) {
                $ct = $o['headers']['Content-Type'] ?? $o['headers']['content-type'] ?? 'text/plain';
                $resp = $req->withBody(is_array($o['body']) ? json_encode($o['body'], Out::JSON_FLAGS) : (string) $o['body'], $ct)->send($method, $url);
            } else {
                $resp = $req->send($method, $url);
            }

            return new NetRes($resp->status(), (string) $resp->body(), $resp->headers());
        } catch (\Throwable $e) {
            return new NetRes(0, '', [], $e->getMessage());
        }
    }
}
