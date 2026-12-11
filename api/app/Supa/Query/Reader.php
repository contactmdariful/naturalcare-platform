<?php

namespace App\Supa\Query;

use App\Supa\Casts;
use App\Supa\Ctx;
use App\Supa\PgError;
use App\Supa\Policies;
use App\Supa\Schema;
use Illuminate\Support\Facades\DB;

/**
 * Executes a PostgREST read (GET/HEAD, and the RETURNING side of writes)
 * against MySQL: filters, logic trees, RLS, embeds (incl. !inner), order
 * with Postgres NULL ordering, limit/offset, exact count, and projection to
 * PostgREST's JSON shape.
 */
class Reader
{
    private int $aliasSeq = 0;

    public function __construct(private Ctx $ctx, private bool $rls = true) {}

    /**
     * Build the node tree for $table from raw query pairs.
     *
     * @param  list<array{0:string,1:string}>  $pairs
     */
    public function plan(string $table, array $pairs, ?string $select = null): array
    {
        self::assertTable($table);
        $selectStr = $select;
        foreach ($pairs as [$k, $v]) {
            if ($k === 'select') {
                $selectStr = $v;
            }
        }
        $root = $this->node($table, Parse::select($selectStr ?? '*'));

        foreach ($pairs as [$k, $v]) {
            if (in_array($k, ['select', 'columns', 'on_conflict'], true)) {
                continue;
            }
            $negLogic = false;
            if (preg_match('/^(?:(.+)\.)?not\.(or|and)$/', $k, $m)) {
                $negLogic = true;
                $k = ($m[1] !== '' ? $m[1].'.' : '').$m[2];
            }
            $segs = explode('.', $k);
            $last = array_pop($segs);
            $node = &$root;
            foreach ($segs as $seg) {
                if (! isset($node['children'][$seg])) {
                    // PostgREST also accepts the embedded relation's own name when the embed is aliased
                    // (select=review:customer_reviews!inner(*)&customer_reviews.is_active=eq.true).
                    foreach ($node['children'] as $ak => $ch) {
                        if (($ch['relname'] ?? null) === $seg) {
                            $seg = $ak;
                            break;
                        }
                    }
                }
                if (! isset($node['children'][$seg])) {
                    throw new PgError('PGRST108', "'$seg' is not an embedded resource in this request",
                        null, "Verify that '$seg' is included in the 'select' query parameter.");
                }
                $node = &$node['children'][$seg];
            }
            match (true) {
                $last === 'order' => $node['order'] = Parse::order($v),
                $last === 'limit' => $node['limit'] = (int) $v,
                $last === 'offset' => $node['offset'] = (int) $v,
                $last === 'or', $last === 'and' => $node['logic'][] = Parse::logic($last, $v, $negLogic),
                default => $this->addFilter($node, $last, $v),
            };
            unset($node);
        }

        return $root;
    }

    private function addFilter(array &$node, string $col, string $v): void
    {
        $ov = Parse::opValue($v);
        // filter on an embedded resource itself: rel=is.null / rel=not.is.null
        if (isset($node['children'][$col])) {
            if ($ov['op'] !== 'is' || strtolower($ov['val']) !== 'null') {
                throw new PgError('PGRST100', "only is.null / not.is.null filters are supported on embedded resource '$col'");
            }
            $node['children'][$col]['exists'] = $ov['neg'];   // not.is.null => must exist

            return;
        }
        $node['filters'][] = ['col' => $col] + $ov;
    }

    private function node(string $table, array $items): array
    {
        $node = ['table' => $table, 'items' => $items, 'filters' => [], 'logic' => [], 'order' => [], 'limit' => null,
            'offset' => null, 'children' => [], 'inner' => false, 'exists' => null, 'rel' => null];
        foreach ($items as $it) {
            if ($it['t'] === 'embed') {
                $rel = Rel::resolve($table, $it['name'], $it['hint']);
                $child = $this->node($rel['table'], $it['items']);
                $child['rel'] = $rel;
                $child['relname'] = $it['name'];
                $child['inner'] = $it['inner'];
                $node['children'][$it['alias']] = $child;
            } elseif ($it['t'] === 'col' && ! Schema::column($table, $it['name'])) {
                throw new PgError('42703', "column $table.{$it['name']} does not exist");
            }
        }

        return $node;
    }

    public static function assertTable(string $table): void
    {
        if (! Schema::exposed($table)) {
            throw new PgError('PGRST205', "Could not find the table 'public.$table' in the schema cache", status: 404);
        }
    }

    /** @return array{rows:list<array>,count:?int} */
    public function run(array $plan, bool $wantCount = false, bool $wantRows = true, ?array $restrictPk = null): array
    {
        $table = $plan['table'];
        $this->grant($plan);
        $a = $this->alias();
        [$where, $b] = $this->where($plan, $a);
        if ($restrictPk !== null) {
            [$w2, $b2] = $this->pkIn($table, $a, $restrictPk);
            $where .= " AND $w2";
            $b = array_merge($b, $b2);
        }

        $count = null;
        if ($wantCount) {
            $count = (int) DB::selectOne("SELECT COUNT(*) AS c FROM `$table` $a WHERE $where", $b)->c;
        }
        if (! $wantRows) {
            return ['rows' => [], 'count' => $count];
        }

        [$orderSql, $ob] = $this->orderSql($plan, $a);
        $sql = "SELECT $a.* FROM `$table` $a WHERE $where$orderSql";
        $b = array_merge($b, $ob);
        if ($plan['limit'] !== null) {
            $sql .= ' LIMIT '.max(0, (int) $plan['limit']);
        }
        if ($plan['offset'] !== null) {
            $sql .= ($plan['limit'] === null ? ' LIMIT 18446744073709551615' : '').' OFFSET '.max(0, (int) $plan['offset']);
        }
        $rows = array_map(fn ($r) => (array) $r, DB::select($sql, $b));

        return ['rows' => $this->project($plan, $rows), 'count' => $count];
    }

    private function grant(array $plan): void
    {
        if ($this->rls) {
            Policies::for($this->ctx)->assertGrant($plan['table'], 'SELECT');
        }
        foreach ($plan['children'] as $c) {
            $this->grant($c);
        }
    }

    private function alias(): string
    {
        return 't'.(++$this->aliasSeq);
    }

    /** WHERE for a node: filters + logic + RLS + inner/exists embeds. */
    public function where(array $node, string $a, string $cmd = 'SELECT'): array
    {
        $parts = ['1=1'];
        $b = [];
        foreach ($node['filters'] as $f) {
            [$s, $fb] = $this->cond($node['table'], $a, $f);
            $parts[] = $s;
            $b = array_merge($b, $fb);
        }
        foreach ($node['logic'] as $l) {
            [$s, $lb] = $this->logic($node['table'], $a, $l);
            $parts[] = $s;
            $b = array_merge($b, $lb);
        }
        if ($this->rls) {
            $u = Policies::for($this->ctx)->using($node['table'], $cmd, $a);
            if ($u !== null) {
                $parts[] = "($u)";
            }
        }
        foreach ($node['children'] as $child) {
            if ($child['inner'] || $child['exists'] !== null) {
                [$s, $cb] = $this->existsChild($child, $a);
                $parts[] = ($child['exists'] === false) ? "NOT $s" : $s;
                $b = array_merge($b, $cb);
            }
        }

        return [implode(' AND ', $parts), $b];
    }

    private function existsChild(array $child, string $parentAlias): array
    {
        $c = $this->alias();
        [$w, $b] = $this->where($child, $c);
        $link = "$c.`{$child['rel']['remote'][0]}` = $parentAlias.`{$child['rel']['local'][0]}`";

        return ["EXISTS (SELECT 1 FROM `{$child['table']}` $c WHERE $link AND $w)", $b];
    }

    private function pkIn(string $table, string $a, array $pkRows): array
    {
        $pk = Schema::pk($table);
        if ($pkRows === []) {
            return ['1=0', []];
        }
        $or = [];
        $b = [];
        foreach ($pkRows as $r) {
            $and = [];
            foreach ($pk as $c) {
                $and[] = "$a.`$c` = ?";
                $b[] = $r[$c];
            }
            $or[] = '('.implode(' AND ', $and).')';
        }

        return ['('.implode(' OR ', $or).')', $b];
    }

    // ------------------------------------------------------------------ filters

    /** Column (or json path) SQL expression + its Postgres type. */
    private function colExpr(string $table, string $a, string $col): array
    {
        $path = [];
        if (str_contains($col, '->')) {
            $segs = preg_split('/(->>|->)/', $col, -1, PREG_SPLIT_DELIM_CAPTURE);
            $col = array_shift($segs);
            for ($i = 0; $i < count($segs); $i += 2) {
                $path[] = [$segs[$i] === '->>', trim($segs[$i + 1], "'")];
            }
        }
        $def = Schema::column($table, $col);
        if (! $def) {
            throw new PgError('42703', "column $table.$col does not exist");
        }
        $expr = "$a.`$col`";
        if (! $path) {
            return [$expr, $def['pg']];
        }
        $jp = '$';
        foreach ($path as [, $key]) {
            $jp .= ctype_digit($key) ? "[$key]" : '."'.str_replace('"', '\\"', $key).'"';
        }
        $text = end($path)[0];

        return [$text ? "JSON_UNQUOTE(JSON_EXTRACT($expr, '$jp'))" : "JSON_EXTRACT($expr, '$jp')", $text ? 'text' : 'json'];
    }

    public function cond(string $table, string $a, array $f): array
    {
        [$expr, $pg] = $this->colExpr($table, $a, $f['col']);
        $op = $f['op'];
        $val = $f['val'];

        if ($f['mod'] !== null) {
            $vals = Parse::list($val);
            $joins = [];
            $b = [];
            foreach ($vals as $v) {
                [$s, $vb] = $this->cond($table, $a, ['col' => $f['col'], 'neg' => false, 'op' => $op, 'mod' => null, 'val' => $v]);
                $joins[] = $s;
                $b = array_merge($b, $vb);
            }
            $sql = $joins ? '('.implode($f['mod'] === 'any' ? ' OR ' : ' AND ', $joins).')' : ($f['mod'] === 'any' ? '1=0' : '1=1');

            return [$f['neg'] ? "NOT $sql" : $sql, $b];
        }

        // columns are utf8mb4_bin, so eq/in/like are already case-sensitive like Postgres
        $bin = '';
        $b = [];
        switch ($op) {
            case 'eq': case 'neq': case 'gt': case 'gte': case 'lt': case 'lte':
                $sym = ['eq' => '=', 'neq' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$op];
                $b[] = $this->bindValue($pg, $val);
                $sql = "$expr $sym ?".$bin;
                break;
            case 'like': case 'ilike':
                $b[] = str_replace('*', '%', $val);
                $sql = $op === 'like' ? "$expr LIKE ?" : "$expr COLLATE utf8mb4_unicode_ci LIKE ?";
                break;
            case 'match': case 'imatch':
                $b[] = $val;
                $sql = $op === 'match' ? "$expr REGEXP BINARY ?" : "LOWER($expr) REGEXP LOWER(?)";
                break;
            case 'in':
                $vals = Parse::list($val);
                if ($vals === []) {
                    $sql = '1=0';
                    break;
                }
                foreach ($vals as $v) {
                    $b[] = $this->bindValue($pg, $v);
                }
                $sql = "$expr IN (".implode(',', array_fill(0, count($vals), '?')).")$bin";
                break;
            case 'is':
                $sql = match (strtolower($val)) {
                    'null' => "$expr IS NULL",
                    'not_null' => "$expr IS NOT NULL",
                    'true' => "$expr = 1",
                    'false' => "$expr = 0",
                    'unknown' => "$expr IS NULL",
                    default => throw new PgError('PGRST100', "failed to parse filter (is.$val)"),
                };
                break;
            case 'isdistinct':
                $b[] = $this->bindValue($pg, $val);
                $sql = "NOT ($expr <=> ?)";
                break;
            case 'cs': case 'cd': case 'ov':
                $json = $this->containerValue($pg, $val);
                $b[] = $json;
                $sql = match ($op) {
                    'cs' => "JSON_CONTAINS($expr, ?)",
                    'cd' => "JSON_CONTAINS(?, $expr)",
                    'ov' => "JSON_OVERLAPS($expr, ?)",
                };
                break;
            default:
                throw new PgError('PGRST100', "operator '$op' is not supported by this backend");
        }

        return [$f['neg'] ? "NOT ($sql)" : $sql, $b];
    }

    private function bindValue(string $pg, string $val): mixed
    {
        return match ($pg) {
            'json', 'array_text' => $val,
            default => Casts::fromJson($pg, $val),
        };
    }

    private function containerValue(string $pg, string $val): string
    {
        $val = trim($val);
        if ($pg === 'array_text' || (str_starts_with($val, '{') && ! str_contains($val, ':'))) {
            return json_encode(Casts::parsePgArrayLiteral($val));
        }
        if (str_starts_with($val, '[') || str_starts_with($val, '{')) {
            return $val;
        }

        return json_encode(Parse::list($val));
    }

    public function logic(string $table, string $a, array $tree): array
    {
        $parts = [];
        $b = [];
        foreach ($tree['items'] as $it) {
            [$s, $ib] = isset($it['logic']) ? $this->logic($table, $a, $it) : $this->cond($table, $a, $it);
            $parts[] = $s;
            $b = array_merge($b, $ib);
        }
        $sql = $parts ? '('.implode($tree['logic'] === 'or' ? ' OR ' : ' AND ', $parts).')' : '1=1';

        return [$tree['neg'] ? "NOT $sql" : $sql, $b];
    }

    // ------------------------------------------------------------------ order

    private function orderSql(array $node, string $a): array
    {
        if (! $node['order']) {
            return ['', []];
        }
        $parts = [];
        foreach ($node['order'] as $o) {
            if (preg_match('/^([A-Za-z0-9_]+)\(([A-Za-z0-9_]+)\)$/', $o['col'], $m)) {
                $child = $node['children'][$m[1]] ?? null;
                if (! $child || $child['rel']['kind'] !== 'one') {
                    throw new PgError('PGRST118', "A related order on '{$m[1]}' is not possible");
                }
                $c = $this->alias();
                $expr = "(SELECT $c.`{$m[2]}` FROM `{$child['table']}` $c WHERE $c.`{$child['rel']['remote'][0]}` = $a.`{$child['rel']['local'][0]}` LIMIT 1)";
            } else {
                [$expr, $pg] = $this->colExpr($node['table'], $a, $o['col']);
                if (in_array($pg, ['text', 'enum'], true)) {
                    // Supabase sorts text with en_US.UTF-8 (case-insensitive first level);
                    // the columns are utf8mb4_bin for equality, so sort with a linguistic collation.
                    $expr = "$expr COLLATE utf8mb4_unicode_ci";
                }
            }
            // Postgres: ASC => NULLS LAST, DESC => NULLS FIRST (MySQL is the opposite)
            $nullsFirst = $o['nulls'] === null ? $o['desc'] : $o['nulls'] === 'first';
            $parts[] = "($expr IS NULL) ".($nullsFirst ? 'DESC' : 'ASC');
            $parts[] = "$expr ".($o['desc'] ? 'DESC' : 'ASC');
        }

        return [' ORDER BY '.implode(', ', $parts), []];
    }

    // ------------------------------------------------------------------ embeds + projection

    /** @param list<array> $rows raw MySQL rows of $node['table'] */
    public function project(array $node, array $rows): array
    {
        $childData = [];
        foreach ($node['children'] as $alias => $child) {
            $childData[$alias] = $this->fetchChildren($child, $rows);
        }

        $out = [];
        foreach ($rows as $r) {
            $o = [];
            foreach ($node['items'] as $it) {
                if ($it['t'] === 'star') {
                    foreach (Schema::columns($node['table']) as $name => $def) {
                        $o[$name] = Casts::toJson($def['pg'], $r[$name] ?? null);
                    }
                } elseif ($it['t'] === 'col') {
                    $def = Schema::column($node['table'], $it['name']);
                    $v = Casts::toJson($def['pg'], $r[$it['name']] ?? null);
                    $key = $it['alias'] ?? ($it['path'] ? end($it['path'])[1] : $it['name']);
                    foreach ($it['path'] as [$asText, $k]) {
                        $v = is_object($v) ? ($v->$k ?? null) : (is_array($v) ? ($v[(int) $k] ?? null) : null);
                        if ($asText && $v !== null) {
                            $v = is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v) : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        }
                    }
                    if ($it['cast'] === 'text' && $v !== null && ! is_string($v)) {
                        $v = is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) ? (string) $v : json_encode($v));
                    } elseif (in_array($it['cast'], ['int', 'integer', 'bigint'], true) && $v !== null) {
                        $v = (int) $v;
                    } elseif (in_array($it['cast'], ['numeric', 'float', 'double precision'], true) && $v !== null) {
                        $v = Casts::number($v);
                    }
                    $o[$key] = $v;
                } else {
                    $child = $node['children'][$it['alias']];
                    $local = $child['rel']['local'][0];
                    $key = (string) ($r[$local] ?? '');
                    $matches = $r[$local] === null ? [] : ($childData[$it['alias']][$key] ?? []);
                    $o[$it['alias']] = $child['rel']['kind'] === 'one' ? ($matches[0] ?? null) : $matches;
                }
            }
            $out[] = $o;
        }

        return $out;
    }

    /** @return array<string,list<array>> parent link value => projected child rows */
    private function fetchChildren(array $child, array $parentRows): array
    {
        $local = $child['rel']['local'][0];
        $remote = $child['rel']['remote'][0];
        $keys = array_values(array_unique(array_filter(array_map(fn ($r) => $r[$local] ?? null, $parentRows), fn ($v) => $v !== null)));
        if ($keys === []) {
            return [];
        }
        $c = $this->alias();
        [$where, $b] = $this->where($child, $c);
        [$orderSql] = $this->orderSql($child, $c);
        $in = implode(',', array_fill(0, count($keys), '?'));
        $rows = array_map(fn ($r) => (array) $r, DB::select(
            "SELECT $c.* FROM `{$child['table']}` $c WHERE $c.`$remote` IN ($in) AND $where$orderSql",
            array_merge(array_map('strval', $keys), $b)
        ));

        $grouped = [];
        $projected = $this->project($child, $rows);
        foreach ($rows as $i => $r) {
            $grouped[(string) $r[$remote]][] = $projected[$i];
        }
        if ($child['limit'] !== null || $child['offset'] !== null) {
            foreach ($grouped as $k => $list) {
                $grouped[$k] = array_slice($list, (int) $child['offset'], $child['limit']);
            }
        }

        return $grouped;
    }
}
