<?php

namespace App\Edge;

use Symfony\Component\HttpFoundation\Response as SfResponse;

class Res
{
    public mixed $data = null;
    public ?array $error = null;
    public ?int $count = null;
    public int $status = 200;

    public static function from(SfResponse $resp, ?string $acceptObject = null): self
    {
        $r = new self;
        $r->status = $resp->getStatusCode();
        $content = (string) $resp->getContent();
        $json = $content === '' ? null : json_decode($content, true);
        if ($r->status >= 400) {
            $r->error = is_array($json) ? $json + ['message' => 'error', 'code' => null, 'details' => null, 'hint' => null]
                : ['message' => $content, 'code' => null, 'details' => null, 'hint' => null];
        } else {
            $r->data = $json;
        }
        $range = $resp->headers->get('Content-Range');
        if ($range && preg_match('#/(\d+)$#', $range, $m)) {
            $r->count = (int) $m[1];
        }

        return $r;
    }

    public static function err(string $message, ?string $code = null): self
    {
        $r = new self;
        $r->error = ['message' => $message, 'code' => $code, 'details' => null, 'hint' => null];
        $r->status = 400;

        return $r;
    }
}
