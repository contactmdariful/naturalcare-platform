<?php

namespace App\Supa\Rpc;

use App\Supa\Ctx;
use App\Supa\Funcs;
use App\Supa\Policies;
use Illuminate\Support\Facades\DB;

/** Role / permission helpers (callable by signed-in staff) and the Write Guard switch. */
class Access extends Base
{
    public static function _mayInspectUser(Ctx $ctx, ?string $uid): bool
    {
        return ($uid !== null && $uid === $ctx->uid) || $ctx->isPrivileged() || self::isStaff($ctx->uid);
    }

    private static function roles(Ctx $ctx, ?string $uid, array $roles): bool
    {
        return self::_mayInspectUser($ctx, $uid) && Funcs::userHasAnyRole($uid, $roles);
    }

    public static function isStaffFn(Ctx $ctx, ?string $uid): bool
    {
        return self::roles($ctx, $uid, Policies::STAFF_ROLES);
    }

    public static function isAdminFn(Ctx $ctx, ?string $uid): bool
    {
        return self::roles($ctx, $uid, Policies::ADMIN_ROLES);
    }

    public static function hasRoleFn(Ctx $ctx, ?string $uid, ?string $role): bool
    {
        return $role !== null && self::roles($ctx, $uid, [$role]);
    }

    public static function canEditOrdersFn(Ctx $ctx, ?string $uid): bool
    {
        return self::roles($ctx, $uid, Policies::EDIT_ROLES);
    }

    public static function canManageVideoFunnels(Ctx $ctx, ?string $uid): bool
    {
        if ($uid === null || $uid !== $ctx->uid) {
            return false;
        }

        return Policies::for($ctx)->canManageVideoFunnels();
    }

    public static function hasPermission(Ctx $ctx, ?string $uid, ?string $permission): bool
    {
        if (! self::_mayInspectUser($ctx, $uid)) {
            return false;
        }

        // The Postgres original joined on permissions.id / permissions.name, which do not exist in the live schema (it always errored).
        // Implemented against the real columns with the admin UI's semantics: a user 'revoke' wins, then a user 'grant', then the roles' permissions.
        $override = DB::table('user_permissions')->where('user_id', $uid)->where('permission_key', $permission)->value('override_type');
        if ($override === 'revoke') {
            return false;
        }
        if ($override === 'grant') {
            return true;
        }

        return DB::table('user_roles as ur')->join('role_permissions as rp', 'ur.role', '=', 'rp.role')->where('ur.user_id', $uid)->where('rp.permission_key', $permission)->exists();
    }

    public static function _writeGuardEnabled(Ctx $ctx): bool
    {
        return (bool) (DB::table('write_guard_config')->where('id', 1)->value('enabled') ?? false);
    }

    public static function setWriteGuard(Ctx $ctx, ?bool $enabled, ?string $reason): object
    {
        if ($ctx->uid === null || ! self::hasRole($ctx->uid, 'super_admin')) {
            self::raise('Only a Super Admin can change the Write Guard');
        }
        if (mb_strlen(self::bt($reason)) < 3) {
            self::raise('A reason is required');
        }
        $cur = DB::table('write_guard_config')->where('id', 1)->lockForUpdate()->value('enabled');
        $cur = $cur === null ? null : (bool) $cur;
        if ($cur === $enabled) {
            return self::obj(['changed' => false, 'enabled' => $cur]);
        }
        self::w($ctx)->updateWhere('write_guard_config', ['id' => 1], ['enabled' => $enabled ? 1 : 0, 'updated_at' => self::now(), 'updated_by' => $ctx->uid]);
        self::w($ctx)->insertRow('write_guard_history', ['enabled' => $enabled ? 1 : 0, 'reason' => self::bt($reason), 'actor_id' => $ctx->uid]);

        return self::obj(['changed' => true, 'enabled' => $enabled]);
    }
}
