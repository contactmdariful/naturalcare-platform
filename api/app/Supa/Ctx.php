<?php

namespace App\Supa;

/**
 * Request-scoped equivalent of what Postgres functions read through
 * auth.uid(), auth.jwt()->>'role', current_setting('request.headers') and
 * set_config('app.*', ..., true) — one instance per HTTP request (or per
 * internal call, e.g. an edge-function port running as service_role).
 */
class Ctx
{
    /** @var array<string,string> transaction-local settings (set_config(..., true)) */
    public array $settings = [];

    public function __construct(
        public string $role = 'anon',          // anon | authenticated | service_role
        public ?string $uid = null,
        public array $claims = [],
        public array $headers = [],             // lower-cased request headers
    ) {}

    private static ?Ctx $current = null;

    public static function current(): Ctx
    {
        return self::$current ??= new Ctx();
    }

    public static function set(Ctx $ctx): void
    {
        self::$current = $ctx;
    }

    public static function service(): Ctx
    {
        return new Ctx('service_role');
    }

    /** Run $fn with $ctx as the current context, restoring the previous one after. */
    public static function as(Ctx $ctx, callable $fn): mixed
    {
        $prev = self::$current;
        self::$current = $ctx;
        try {
            return $fn();
        } finally {
            self::$current = $prev;
        }
    }

    public function isService(): bool
    {
        return $this->role === 'service_role';
    }

    /** auth.jwt()->>'role' NOT IN ('anon','authenticated') */
    public function isPrivileged(): bool
    {
        return ! in_array($this->role, ['anon', 'authenticated'], true);
    }

    public function setting(string $key): ?string
    {
        return $this->settings[$key] ?? null;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
