<?php

namespace App\Supa\Query;

use App\Supa\PgError;
use App\Supa\Schema;

/** PostgREST-style relationship resolution for embedded resources, from FK metadata. */
class Rel
{
    /**
     * @return array{kind:string,table:string,local:list<string>,remote:list<string>}
     *   kind 'one' = object (many-to-one / one-to-one), 'many' = array (one-to-many)
     */
    public static function resolve(string $parent, string $name, ?string $hint): array
    {
        $fks = Schema::fks();
        $cands = [];

        if (Schema::exposed($name)) {
            foreach ($fks as $fk) {
                if ($fk['table'] === $parent && $fk['ref_table'] === $name && self::hintOk($fk, $hint, $fk['columns'])) {
                    $cands[] = ['kind' => 'one', 'table' => $name, 'local' => $fk['columns'], 'remote' => $fk['ref_columns'], 'fk' => $fk['name']];
                }
                if ($fk['ref_table'] === $parent && $fk['table'] === $name && self::hintOk($fk, $hint, $fk['columns'])) {
                    $kind = self::isUniqueOn($name, $fk['columns']) ? 'one' : 'many';
                    $cands[] = ['kind' => $kind, 'table' => $name, 'local' => $fk['ref_columns'], 'remote' => $fk['columns'], 'fk' => $fk['name']];
                }
            }
            // self-referencing FK appears twice (both directions); PostgREST treats the
            // plain table name on a self-reference as the many-to-one side.
            if (count($cands) === 2 && $parent === $name && $cands[0]['fk'] === $cands[1]['fk']) {
                $cands = [$cands[0]];
            }
        } else {
            // embedding through an FK column ("products:product_id(...)") or FK name
            foreach ($fks as $fk) {
                if ($fk['table'] === $parent && ($fk['columns'] === [$name] || $fk['name'] === $name)) {
                    $cands[] = ['kind' => 'one', 'table' => $fk['ref_table'], 'local' => $fk['columns'], 'remote' => $fk['ref_columns'], 'fk' => $fk['name']];
                }
            }
        }

        if (count($cands) === 1) {
            return $cands[0];
        }
        if ($cands === []) {
            if (! Schema::exposed($name) && ! Schema::column($parent, $name)) {
                throw new PgError('PGRST200', "Could not find a relationship between '$parent' and '$name' in the schema cache",
                    "Searched for a foreign key relationship between '$parent' and '$name' in the schema 'public', but no matches were found.", status: 400);
            }
            throw new PgError('PGRST200', "Could not find a relationship between '$parent' and '$name' in the schema cache", status: 400);
        }
        throw new PgError('PGRST201', "Could not embed because more than one relationship was found for '$parent' and '$name'",
            null, "Try changing '$name' to one of the following: ".implode(', ', array_map(fn ($c) => "'$name!{$c['fk']}'", $cands)), status: 300);
    }

    private static function hintOk(array $fk, ?string $hint, array $cols): bool
    {
        return $hint === null || $hint === $fk['name'] || $cols === [$hint];
    }

    private static function isUniqueOn(string $table, array $cols): bool
    {
        $sorted = $cols;
        sort($sorted);
        foreach (array_merge([Schema::pk($table)], Schema::uniques($table)) as $u) {
            sort($u);
            if ($u === $sorted) {
                return true;
            }
        }

        return false;
    }
}
