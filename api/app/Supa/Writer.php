<?php

namespace App\Supa;

use App\Supa\Query\Reader;
use App\Supa\Triggers\Triggers;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * All table writes go through here — REST (/rest/v1) writes and the PHP
 * ports of Postgres functions alike — so Postgres semantics hold everywhere:
 *  - omitted columns get the column's original Postgres default
 *    (now(), gen_random_uuid(), literals, auth.uid());
 *  - row-level BEFORE/AFTER triggers fire per row, in Postgres order
 *    (alphabetical by trigger name), and may modify NEW / skip the row / raise;
 *  - RLS USING restricts affected rows and WITH CHECK validates new rows
 *    ($rls=false for SECURITY DEFINER function ports, like Postgres).
 *
 * Rows are in "DB format": bool 0/1, json as JSON text, timestamps
 * 'Y-m-d H:i:s.u' UTC — the same values MySQL returns.
 */
class Writer
{
    public function __construct(private Ctx $ctx, private bool $rls = true) {}

    /** current_user IN ('authenticated','anon') — a direct client write, not a server action. */
    private function client(): bool
    {
        return $this->rls && ! $this->ctx->isService();
    }

    public static function as(Ctx $ctx, bool $rls = true): self
    {
        return new self($ctx, $rls);
    }

    /** Convert a JSON-decoded request row into DB format (only the given columns). */
    public static function fromJsonRow(string $table, array|object $row, ?array $onlyColumns = null): array
    {
        $row = (array) $row;
        $cols = Schema::columns($table);
        foreach (array_keys($row) as $k) {
            if (! isset($cols[$k])) {
                throw new PgError('PGRST204', "Could not find the '$k' column of '$table' in the schema cache");
            }
        }
        $out = [];
        foreach ($onlyColumns ?? array_keys($row) as $k) {
            if (! isset($cols[$k])) {
                throw new PgError('PGRST204', "Could not find the '$k' column of '$table' in the schema cache");
            }
            if (array_key_exists($k, $row)) {
                $out[$k] = Casts::fromJson($cols[$k]['pg'], $row[$k]);
            }
        }

        return $out;
    }

    /**
     * @param  list<array>  $rows  DB-format values; a missing key = use the Postgres default
     * @param  array  $explicitNull  columns that must be NULL when missing (PostgREST `columns=` without missing=default)
     * @return list<array> primary keys of rows written (inserted or upserted)
     */
    public function insert(string $table, array $rows, array $explicitNull = [], ?string $resolution = null, ?array $onConflict = null): array
    {
        $pol = Policies::for($this->ctx);
        if ($this->rls) {
            $pol->assertGrant($table, 'INSERT');
            if ($resolution === 'merge') {
                $pol->assertGrant($table, 'UPDATE');
            }
        }
        $pks = [];
        $target = $onConflict ?: Schema::pk($table);

        foreach ($rows as $given) {
            foreach ($explicitNull as $c) {
                if (! array_key_exists($c, $given)) {
                    $given[$c] = null;
                }
            }

            if ($resolution !== null) {
                $existing = $this->findByColumns($table, $target, $given);
                if ($existing !== null) {
                    if ($resolution === 'ignore') {
                        continue;
                    }
                    $changes = array_diff_key($given, array_flip($target));
                    $pks[] = $this->updateRow($table, $existing, $changes, upsert: true) ?? self::pkOf($table, $existing);

                    continue;
                }
            }

            $new = $this->withDefaults($table, $given);
            $new = Triggers::before('INSERT', $table, null, $new, $this->ctx, $this->client());
            if ($new === null) {
                continue;
            }
            Casts::enumCheck($table, $new);
            $this->exec(fn () => DB::table($table)->insert($new), $table);
            Triggers::after('INSERT', $table, null, $this->reload($table, $new), $this->ctx, $this->client());
            $pks[] = self::pkOf($table, $new);
        }

        if ($this->rls) {
            $this->assertCheck($table, 'INSERT', $pks);
        }

        return $pks;
    }

    /**
     * Update every row matching $plan (a Reader plan: filters/logic) with $changes.
     *
     * @return list<array> primary keys of updated rows
     */
    public function update(string $table, array $plan, array $changes): array
    {
        if ($this->rls) {
            Policies::for($this->ctx)->assertGrant($table, 'UPDATE');
        }
        $pks = [];
        foreach ($this->matching($table, $plan, 'UPDATE') as $old) {
            $pk = $this->updateRow($table, $old, $changes);
            if ($pk !== null) {
                $pks[] = $pk;
            }
        }
        if ($this->rls) {
            $this->assertCheck($table, 'UPDATE', $pks);
        }

        return $pks;
    }

    /** Update one known row (by primary key values) — for function ports. Returns the new row or null if skipped. */
    public function updateWhere(string $table, array $where, array $changes): array
    {
        $out = [];
        $q = DB::table($table)->lockForUpdate();
        foreach ($where as $k => $v) {
            is_array($v) ? $q->whereIn($k, $v) : ($v === null ? $q->whereNull($k) : $q->where($k, $v));
        }
        foreach ($q->get() as $old) {
            $pk = $this->updateRow($table, (array) $old, $changes);
            if ($pk !== null) {
                $out[] = $this->reload($table, $pk);
            }
        }

        return $out;
    }

    public function deleteWhere(string $table, array $where): array
    {
        $q = DB::table($table)->lockForUpdate();
        foreach ($where as $k => $v) {
            is_array($v) ? $q->whereIn($k, $v) : ($v === null ? $q->whereNull($k) : $q->where($k, $v));
        }

        return $this->deleteRows($table, array_map(fn ($r) => (array) $r, $q->get()->all()));
    }

    /** @return list<array> the deleted rows (DB format), as they were */
    public function delete(string $table, array $plan): array
    {
        if ($this->rls) {
            Policies::for($this->ctx)->assertGrant($table, 'DELETE');
        }

        return $this->deleteRows($table, $this->matching($table, $plan, 'DELETE'));
    }

    private function deleteRows(string $table, array $rows): array
    {
        $deleted = [];
        foreach ($rows as $old) {
            $old = Triggers::before('DELETE', $table, $old, null, $this->ctx, $this->client());
            if ($old === null) {
                continue;
            }
            $this->exec(fn () => $this->wherePk(DB::table($table), $table, $old)->delete(), $table);
            Triggers::after('DELETE', $table, $old, null, $this->ctx, $this->client());
            $deleted[] = $old;
        }

        return $deleted;
    }

    /** Insert a single DB-format row (defaults + triggers), returning the stored row. For function ports. */
    public function insertRow(string $table, array $row): ?array
    {
        $pks = $this->insert($table, [$row]);

        return $pks ? $this->reload($table, $pks[0]) : null;
    }

    // ------------------------------------------------------------------ internals

    private function updateRow(string $table, array $old, array $changes, bool $upsert = false): ?array
    {
        if ($this->rls && $upsert) {
            // ON CONFLICT DO UPDATE: the existing row must pass the UPDATE USING policy
            $u = Policies::for($this->ctx)->using($table, 'UPDATE', 'x');
            if ($u !== null && ! $this->rowSatisfies($table, $old, $u)) {
                throw new PgError('42501', "new row violates row-level security policy (USING expression) for table \"$table\"", status: 403);
            }
        }
        $new = array_merge($old, $changes);
        $new = Triggers::before('UPDATE', $table, $old, $new, $this->ctx, $this->client());
        if ($new === null) {
            return null;
        }
        Casts::enumCheck($table, $new);
        $diff = [];
        foreach ($new as $k => $v) {
            if (! array_key_exists($k, $old) || $old[$k] !== $v) {
                $diff[$k] = $v;
            }
        }
        if ($diff !== []) {
            $this->exec(fn () => $this->wherePk(DB::table($table), $table, $old)->update($diff), $table);
        }
        $stored = $this->reload($table, $new);
        Triggers::after('UPDATE', $table, $old, $stored, $this->ctx, $this->client());

        return self::pkOf($table, $stored);
    }

    /** Rows matching a plan's filters + RLS for $cmd, locked for update. */
    private function matching(string $table, array $plan, string $cmd): array
    {
        $reader = new Reader($this->ctx, $this->rls);
        [$where, $b] = $reader->where(['children' => []] + $plan, 'x', $cmd);
        $sql = "SELECT x.* FROM `$table` x WHERE $where";
        if (($plan['limit'] ?? null) !== null) {
            $sql .= ' LIMIT '.(int) $plan['limit'];
        }

        return array_map(fn ($r) => (array) $r, DB::select($sql.' FOR UPDATE', $b));
    }

    private function withDefaults(string $table, array $given): array
    {
        $row = [];
        foreach (Schema::columns($table) as $name => $def) {
            if (array_key_exists($name, $given)) {
                $row[$name] = $given[$name];

                continue;
            }
            [$has, $val] = Casts::pgDefault($def['default'], $def['pg']);
            if ($has) {
                $row[$name] = $val;
            } elseif ($def['default'] === null) {
                $row[$name] = null;   // Postgres: omitted column without default is NULL
            }
            // else: an expression we don't evaluate — let MySQL's default apply
        }

        return $row;
    }

    private function findByColumns(string $table, array $cols, array $row): ?array
    {
        $q = DB::table($table)->lockForUpdate();
        foreach ($cols as $c) {
            if (! array_key_exists($c, $row) || $row[$c] === null) {
                return null;   // NULLs never conflict
            }
            $q->where($c, $row[$c]);
        }
        $r = $q->first();

        return $r ? (array) $r : null;
    }

    private function assertCheck(string $table, string $cmd, array $pks): void
    {
        if ($pks === []) {
            return;
        }
        $check = Policies::for($this->ctx)->check($table, $cmd, 'x');
        if ($check === null) {
            return;
        }
        foreach ($pks as $pk) {
            if (! $this->rowSatisfies($table, $pk, $check)) {
                throw new PgError('42501', "new row violates row-level security policy for table \"$table\"", status: 403);
            }
        }
    }

    private function rowSatisfies(string $table, array $pkRow, string $predicate): bool
    {
        $where = [];
        $b = [];
        foreach (Schema::pk($table) as $c) {
            $where[] = "x.`$c` = ?";
            $b[] = $pkRow[$c];
        }

        return DB::selectOne("SELECT COUNT(*) AS c FROM `$table` x WHERE ".implode(' AND ', $where)." AND COALESCE(($predicate), 0)", $b)->c > 0;
    }

    private function wherePk($q, string $table, array $row)
    {
        foreach (Schema::pk($table) as $c) {
            $q->where($c, $row[$c]);
        }

        return $q;
    }

    public static function pkOf(string $table, array $row): array
    {
        $pk = [];
        foreach (Schema::pk($table) as $c) {
            $pk[$c] = $row[$c] ?? null;
        }

        return $pk;
    }

    public function reload(string $table, array $row): array
    {
        $r = $this->wherePk(DB::table($table), $table, $row)->first();

        return $r ? (array) $r : $row;
    }

    private function exec(callable $fn, string $table): mixed
    {
        try {
            return $fn();
        } catch (QueryException $e) {
            throw PgError::fromQueryException($e, $table);
        }
    }
}
