<?php

namespace App\Supa\Query;

use App\Supa\PgError;

/**
 * Parsers for PostgREST's URL grammar:
 *   select=*,alias:col,col::text,rel(*),alias:rel!fk!inner(a,b)
 *   col=not.in.(a,b)   or=(a.eq.1,and(b.gt.2,c.is.null))   order=a.desc.nullslast,b
 */
class Parse
{
    /** Split on top-level commas, respecting (), {} and "quotes". */
    public static function splitTop(string $s): array
    {
        $out = [];
        $depth = 0;
        $q = false;
        $cur = '';
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($q) {
                if ($c === '\\' && $i + 1 < $n) {
                    $cur .= $c.$s[++$i];

                    continue;
                }
                if ($c === '"') {
                    $q = false;
                }
                $cur .= $c;

                continue;
            }
            if ($c === '"') {
                $q = true;
            } elseif ($c === '(' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === '}') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $out[] = $cur;
                $cur = '';

                continue;
            }
            $cur .= $c;
        }
        if ($cur !== '' || $out !== []) {
            $out[] = $cur;
        }

        return array_values(array_filter(array_map('trim', $out), fn ($x) => $x !== ''));
    }

    /**
     * @return list<array> items: ['t'=>'star'] | ['t'=>'col','name','alias','cast','path'] |
     *                     ['t'=>'embed','name','alias','hint','inner','items']
     */
    public static function select(string $s): array
    {
        $items = [];
        foreach (self::splitTop($s === '' ? '*' : $s) as $raw) {
            $alias = null;
            // alias:  (but not "::" casts)
            if (preg_match('/^([A-Za-z0-9_]+):(?!:)(.+)$/s', $raw, $m)) {
                $alias = $m[1];
                $raw = $m[2];
            }
            if ($raw === '*') {
                $items[] = ['t' => 'star'];

                continue;
            }
            if (str_starts_with($raw, '...')) {
                throw new PgError('PGRST100', 'spread embeds are not supported by this backend: '.$raw);
            }
            $p = strpos($raw, '(');
            if ($p !== false && str_ends_with($raw, ')')) {
                $head = substr($raw, 0, $p);
                $inner = substr($raw, $p + 1, -1);
                $parts = explode('!', $head);
                $name = array_shift($parts);
                $hint = null;
                $join = null;
                foreach ($parts as $part) {
                    if ($part === 'inner' || $part === 'left') {
                        $join = $part;
                    } else {
                        $hint = $part;
                    }
                }
                $items[] = ['t' => 'embed', 'name' => $name, 'alias' => $alias ?? $name, 'hint' => $hint,
                    'inner' => $join === 'inner', 'items' => self::select($inner)];

                continue;
            }
            $cast = null;
            if (preg_match('/^(.+?)::([a-z_ ]+)$/i', $raw, $m)) {
                $raw = $m[1];
                $cast = strtolower($m[2]);
            }
            $path = [];
            if (str_contains($raw, '->')) {
                $segs = preg_split('/(->>|->)/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE);
                $raw = array_shift($segs);
                for ($i = 0; $i < count($segs); $i += 2) {
                    $path[] = [$segs[$i] === '->>', trim($segs[$i + 1], "'")];
                }
            }
            if (! preg_match('/^[A-Za-z0-9_]+$/', $raw)) {
                throw new PgError('PGRST100', "failed to parse select parameter ($raw)");
            }
            $items[] = ['t' => 'col', 'name' => $raw, 'alias' => $alias, 'cast' => $cast, 'path' => $path];
        }

        return $items;
    }

    /** "not.in.(1,2)" -> ['neg'=>true,'op'=>'in','mod'=>null,'val'=>'(1,2)'] */
    public static function opValue(string $v): array
    {
        $neg = false;
        if (str_starts_with($v, 'not.')) {
            $neg = true;
            $v = substr($v, 4);
        }
        if (! preg_match('/^([a-z]+)(?:\((any|all)\))?\.(.*)$/s', $v, $m)) {
            throw new PgError('PGRST100', "failed to parse filter ($v)");
        }

        return ['neg' => $neg, 'op' => $m[1], 'mod' => $m[2] ?: null, 'val' => $m[3]];
    }

    /**
     * Logic tree from or=(...) / and=(...) values.
     *
     * @return array ['logic'=>'or'|'and','neg'=>bool,'items'=>list<cond|tree>]
     *               cond: ['col'=>..,'neg','op','mod','val']
     */
    public static function logic(string $logic, string $value, bool $neg = false): array
    {
        $value = trim($value);
        if (! str_starts_with($value, '(') || ! str_ends_with($value, ')')) {
            throw new PgError('PGRST100', "failed to parse logic tree ($value)");
        }
        $items = [];
        foreach (self::splitTop(substr($value, 1, -1)) as $part) {
            if (preg_match('/^(not\.)?(and|or)(\(.*\))$/s', $part, $m)) {
                $items[] = self::logic($m[2], $m[3], $m[1] !== '');

                continue;
            }
            // col.[not.]op.value  — the column itself may contain "->" json paths
            if (! preg_match('/^([A-Za-z0-9_]+(?:->>?[A-Za-z0-9_\']+)*)\.(.*)$/s', $part, $m)) {
                throw new PgError('PGRST100', "failed to parse logic tree ($part)");
            }
            $items[] = ['col' => $m[1]] + self::opValue($m[2]);
        }

        return ['logic' => $logic, 'neg' => $neg, 'items' => $items];
    }

    /** order=a.desc.nullslast,b -> [['col'=>'a','desc'=>true,'nulls'=>'last'], ...] */
    public static function order(string $s): array
    {
        $out = [];
        foreach (self::splitTop($s) as $part) {
            $segs = explode('.', $part);
            $col = array_shift($segs);
            $desc = false;
            $nulls = null;
            foreach ($segs as $seg) {
                match ($seg) {
                    'asc' => $desc = false,
                    'desc' => $desc = true,
                    'nullsfirst' => $nulls = 'first',
                    'nullslast' => $nulls = 'last',
                    default => throw new PgError('PGRST100', "failed to parse order ($part)"),
                };
            }
            $out[] = ['col' => $col, 'desc' => $desc, 'nulls' => $nulls];
        }

        return $out;
    }

    /** PostgREST list literal "(a,b,\"c,d\")" or "{a,b}" -> ['a','b','c,d'] */
    public static function list(string $v): array
    {
        $v = trim($v);
        if ((str_starts_with($v, '(') && str_ends_with($v, ')')) || (str_starts_with($v, '{') && str_ends_with($v, '}'))) {
            $v = substr($v, 1, -1);
        }
        if (trim($v) === '') {
            return [];
        }

        return array_map([self::class, 'unquote'], self::splitTop($v));
    }

    public static function unquote(string $v): string
    {
        $v = trim($v);
        if (strlen($v) >= 2 && $v[0] === '"' && substr($v, -1) === '"') {
            return stripcslashes(substr($v, 1, -1));
        }

        return $v;
    }
}
