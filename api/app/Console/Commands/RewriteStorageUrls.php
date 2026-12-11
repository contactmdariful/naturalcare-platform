<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * After the data import: point every stored Supabase Storage URL
 *   https://<ref>.supabase.co/storage/v1/object/(sign|public|authenticated)/<bucket>/<path>[?token=...]
 * at this site's own storage API (public route, no token needed):
 *   <base>/storage/v1/object/public/<bucket>/<path>
 * Idempotent (rows already rewritten no longer match). Touches only text/varchar/json columns that contain the old host.
 * Never touches auth tables or secrets; --dry-run only counts.
 */
class RewriteStorageUrls extends Command
{
    protected $signature = 'storage:rewrite-urls {--base= : e.g. https://naturalcareltd.com/api (no trailing slash)} {--dry-run}';

    protected $description = 'Rewrite stored Supabase Storage URLs to this backend\'s /storage/v1 routes';

    private const SKIP_TABLES = ['migrations', 'jobs', 'failed_jobs', 'cache', 'cache_locks', 'sessions', 'password_reset_tokens', 'personal_access_tokens'];

    public function handle(): int
    {
        $base = rtrim((string) $this->option('base'), '/');
        if (! preg_match('#^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._/-]*)?$#', $base)) {
            $this->error('--base must be an https URL, e.g. https://naturalcareltd.com/api');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $db = DB::connection()->getDatabaseName();
        $cols = DB::select(
            "SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND DATA_TYPE IN ('varchar','text','mediumtext','longtext','json') ORDER BY 1,2",
            [$db]
        );
        // Plain form (text columns, jsonb exported from Postgres) and the JSON-escaped form (\/ inside JSON written by PHP).
        $passes = [
            ['like' => '%.supabase.co/storage/v1/%',
                're' => 'https://[A-Za-z0-9]+\\.supabase\\.co/storage/v1/object/(?:sign|public|authenticated)/([^"\\s?\\\\]+)(?:\\?token=[A-Za-z0-9._~-]+)?',
                'repl' => $base.'/storage/v1/object/public/\\1'],
            ['like' => '%.supabase.co\\\\/storage\\\\/v1\\\\/%',
                're' => 'https:\\\\/\\\\/[A-Za-z0-9]+\\.supabase\\.co\\\\/storage\\\\/v1\\\\/object\\\\/(?:sign|public|authenticated)\\\\/((?:[^"\\s?\\\\]|\\\\/)+)(?:\\?token=[A-Za-z0-9._~-]+)?',
                'repl' => str_replace('/', '\\\\/', $base).'\\\\/storage\\\\/v1\\\\/object\\\\/public\\\\/\\1'],
        ];
        $total = 0;
        foreach ($cols as $x) {
            if (in_array($x->t, self::SKIP_TABLES, true) || str_starts_with($x->t, 'auth_') || $x->t === 'users') {
                continue;
            }
            $t = str_replace('`', '', $x->t);
            $c = str_replace('`', '', $x->c);
            foreach ($passes as $ps) {
                $n = (int) DB::table($t)->where($c, 'like', $ps['like'])->count();
                if ($n === 0) {
                    continue;
                }
                $total += $n;
                $this->line(($dry ? 'would rewrite ' : 'rewriting ')."$t.$c: $n row(s)");
                if (! $dry) {
                    DB::update("UPDATE `$t` SET `$c` = REGEXP_REPLACE(`$c`, ?, ?) WHERE `$c` LIKE ?", [$ps['re'], $ps['repl'], $ps['like']]);
                    $left = (int) DB::table($t)->where($c, 'like', $ps['like'])->count();
                    if ($left > 0) {
                        $this->warn("  $left row(s) still contain a Supabase storage URL (different shape) in $t.$c");
                    }
                }
            }
        }
        $this->info("done: $total row(s) ".($dry ? 'match' : 'rewritten'));

        return self::SUCCESS;
    }
}
