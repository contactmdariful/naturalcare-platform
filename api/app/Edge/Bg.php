<?php

namespace App\Edge;

/**
 * Work that must not delay the HTTP response (EdgeRuntime.waitUntil equivalent).
 * Runs after the response has been flushed to the client; flush() is used by tests/CLI.
 */
class Bg
{
    /** @var list<callable> */
    private static array $queue = [];
    private static ?int $hookedApp = null;

    public static function defer(callable $fn): void
    {
        self::$queue[] = $fn;
        if (self::$hookedApp !== spl_object_id(app())) {
            self::$hookedApp = spl_object_id(app());
            app()->terminating(fn () => self::flush());
        }
    }

    public static function flush(): void
    {
        @set_time_limit(120);
        while ($fn = array_shift(self::$queue)) {
            try {
                $fn();
            } catch (\Throwable $e) {
                error_log('background task failed: '.$e->getMessage());
                report($e);
            }
        }
    }
}
