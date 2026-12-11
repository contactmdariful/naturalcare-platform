<?php

namespace App\Edge;

class NetRes
{
    public function __construct(public int $status, public string $text, public array $headers = [], public ?string $networkError = null) {}

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function json(): mixed
    {
        $d = json_decode($this->text, true);

        return json_last_error() === JSON_ERROR_NONE ? $d : null;
    }

    public function header(string $n): ?string
    {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp($k, $n) === 0) {
                return is_array($v) ? ($v[0] ?? null) : $v;
            }
        }

        return null;
    }
}
