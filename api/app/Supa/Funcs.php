<?php

namespace App\Supa;

use Illuminate\Support\Facades\DB;

/**
 * Small Postgres helper functions used by triggers and function ports
 * (same logic as the SQL bodies; source: live pg_proc, md5-verified).
 */
class Funcs
{
    public static function raise(string $message, string $code = 'P0001'): never
    {
        throw new PgError($code, $message);
    }

    /** public.staff_display_name(uid) */
    public static function staffDisplayName(?string $uid): string
    {
        if ($uid === null) {
            return 'Staff';
        }
        // display_name is what the Team page / My profile edit (added column); full_name is the original Postgres column
        $t = DB::table('team_profiles')->where('user_id', $uid)->whereRaw("COALESCE(NULLIF(TRIM(display_name),''), NULLIF(TRIM(full_name),'')) IS NOT NULL")
            ->selectRaw("COALESCE(NULLIF(TRIM(display_name),''), NULLIF(TRIM(full_name),'')) AS n")->value('n');
        if ($t !== null) {
            return trim($t);
        }
        $s = DB::table('staff_profiles')->where('user_id', $uid)
            ->selectRaw("COALESCE(NULLIF(TRIM(full_name),''), NULLIF(TRIM(full_name_en),'')) AS n")
            ->whereRaw("COALESCE(NULLIF(TRIM(full_name),''), NULLIF(TRIM(full_name_en),'')) IS NOT NULL")->value('n');
        if ($s !== null) {
            return $s;
        }
        $email = DB::table('users')->where('id', $uid)->value('email');
        if ($email !== null) {
            return explode('@', $email, 2)[0];
        }

        return 'Staff';
    }

    /** public._order_audit(order_id, field, old, new, reason, source) */
    public static function orderAudit(Ctx $ctx, string $orderId, string $field, ?string $old, ?string $new, ?string $reason, ?string $source): void
    {
        $reason = $reason === null ? null : (trim($reason) === '' ? null : trim($reason));
        Writer::as($ctx, false)->insertRow('order_audit_history', [
            'order_id' => $orderId, 'field' => $field, 'old_value' => $old, 'new_value' => $new, 'reason' => $reason,
            'source' => $source, 'actor_id' => $ctx->uid,
            'actor_name' => $ctx->uid === null ? 'System' : self::staffDisplayName($ctx->uid),
        ]);
    }

    /** public.can_edit_orders(uid) etc. for an arbitrary uid (not just auth.uid()) */
    public static function userHasAnyRole(?string $uid, array $roles): bool
    {
        return $uid !== null && DB::table('user_roles')->where('user_id', $uid)->whereIn('role', $roles)->exists();
    }

    /** public._assert_order_editable(order_id) */
    public static function assertOrderEditable(Ctx $ctx, string $orderId): void
    {
        $o = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first(['locked_by', 'locked_by_name', 'locked_at']);
        if (! $o) {
            self::raise('Order not found');
        }
        $me = $ctx->uid;
        if ($me === null) {
            if (! $ctx->isPrivileged()) {
                self::raise('not authorized');
            }

            return;
        }
        if (! self::userHasAnyRole($me, Policies::EDIT_ROLES)) {
            self::raise('not authorized');
        }
        if ($o->locked_by !== $me) {
            self::raise('This order is currently being handled by '.($o->locked_by_name ?? 'another staff member').'. You can view it, but cannot edit it.');
        }
        if ($o->locked_at === null || self::olderThan($o->locked_at, 300)) {
            self::raise('Your edit lock expired. Start editing again');
        }
    }

    /** true when a DB-format UTC timestamp is at or before now - $seconds */
    public static function olderThan(string $ts, int $seconds): bool
    {
        $t = new \DateTimeImmutable($ts, new \DateTimeZone('UTC'));

        return $t->getTimestamp() + (float) $t->format('0.u') <= microtime(true) - $seconds;
    }

    /** public.next_order_number() — MariaDB SEQUENCE mirrors public.order_number_seq */
    public static function nextOrderNumber(): string
    {
        $n = (int) DB::selectOne('SELECT NEXTVAL(order_number_seq) AS n')->n;

        return $n < 10 ? str_pad((string) $n, 2, '0', STR_PAD_LEFT) : (string) $n;
    }

    /** public.order_transition_allowed(from, to, hold_prev, cancel_source) */
    public static function orderTransitionAllowed(?string $from, ?string $to, ?string $holdPrev = null, ?string $cancelSource = null): bool
    {
        return match ($from) {
            'pending', 'waiting' => in_array($to, ['waiting', 'confirmed', 'hold', 'spam', 'cancelled'], true),
            'confirmed' => in_array($to, ['processing', 'hold', 'cancelled'], true),
            'processing' => in_array($to, ['shipped', 'hold', 'cancelled'], true),
            'shipped' => in_array($to, ['delivered', 'partial_delivered', 'returned'], true),
            'hold' => $holdPrev !== null && ($to === $holdPrev || (in_array($holdPrev, ['pending', 'waiting'], true) && in_array($to, ['confirmed', 'cancelled'], true))),
            'spam' => $to === 'pending',
            'cancelled' => ($cancelSource ?? '') === 'courier' && in_array($to, ['processing', 'returned'], true),
            'abandoned' => in_array($to, ['confirmed', 'cancelled'], true),
            default => false,
        };
    }

    /** public.bd_phone_norm(text) is ported where used. */
    public static function now(): string
    {
        return Casts::nowUtc();
    }
}
