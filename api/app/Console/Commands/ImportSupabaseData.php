<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-shot data importer: reads the Postgres COPY "text format" dumps that
 * migrate-data.yml exports from Supabase (one file per table, under
 * storage/app/supabase-import/<table>.txt) and bulk-inserts them into the
 * MySQL tables created by the schema migrations.
 *
 * Why not CSV + LOAD DATA: Postgres COPY ... TO STDOUT (text format, the
 * default) is an exact, unambiguous format — tab-separated columns, "\N"
 * for NULL, backslash-escaping for tab/newline/backslash/CR within a value
 * — unlike CSV it never confuses "empty string" with "NULL", which matters
 * for money/decimal/timestamp columns that would otherwise error or
 * silently corrupt on MySQL's strict mode. Column order/types come from
 * database/supabase/columns-manifest.json, generated directly from the
 * live Supabase schema (same source the migrations themselves came from).
 */
class ImportSupabaseData extends Command
{
    protected $signature = 'import:supabase
        {--tables= : comma separated table names, default = all in the manifest}
        {--truncate : truncate each target table before inserting}
        {--chunk=500 : rows per insert() call}';

    protected $description = 'Import Supabase-exported table dumps (storage/app/supabase-import/*.txt) into MySQL';

    private const NULL_MARKER = "\\N";

    public function handle(): int
    {
        $manifestPath = database_path('supabase/columns-manifest.json');
        if (! is_file($manifestPath)) {
            $this->error("manifest not found: $manifestPath");

            return self::FAILURE;
        }

        $manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);

        $wanted = $this->option('tables');
        $tables = $wanted !== null && $wanted !== ''
            ? array_map('trim', explode(',', $wanted))
            : array_keys($manifest);

        foreach ($tables as $t) {
            if (! isset($manifest[$t])) {
                $this->error("unknown table in manifest: $t");

                return self::FAILURE;
            }
        }

        $importDir = storage_path('app/supabase-import');
        $expectedCounts = [];
        $countsFile = $importDir.'/counts.json';
        if (is_file($countsFile)) {
            $expectedCounts = json_decode(file_get_contents($countsFile), true) ?? [];
        }

        $chunkSize = max(1, (int) $this->option('chunk'));
        $truncate = (bool) $this->option('truncate');

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        $summary = [];
        $overallOk = true;

        try {
            foreach ($tables as $table) {
                $file = $importDir."/{$table}.txt";
                if (! is_file($file)) {
                    $this->warn("skip {$table}: no export file at {$file}");
                    $summary[] = [$table, '-', 'skipped (no file)'];

                    continue;
                }

                $columns = array_column($manifest[$table], 'pg', 'name');
                $started = microtime(true);

                if ($truncate) {
                    DB::table($table)->truncate();
                }

                [$parsed, $inserted] = $this->importFile($table, $file, $columns, $chunkSize);

                $elapsed = round(microtime(true) - $started, 2);
                $expected = $expectedCounts[$table] ?? null;
                $note = $expected !== null && $expected !== $parsed
                    ? "MISMATCH expected {$expected}"
                    : 'ok';

                if ($note !== 'ok') {
                    $overallOk = false;
                }

                $summary[] = [$table, $inserted, "{$elapsed}s {$note}"];
                $this->line(sprintf('%-30s rows=%-8d %s', $table, $inserted, "{$elapsed}s {$note}"));
            }
            $seqFile = $importDir.'/_sequences.txt';
            if (is_file($seqFile)) {
                foreach (file($seqFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    [$seq, $last, $called] = explode("\t", $line);
                    if (! preg_match('/^[a-z_]+$/', $seq) || ! ctype_digit($last)) {
                        throw new \RuntimeException("bad sequence line: $line");
                    }
                    // Postgres setval(v, is_called) => next value v+1 (or v). MariaDB's SETVAL
                    // never moves a sequence backwards, so RESTART to set it exactly.
                    $next = $called === 't' ? ((int) $last) + 1 : (int) $last;
                    DB::statement("ALTER SEQUENCE $seq RESTART WITH $next");
                    $this->line(sprintf('%-30s setval=%s is_called=%s', $seq, $last, $called));
                }
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->newLine();
        $this->table(['table', 'rows', 'note'], $summary);

        return $overallOk ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string,string>  $columns  name => pg type, in file column order
     * @return array{0:int,1:int} [rows parsed, rows inserted]
     */
    private function importFile(string $table, string $file, array $columns, int $chunkSize): array
    {
        $names = array_keys($columns);
        $types = array_values($columns);
        $n = count($names);

        $handle = fopen($file, 'r');
        if ($handle === false) {
            throw new \RuntimeException("cannot open {$file}");
        }

        $buffer = [];
        $parsed = 0;
        $inserted = 0;

        while (($line = fgets($handle)) !== false) {
            $line = rtrim($line, "\n");
            if ($line === '') {
                continue;
            }

            $fields = explode("\t", $line);
            if (count($fields) !== $n) {
                fclose($handle);
                throw new \RuntimeException(
                    "{$table}: expected {$n} columns, got ".count($fields)." on row ".($parsed + 1)
                );
            }

            $row = [];
            foreach ($fields as $i => $raw) {
                $row[$names[$i]] = $this->castField($raw, $types[$i]);
            }

            $buffer[] = $row;
            $parsed++;

            if (count($buffer) >= $chunkSize) {
                DB::table($table)->insert($buffer);
                $inserted += count($buffer);
                $buffer = [];
            }
        }
        fclose($handle);

        if ($buffer !== []) {
            DB::table($table)->insert($buffer);
            $inserted += count($buffer);
        }

        return [$parsed, $inserted];
    }

    private function castField(string $raw, string $pgType): mixed
    {
        if ($raw === self::NULL_MARKER) {
            return null;
        }

        $value = $this->unescapeCopyText($raw);

        return match ($pgType) {
            'bool' => $value === 't' ? 1 : ($value === 'f' ? 0 : null),
            'int' => (int) $value,
            'array_text' => $this->pgArrayToJson($value),
            'timestamptz' => $this->stripTzOffset($value),
            default => $value, // text, uuid, numeric, date, json, enum
        };
    }

    /**
     * Postgres text-format timestamptz is emitted in the session timezone
     * (migrate-data.yml runs `SET timezone='UTC'` before exporting, so this
     * is always "+00"). MySQL's DATETIME/TIMESTAMP columns don't accept a
     * trailing offset at all, so it's stripped — the wall-clock value is
     * already UTC, nothing is lost.
     */
    private function stripTzOffset(string $value): string
    {
        return preg_replace('/[+-]\d{2}(:?\d{2})?$/', '', $value);
    }

    /** Undo Postgres COPY text-format backslash escaping for one field. */
    private function unescapeCopyText(string $s): string
    {
        if (! str_contains($s, '\\')) {
            return $s;
        }

        $out = '';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '\\' && $i + 1 < $len) {
                $next = $s[++$i];
                $out .= match ($next) {
                    't' => "\t",
                    'n' => "\n",
                    'r' => "\r",
                    '\\' => '\\',
                    default => $next,
                };
            } else {
                $out .= $c;
            }
        }

        return $out;
    }

    /** Postgres array literal e.g. {a,b,"c d",NULL} -> JSON array string. */
    private function pgArrayToJson(string $literal): string
    {
        $literal = trim($literal);
        if ($literal === '{}' || $literal === '') {
            return '[]';
        }
        $inner = substr($literal, 1, -1);

        $elements = [];
        $current = '';
        $inQuotes = false;
        $len = strlen($inner);
        for ($i = 0; $i < $len; $i++) {
            $c = $inner[$i];
            if ($inQuotes) {
                if ($c === '\\' && $i + 1 < $len) {
                    $current .= $inner[++$i];
                } elseif ($c === '"') {
                    $inQuotes = false;
                } else {
                    $current .= $c;
                }
            } else {
                if ($c === '"') {
                    $inQuotes = true;
                } elseif ($c === ',') {
                    $elements[] = $current;
                    $current = '';
                } else {
                    $current .= $c;
                }
            }
        }
        $elements[] = $current;

        $out = array_map(fn ($e) => $e === 'NULL' ? null : $e, $elements);

        return json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
