<?php

namespace App\Supa\Rpc;

use App\Supa\Casts;
use App\Supa\Ctx;
use App\Supa\Funcs;
use Illuminate\Support\Facades\DB;

/** Order edit locks, checkout de-dup locks, attribution-recovery lock. */
class Locks extends Base
{
    public static function canForceUnlock(Ctx $ctx, ?string $uid): bool
    {
        // _may_inspect_user(uid): self, privileged role, or a staff caller
        if (! ($uid === $ctx->uid || $ctx->isPrivileged() || self::isStaff($ctx->uid))) {
            return false;
        }

        return Funcs::userHasAnyRole($uid, ['super_admin', 'admin', 'manager']);
    }

    private static function fresh(?string $lockedAt, float $ts): bool
    {
        if ($lockedAt === null) {
            return false;
        }
        $t = new \DateTimeImmutable($lockedAt, new \DateTimeZone('UTC'));

        return ($t->getTimestamp() + (float) $t->format('0.u')) > $ts - 300;
    }

    public static function claimOrderLock(Ctx $ctx, ?string $id, ?bool $force): object
    {
        return self::claimOrderLockReason($ctx, $id, $force, null);
    }

    public static function releaseOrderLock(Ctx $ctx, ?string $id, ?bool $force): object
    {
        return self::releaseOrderLockReason($ctx, $id, $force, null);
    }

    public static function claimOrderLockReason(Ctx $ctx, ?string $id, ?bool $force, ?string $reason): object
    {
        $me = $ctx->uid;
        $r = self::nb($reason);
        if (! self::canEditOrders($me)) {
            self::raise('not authorized');
        }
        if ($force && (! self::canForceUnlock($ctx, $me) || $r === null)) {
            self::raise('Management permission and a reason are required for force unlock');
        }
        $o = self::orderForUpdate($id);
        $tsF = microtime(true);
        $ts = Casts::nowUtc();
        if (! $o) {
            return self::obj(['ok' => false, 'reason' => 'not_found']);
        }
        $mine = $o['locked_by'] === $me && self::fresh($o['locked_at'], $tsF);
        $tsj = fn ($v) => $v === null ? null : Casts::timestamptz($v);
        if ($o['locked_by'] !== null && $o['locked_by'] !== $me && self::fresh($o['locked_at'], $tsF) && ! $force) {
            return self::obj(['ok' => false, 'reason' => 'locked', 'locked_by' => $o['locked_by'], 'locked_by_name' => $o['locked_by_name'],
                'locked_at' => $tsj($o['locked_at']), 'lock_started_at' => $tsj($o['lock_started_at']), 'assigned_to_name' => $o['assigned_to_name']]);
        }
        $nm = Funcs::staffDisplayName($me);
        if ($force) {
            self::audit($ctx, $id, 'lock', $o['locked_by_name'], $nm, $r, 'force_unlock');
        }
        $started = $mine ? ($o['lock_started_at'] ?? $o['locked_at']) : $ts;
        self::updateOrder($ctx, $id, ['locked_by' => $me, 'locked_by_name' => $nm, 'locked_at' => $ts, 'lock_started_at' => $started,
            'assigned_to' => $me, 'assigned_to_name' => $nm]);
        if (! $mine) {
            self::audit($ctx, $id, 'lock', $o['locked_by_name'], $nm, 'Editing started', 'lock');
        }
        if ($o['assigned_to'] !== $me) {
            self::audit($ctx, $id, 'assigned_to', $o['assigned_to_name'], $nm, 'Assigned automatically when editing started', 'edit');
        }

        return self::obj(['ok' => true, 'locked_by' => $me, 'locked_by_name' => $nm, 'locked_at' => $tsj($ts), 'lock_started_at' => $tsj($started), 'assigned_to_name' => $nm]);
    }

    public static function releaseOrderLockReason(Ctx $ctx, ?string $id, ?bool $force, ?string $reason): object
    {
        $me = $ctx->uid;
        $r = self::nb($reason);
        if (! self::canEditOrders($me)) {
            self::raise('not authorized');
        }
        if ($force && (! self::canForceUnlock($ctx, $me) || $r === null)) {
            self::raise('Management permission and a reason are required for force unlock');
        }
        $o = self::orderForUpdate($id);
        if (! $o || $o['locked_by'] === null) {
            return self::obj(['ok' => false]);
        }
        if ($o['locked_by'] !== $me && ! $force) {
            self::raise('Only the current lock holder can release this lock');
        }
        self::updateOrder($ctx, $id, ['locked_by' => null, 'locked_by_name' => null, 'locked_at' => null, 'lock_started_at' => null]);
        self::audit($ctx, $id, 'lock', $o['locked_by_name'], null, $force ? $r : 'Editing finished', $force ? 'force_unlock' : 'lock');

        return self::obj(['ok' => true]);
    }

    public static function orderLockHeartbeat(Ctx $ctx, ?string $id): object
    {
        if (! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        $o = DB::table('orders')->where('id', $id)->lockForUpdate()->first(['locked_by', 'locked_at']);
        $tsF = microtime(true);
        $ts = Casts::nowUtc();
        if (! $o) {
            return self::obj(['ok' => false, 'reason' => 'not_found']);
        }
        if ($o->locked_by !== $ctx->uid) {
            return self::obj(['ok' => false, 'reason' => 'not_holder']);
        }
        if (! self::fresh($o->locked_at, $tsF)) {
            return self::obj(['ok' => false, 'reason' => 'expired']);
        }
        self::updateOrder($ctx, $id, ['locked_at' => $ts]);

        return self::obj(['ok' => true, 'locked_at' => Casts::timestamptz($ts)]);
    }

    /** The Postgres original referenced activity_logs.order_id / .message, which the live table lacks (it always errored); uses entity_type/entity_id/details instead. */
    public static function tryLockOrder(Ctx $ctx, ?string $id): bool
    {
        if (DB::table('activity_logs')->where('entity_type', 'order')->where('entity_id', $id)->where('action', 'attribution_recovery_lock')
            ->where('created_at', '>', gmdate('Y-m-d H:i:s', time() - 300))->exists()) {
            return false;
        }
        self::w($ctx)->insertRow('activity_logs', ['entity_type' => 'order', 'entity_id' => $id, 'action' => 'attribution_recovery_lock', 'details' => json_encode(['message' => 'Locked for recovery'])]);

        return true;
    }

    public static function acquireCheckoutLock(Ctx $ctx, ?string $key, ?int $ttl): bool
    {
        DB::table('checkout_locks')->where('created_at', '<', gmdate('Y-m-d H:i:s', time() - max($ttl ?? 20, 5)))->delete();

        return DB::table('checkout_locks')->insertOrIgnore(['lock_key' => $key, 'created_at' => Casts::nowUtc()]) > 0;
    }

    public static function releaseCheckoutLock(Ctx $ctx, ?string $key): void
    {
        DB::table('checkout_locks')->where('lock_key', $key)->delete();
    }
}
