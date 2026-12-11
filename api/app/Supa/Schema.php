<?php

namespace App\Supa;

/**
 * Table / column / PK / FK map generated from the live Supabase catalog
 * (database/supabase/schema.json). Column order, Postgres type, nullability
 * and the original Postgres default expression are kept so reads and writes
 * behave like PostgREST did.
 */
class Schema
{
    private static ?array $data = null;

    private static ?array $colIndex = null;

    public static function data(): array
    {
        if (self::$data === null) {
            self::$data = json_decode(file_get_contents(database_path('supabase/schema.json')), true, flags: JSON_THROW_ON_ERROR);
        }

        return self::$data;
    }

    /** Exposed through /rest/v1 (everything from Supabase's public schema; not our internal users table). */
    public static function exposed(string $table): bool
    {
        $t = self::data()['tables'][$table] ?? null;

        return $t !== null && empty($t['internal']);
    }

    public static function exists(string $table): bool
    {
        return isset(self::data()['tables'][$table]);
    }

    /** @return array<string,array{name:string,pg:string,nullable:bool,default:?string}> */
    public static function columns(string $table): array
    {
        if (self::$colIndex === null) {
            self::$colIndex = [];
            foreach (self::data()['tables'] as $t => $def) {
                foreach ($def['columns'] as $c) {
                    self::$colIndex[$t][$c['name']] = $c;
                }
            }
        }

        return self::$colIndex[$table] ?? [];
    }

    public static function column(string $table, string $col): ?array
    {
        return self::columns($table)[$col] ?? null;
    }

    public static function pk(string $table): array
    {
        return self::data()['tables'][$table]['pk'] ?? [];
    }

    /** @return list<list<string>> */
    public static function uniques(string $table): array
    {
        return self::data()['tables'][$table]['unique'] ?? [];
    }

    /** FKs that PostgREST could embed through (both ends exposed). */
    public static function fks(): array
    {
        return array_values(array_filter(self::data()['fks'], fn ($f) => self::exposed($f['table']) && self::exposed($f['ref_table'])));
    }
}
