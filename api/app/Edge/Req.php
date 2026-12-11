<?php

namespace App\Edge;

use App\Supa\Ctx;
use Illuminate\Http\Request;

/** Minimal Deno `Request` equivalent handed to function ports. */
class Req
{
    /** @param array<string,string> $headers lower-cased */
    public function __construct(
        public string $method,
        public array $headers,
        public string $raw,
        public ?string $ip,
        public string $url = '',
        public array $query = [],
        public string $sub = '',
    ) {}

    public static function fromLaravel(Request $r): self
    {
        $h = [];
        foreach ($r->headers->all() as $k => $v) {
            $h[strtolower($k)] = is_array($v) ? implode(', ', $v) : (string) $v;
        }

        // No proxy/CDN sits in front of the cPanel server: the TCP peer is the client IP.
        // Forwarding headers from the client are NOT trusted (same rule as SupaAuth).
        return new self($r->method(), $h, (string) $r->getContent(), (string) $r->server('REMOTE_ADDR'), $r->fullUrl(), $r->query(), (string) $r->route('rest', ''));
    }

    public static function internal(string $method, array $headers, array|string|null $body, ?string $ip = null): self
    {
        $h = [];
        foreach ($headers as $k => $v) {
            $h[strtolower($k)] = (string) $v;
        }

        return new self($method, $h, is_array($body) ? json_encode($body === [] ? new \stdClass : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string) $body, $ip);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function bearer(): string
    {
        return trim(preg_replace('/^Bearer\s+/i', '', (string) ($this->header('authorization') ?? '')));
    }

    /** Parsed JSON body (assoc arrays), or null when empty/invalid — like `await req.json()` throwing. */
    public function json(): mixed
    {
        if (trim($this->raw) === '') {
            return null;
        }
        $d = json_decode($this->raw, true);

        return json_last_error() === JSON_ERROR_NONE ? $d : null;
    }

    public function validJson(): bool
    {
        if (trim($this->raw) === '') {
            return false;
        }
        json_decode($this->raw, true);

        return json_last_error() === JSON_ERROR_NONE;
    }

    /** True when the Bearer token is a valid service_role JWT (what `requireServiceRole` checks). */
    public function isServiceRole(): bool
    {
        $c = Sb::ctxFromToken($this->bearer());

        return $c !== null && $c->role === 'service_role';
    }

    /** Context for the caller's token (anon when none/invalid). */
    public function ctx(): Ctx
    {
        return Sb::ctxFromToken($this->bearer(), $this->headers) ?? new Ctx('anon', null, [], $this->headers);
    }
}
