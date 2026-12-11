<?php

namespace App\Supa\Http;

use App\Edge\Sb;
use App\Supa\Ctx;
use App\Supa\Schema;
use Illuminate\Http\Request;

/**
 * Replacement for Supabase Realtime `postgres_changes` (WebSockets cannot run on cPanel shared hosting).
 * The browser-side PollingSocket (frontend patch) calls this every few seconds with its subscriptions and the
 * server time it last saw; changes are detected from created_at / updated_at and read through the normal
 * REST reader under the caller's identity, so RLS decides what each user may see (like Realtime does).
 * DELETE events are not delivered (Realtime does not deliver them for RLS-protected tables either).
 */
class RealtimeController
{
    /** Tables the admin UI subscribes to. */
    public const TABLES = ['orders', 'abandoned_checkouts', 'order_notes', 'order_audit_history', 'incomplete_checkout_audit', 'meta_status_events',
        'pathao_shipments', 'tracking_event_logs', 'visitor_events', 'call_click_events', 'whatsapp_click_events'];

    private const OVERLAP_S = 3;

    private const MAX_BACK_S = 600;

    private const MAX_SUBS = 40;

    private const MAX_ROWS = 200;

    private static function ts(float $t): string
    {
        return gmdate('Y-m-d\TH:i:s', (int) floor($t)).'.'.str_pad((string) (int) round(($t - floor($t)) * 1e6 % 1000000), 6, '0', STR_PAD_LEFT).'+00:00';
    }

    public function poll(Request $r)
    {
        $body = $r->json()->all();
        $now = microtime(true);
        $subs = is_array($body['subs'] ?? null) ? array_slice($body['subs'], 0, self::MAX_SUBS) : [];
        $db = new Sb(Ctx::current());
        $events = [];
        foreach ($subs as $s) {
            $table = $s['table'] ?? null;
            if (! is_string($table) || ! in_array($table, self::TABLES, true) || ! Schema::exposed($table)) {
                continue;
            }
            // each subscription carries the server time it was last served at; a new one (null) only gets a starting point
            $since = isset($s['since']) && is_string($s['since']) ? strtotime($s['since']) : false;
            if ($since === false) {
                continue;
            }
            $window = max($since - self::OVERLAP_S, $now - self::MAX_BACK_S);
            $from = self::ts($window);
            $cols = array_keys(Schema::columns($table));
            $hasUpd = in_array('updated_at', $cols, true);
            $want = strtoupper((string) ($s['event'] ?? '*'));
            if (! in_array($want, ['*', 'INSERT', 'UPDATE'], true)) {
                continue;
            }
            $q = $db->from($table)->select('*');
            $q = $hasUpd ? $q->or("created_at.gte.{$from},updated_at.gte.{$from}") : $q->gte('created_at', $from);
            if (! empty($s['filter']) && is_string($s['filter']) && preg_match('/^([a-z_][a-z0-9_]*)=(eq|neq)\.(.*)$/i', $s['filter'], $m) && in_array($m[1], $cols, true)) {
                $q = $m[2] === 'eq' ? $q->eq($m[1], $m[3]) : $q->neq($m[1], $m[3]);
            }
            $res = $q->order('created_at', ['ascending' => true])->limit(self::MAX_ROWS)->get();
            foreach ($res->data ?? [] as $row) {
                $created = isset($row['created_at']) ? strtotime($row['created_at']) : 0;
                $updated = $hasUpd && isset($row['updated_at']) ? strtotime($row['updated_at']) : 0;
                $isInsert = $created >= $window;
                // an UPDATE is a row whose updated_at moved past its creation (default timestamps are equal on insert)
                $isUpdate = $hasUpd && $updated >= $window && ($updated - $created) > 0.002;
                foreach (['INSERT' => $isInsert, 'UPDATE' => $isUpdate] as $type => $hit) {
                    if ($hit && ($want === '*' || $want === $type)) {
                        $events[] = ['sub' => $s['id'] ?? null, 'type' => $type, 'schema' => 'public', 'table' => $table, 'record' => $row, 'old_record' => ['id' => $row['id'] ?? null],
                            'commit_timestamp' => $row[$type === 'UPDATE' ? 'updated_at' : 'created_at'] ?? null];
                    }
                }
            }
        }

        return Respond::json(['now' => self::ts($now), 'events' => $events]);
    }
}
