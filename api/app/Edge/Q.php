<?php

namespace App\Edge;

use App\Supa\Ctx;
use App\Supa\Http\RestController;
use Illuminate\Http\Request;

class Q
{
    private string $method = 'GET';
    /** @var list<array{0:string,1:string}> */
    private array $pairs = [];
    private ?string $selectCols = null;
    private mixed $body = null;
    private array $prefer = [];
    private array $orders = [];
    private bool $head = false;
    private ?string $mode = null;       // single | maybe
    private bool $wantRepr = false;
    private ?array $onConflict = null;
    private ?int $limitV = null;
    private ?int $offsetV = null;

    public function __construct(private Sb $sb, private string $table) {}

    // ---- verbs -------------------------------------------------------
    public function select(string $cols = '*', array $opts = []): self
    {
        $this->selectCols = $cols === '' ? '*' : $cols;
        if ($this->method !== 'GET') {
            $this->wantRepr = true;
        }
        if (isset($opts['count'])) {
            $this->prefer['count'] = $opts['count'];
        }
        if (! empty($opts['head'])) {
            $this->head = true;
            $this->method = 'HEAD';
        }

        return $this;
    }

    public function insert(array $rows, array $opts = []): self
    {
        $this->method = 'POST';
        $this->body = $rows;
        if (isset($opts['count'])) {
            $this->prefer['count'] = $opts['count'];
        }

        return $this;
    }

    public function upsert(array $rows, array $opts = []): self
    {
        $this->method = 'POST';
        $this->body = $rows;
        $this->prefer['resolution'] = ! empty($opts['ignoreDuplicates']) ? 'ignore-duplicates' : 'merge-duplicates';
        if (! empty($opts['onConflict'])) {
            $this->pairs[] = ['on_conflict', (string) $opts['onConflict']];
        }
        if (isset($opts['count'])) {
            $this->prefer['count'] = $opts['count'];
        }

        return $this;
    }

    public function update(array $values, array $opts = []): self
    {
        $this->method = 'PATCH';
        $this->body = $values;
        if (isset($opts['count'])) {
            $this->prefer['count'] = $opts['count'];
        }

        return $this;
    }

    public function delete(array $opts = []): self
    {
        $this->method = 'DELETE';
        if (isset($opts['count'])) {
            $this->prefer['count'] = $opts['count'];
        }

        return $this;
    }

    // ---- filters -----------------------------------------------------
    private static function v(mixed $v): string
    {
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_float($v) && floor($v) === $v && abs($v) < 1e15) {
            return (string) (int) $v;
        }

        return (string) $v;
    }

    private function f(string $col, string $op, string $val): self
    {
        $this->pairs[] = [$col, $op.'.'.$val];

        return $this;
    }

    public function eq(string $c, mixed $v): self { return $this->f($c, 'eq', self::v($v)); }
    public function neq(string $c, mixed $v): self { return $this->f($c, 'neq', self::v($v)); }
    public function gt(string $c, mixed $v): self { return $this->f($c, 'gt', self::v($v)); }
    public function gte(string $c, mixed $v): self { return $this->f($c, 'gte', self::v($v)); }
    public function lt(string $c, mixed $v): self { return $this->f($c, 'lt', self::v($v)); }
    public function lte(string $c, mixed $v): self { return $this->f($c, 'lte', self::v($v)); }
    public function like(string $c, string $p): self { return $this->f($c, 'like', $p); }
    public function ilike(string $c, string $p): self { return $this->f($c, 'ilike', $p); }
    public function is(string $c, mixed $v): self { return $this->f($c, 'is', self::v($v)); }

    public function in(string $c, array $vals): self
    {
        $clean = array_map(function ($s) {
            $s = self::v($s);

            return preg_match('/[,()]/', $s) ? '"'.$s.'"' : $s;
        }, array_values(array_unique($vals, SORT_REGULAR)));

        return $this->f($c, 'in', '('.implode(',', $clean).')');
    }

    public function contains(string $c, mixed $v): self
    {
        if (is_array($v) && array_is_list($v) && $v !== []) {
            return $this->f($c, 'cs', '{'.implode(',', array_map([self::class, 'v'], $v)).'}');
        }

        return $this->f($c, 'cs', json_encode($v === [] ? new \stdClass : $v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function not(string $c, string $op, mixed $v): self
    {
        $val = is_array($v) ? '('.implode(',', array_map([self::class, 'v'], $v)).')' : self::v($v);

        return $this->f($c, 'not.'.$op, $val);
    }

    public function or(string $expr): self
    {
        $this->pairs[] = ['or', '('.$expr.')'];

        return $this;
    }

    public function filter(string $c, string $op, mixed $v): self
    {
        return $this->f($c, $op, is_array($v) ? '('.implode(',', array_map([self::class, 'v'], $v)).')' : self::v($v));
    }

    public function match(array $q): self
    {
        foreach ($q as $k => $v) {
            $this->eq($k, $v);
        }

        return $this;
    }

    public function order(string $col, array $opts = []): self
    {
        $asc = $opts['ascending'] ?? true;
        $s = $col.'.'.($asc ? 'asc' : 'desc');
        if (array_key_exists('nullsFirst', $opts)) {
            $s .= $opts['nullsFirst'] ? '.nullsfirst' : '.nullslast';
        }
        $this->orders[] = $s;

        return $this;
    }

    public function limit(int $n): self
    {
        $this->limitV = $n;

        return $this;
    }

    public function range(int $from, int $to): self
    {
        $this->offsetV = $from;
        $this->limitV = $to - $from + 1;

        return $this;
    }

    // ---- terminals ---------------------------------------------------
    public function single(): Res
    {
        $this->mode = 'single';

        return $this->get();
    }

    public function maybeSingle(): Res
    {
        $this->mode = 'maybe';

        return $this->get();
    }

    public function get(): Res
    {
        $pairs = $this->pairs;
        if ($this->selectCols !== null || $this->method === 'GET' || $this->method === 'HEAD') {
            $pairs[] = ['select', $this->selectCols ?? '*'];
        }
        if ($this->orders) {
            $pairs[] = ['order', implode(',', $this->orders)];
        }
        if ($this->limitV !== null) {
            $pairs[] = ['limit', (string) $this->limitV];
        }
        if ($this->offsetV !== null) {
            $pairs[] = ['offset', (string) $this->offsetV];
        }
        $headers = ['HTTP_ACCEPT' => 'application/json'];
        $prefer = $this->prefer;
        if ($this->method !== 'GET' && $this->method !== 'HEAD') {
            $prefer['return'] = $this->wantRepr ? 'representation' : 'minimal';
        }
        $body = null;
        if ($this->body !== null) {
            $rows = $this->body;
            if (is_array($rows) && array_is_list($rows) && $rows !== []) {
                $cols = [];
                foreach ($rows as $r) {
                    foreach (array_keys((array) $r) as $k) {
                        $cols[$k] = true;
                    }
                }
                $differs = false;
                foreach ($rows as $r) {
                    if (count((array) $r) !== count($cols)) {
                        $differs = true;
                    }
                }
                if ($differs) {
                    $pairs[] = ['columns', implode(',', array_map(fn ($c) => '"'.$c.'"', array_keys($cols)))];
                }
            }
            $body = json_encode($rows === [] ? new \stdClass : $rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($this->mode === 'single') {
            $headers['HTTP_ACCEPT'] = 'application/vnd.pgrst.object+json';
        }
        if ($prefer) {
            $headers['HTTP_PREFER'] = implode(',', array_map(fn ($k, $v) => $k.'='.$v, array_keys($prefer), $prefer));
        }
        $qs = implode('&', array_map(fn ($p) => rawurlencode($p[0]).'='.rawurlencode($p[1]), $pairs));
        $req = Request::create('/rest/v1/'.$this->table.($qs !== '' ? '?'.$qs : ''), $this->method, [], [], [], $headers + ['CONTENT_TYPE' => 'application/json'], $body);
        $resp = Ctx::as($this->sb->ctx, fn () => app(RestController::class)->table($req, $this->table));
        $res = Res::from($resp);
        if ($this->mode === 'maybe' && $res->error === null) {
            $d = $res->data;
            if (is_array($d) && array_is_list($d)) {
                if (count($d) > 1) {
                    $res->data = null;
                    $res->error = ['message' => 'JSON object requested, multiple (or no) rows returned', 'code' => 'PGRST116', 'details' => 'The result contains '.count($d).' rows', 'hint' => null];
                } else {
                    $res->data = $d[0] ?? null;
                }
            }
        }

        return $res;
    }
}
