<?php

namespace App\Supa\Http;

use App\Supa\Ctx;
use App\Supa\PgError;
use App\Supa\Query\Reader;
use App\Supa\Rpc\Rpc;
use App\Supa\Schema;
use App\Supa\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** PostgREST-compatible /rest/v1 endpoint over MySQL. */
class RestController
{
    public function table(Request $request, string $table)
    {
        try {
            $ctx = Ctx::current();

            return match ($request->method()) {
                'GET', 'HEAD' => DB::transaction(fn () => $this->read($request, $ctx, $table)),
                'POST' => DB::transaction(fn () => $this->insert($request, $ctx, $table)),
                'PATCH' => DB::transaction(fn () => $this->update($request, $ctx, $table)),
                'DELETE' => DB::transaction(fn () => $this->delete($request, $ctx, $table)),
                default => throw new PgError('PGRST117', 'Unsupported HTTP method: '.$request->method(), status: 405),
            };
        } catch (\Throwable $e) {
            return Respond::error($e);
        }
    }

    public function rpc(Request $request, string $fn)
    {
        try {
            $ctx = Ctx::current();
            $args = $request->isMethod('GET') || $request->isMethod('HEAD')
                ? $this->getArgs($request)
                : (array) (json_decode($request->getContent() ?: '{}', false) ?? []);
            $result = DB::transaction(fn () => Rpc::call($fn, $args, $ctx));
            if ($request->isMethod('HEAD')) {
                return Respond::json(null, 200);
            }
            if (Respond::wantsObject($request) && is_array($result) && array_is_list($result)) {
                if (count($result) !== 1) {
                    throw new PgError('PGRST116', 'JSON object requested, multiple (or no) rows returned',
                        'The result contains '.count($result).' rows', status: 406);
                }
                $result = $result[0];
            }

            return Respond::json($result);
        } catch (\Throwable $e) {
            return Respond::error($e);
        }
    }

    private function getArgs(Request $request): array
    {
        $out = [];
        foreach (Respond::pairs($request) as [$k, $v]) {
            $out[$k] = $v;
        }

        return $out;
    }

    // ------------------------------------------------------------------

    private function read(Request $r, Ctx $ctx, string $table)
    {
        if ($table === 'tracking_config_public') {
            // The only view in the public schema: `SELECT get_public_tracking_config() AS config` (security_invoker).
            // The browser reads it for the Meta / TikTok / Google pixel settings.
            $cfg = json_decode(json_encode(Rpc::call('get_public_tracking_config', [], $ctx)), true);

            return $this->rowsResponse($r, [['config' => $cfg]], 1, 0, $r->isMethod('HEAD'), 200);
        }
        $reader = new Reader($ctx);
        $plan = $reader->plan($table, Respond::pairs($r));
        $prefer = Respond::prefer($r);
        $wantCount = isset($prefer['count']);
        $head = $r->isMethod('HEAD');
        $res = $reader->run($plan, $wantCount, ! $head);

        return $this->rowsResponse($r, $res['rows'], $res['count'], $plan['offset'] ?? 0, $head, 200);
    }

    private function insert(Request $r, Ctx $ctx, string $table)
    {
        Reader::assertTable($table);
        $pairs = Respond::pairs($r);
        $prefer = Respond::prefer($r);
        $q = $this->qmap($pairs);

        $body = json_decode($r->getContent() ?: 'null', false);
        if ($body === null || ! (is_array($body) || is_object($body))) {
            throw new PgError('PGRST102', 'Empty or invalid json');
        }
        $rowsIn = is_array($body) ? $body : [$body];
        $columns = isset($q['columns']) ? array_map(fn ($c) => trim($c, ' "'), explode(',', $q['columns'])) : null;
        $missingDefault = ($prefer['missing'] ?? '') === 'default';

        $rows = [];
        foreach ($rowsIn as $row) {
            $rows[] = Writer::fromJsonRow($table, $row, $columns);
        }
        $explicitNull = ($columns !== null && ! $missingDefault) ? $columns : [];
        $resolution = match ($prefer['resolution'] ?? null) {
            'merge-duplicates' => 'merge',
            'ignore-duplicates' => 'ignore',
            default => null,
        };
        $onConflict = isset($q['on_conflict']) ? array_map('trim', explode(',', $q['on_conflict'])) : null;
        foreach ($onConflict ?? [] as $c) {
            if (! Schema::column($table, $c)) {
                throw new PgError('42703', "column \"$c\" does not exist");
            }
        }

        $pks = Writer::as($ctx)->insert($table, $rows, $explicitNull, $resolution, $onConflict);

        return $this->writeResponse($r, $ctx, $table, $pairs, $prefer, $pks, 201);
    }

    private function update(Request $r, Ctx $ctx, string $table)
    {
        $reader = new Reader($ctx);
        $pairs = Respond::pairs($r);
        $plan = $reader->plan($table, array_values(array_filter($pairs, fn ($p) => $p[0] !== 'select')));
        $body = json_decode($r->getContent() ?: 'null', false);
        if (! is_object($body)) {
            throw new PgError('PGRST102', 'Empty or invalid json');
        }
        $changes = Writer::fromJsonRow($table, $body);
        $pks = $changes === [] ? [] : Writer::as($ctx)->update($table, $plan, $changes);

        return $this->writeResponse($r, $ctx, $table, $pairs, Respond::prefer($r), $pks, 200);
    }

    private function delete(Request $r, Ctx $ctx, string $table)
    {
        $reader = new Reader($ctx);
        $pairs = Respond::pairs($r);
        $plan = $reader->plan($table, array_values(array_filter($pairs, fn ($p) => $p[0] !== 'select')));
        $deleted = Writer::as($ctx)->delete($table, $plan);
        $prefer = Respond::prefer($r);
        if (($prefer['return'] ?? 'minimal') !== 'representation') {
            return $this->minimal($prefer, count($deleted));
        }
        $sel = $reader->plan($table, array_values(array_filter($pairs, fn ($p) => $p[0] === 'select')));
        $rows = $reader->project(['children' => []] + $sel, $deleted);

        return $this->rowsResponse($r, $rows, isset($prefer['count']) ? count($deleted) : null, 0, false, 200);
    }

    private function writeResponse(Request $r, Ctx $ctx, string $table, array $pairs, array $prefer, array $pks, int $status)
    {
        if (($prefer['return'] ?? 'minimal') !== 'representation') {
            return $this->minimal($prefer, count($pks), $status);
        }
        $reader = new Reader($ctx);
        $select = array_values(array_filter($pairs, fn ($p) => $p[0] === 'select'));
        $plan = $reader->plan($table, $select);
        $res = $reader->run($plan, false, true, $pks);
        if (count($res['rows']) < count($pks)) {
            throw new PgError('42501', "new row violates row-level security policy for table \"$table\"", status: 403);
        }

        return $this->rowsResponse($r, $res['rows'], isset($prefer['count']) ? count($pks) : null, 0, false, $status);
    }

    private function minimal(array $prefer, int $n, int $status = 204)
    {
        $headers = ['Content-Range' => $n > 0 ? '0-'.($n - 1).'/'.(isset($prefer['count']) ? $n : '*') : '*/'.(isset($prefer['count']) ? $n : '*')];

        return Respond::json(null, $status === 201 ? 201 : 204, $headers);
    }

    private function rowsResponse(Request $r, array $rows, ?int $count, ?int $offset, bool $head, int $status)
    {
        $n = count($rows);
        $offset = (int) $offset;
        $total = $count === null ? '*' : (string) $count;
        $range = $n > 0 ? $offset.'-'.($offset + $n - 1).'/'.$total : '*/'.$total;
        $headers = ['Content-Range' => $range];

        if (Respond::wantsObject($r)) {
            if ($n !== 1) {
                throw new PgError('PGRST116', 'JSON object requested, multiple (or no) rows returned',
                    "The result contains $n rows", status: 406);
            }

            return Respond::json($head ? null : $rows[0], $status, $headers);
        }

        return Respond::json($head ? null : $rows, $status, $headers);
    }

    private function qmap(array $pairs): array
    {
        $m = [];
        foreach ($pairs as [$k, $v]) {
            $m[$k] = $v;
        }

        return $m;
    }
}
