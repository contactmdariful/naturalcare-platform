<?php

namespace App\Supa;

use Illuminate\Support\Facades\DB;

/**
 * Port of Supabase's table GRANTs + the 166 RLS policies on the public schema
 * (pg_policies, captured from the live project on 2026-12-11).
 *
 * Semantics kept from Postgres:
 *  - service_role bypasses RLS and grants entirely;
 *  - no table GRANT for the role  -> 42501 "permission denied for table X" (403);
 *  - RLS on, no matching policy   -> rows silently filtered (SELECT/UPDATE/DELETE),
 *                                    or 42501 "new row violates row-level security
 *                                    policy" on INSERT/UPDATE WITH CHECK;
 *  - permissive policies are OR-ed; an ALL/UPDATE policy without WITH CHECK
 *    uses its USING expression as the check.
 *
 * Predicates are MySQL SQL over the row alias passed in; the per-user helper
 * functions (is_staff, can_edit_orders, is_admin, has_role,
 * can_manage_video_funnels) are evaluated once per request and inlined as
 * constants, exactly as their SQL definitions do for auth.uid().
 */
class Policies
{
    public const STAFF_ROLES = ['super_admin', 'admin', 'manager', 'staff', 'support', 'technical'];

    public const EDIT_ROLES = ['super_admin', 'admin', 'manager', 'staff', 'support'];

    public const ADMIN_ROLES = ['super_admin', 'admin'];

    /** role:CMD => tables that role has NO grant for */
    private const NO_GRANT = [
        'anon:SELECT' => ['pathao_webhook_logs', 'video_funnels', 'activity_logs', 'visitor_attributions', 'courier_logs', 'video_funnel_comments', 'user_permissions', 'pathao_settings', 'pathao_stores', 'otp_verifications', 'role_permissions', 'courier_provider_settings', 'video_funnel_reactions', 'order_access_tokens', 'payments', 'pathao_tokens', 'order_lookup_attempts', 'user_roles', 'sms_logs', 'permissions', 'webhook_logs', 'order_deletion_log', 'courier_settings', 'write_guard_config', 'write_guard_history'],
        'anon:INSERT' => ['@anon:SELECT', 'inventory_adjustments', 'customer_audit_history'],
        'anon:UPDATE' => ['@anon:SELECT', 'order_notes', 'inventory_adjustments', 'customer_audit_history'],
        'anon:DELETE' => ['@anon:SELECT', 'order_notes', 'order_items', 'orders', 'inventory_adjustments', 'customer_audit_history'],
        'authenticated:SELECT' => ['otp_verifications', 'video_funnel_reactions'],
        'authenticated:INSERT' => ['otp_verifications', 'video_funnel_reactions', 'order_access_tokens', 'order_lookup_attempts', 'order_deletion_log', 'inventory_adjustments', 'customer_audit_history', 'write_guard_config', 'write_guard_history'],
        'authenticated:UPDATE' => ['order_notes', 'activity_logs', 'otp_verifications', 'video_funnel_reactions', 'order_access_tokens', 'order_lookup_attempts', 'order_deletion_log', 'inventory_adjustments', 'customer_audit_history', 'write_guard_config', 'write_guard_history'],
        'authenticated:DELETE' => ['order_notes', 'activity_logs', 'order_items', 'otp_verifications', 'video_funnel_reactions', 'orders', 'order_access_tokens', 'payments', 'order_lookup_attempts', 'order_deletion_log', 'inventory_adjustments', 'customer_audit_history', 'write_guard_config', 'write_guard_history'],
    ];

    private array $userRoles;

    private ?bool $cmvf = null;

    public function __construct(private Ctx $ctx)
    {
        $this->userRoles = $ctx->uid
            ? DB::table('user_roles')->where('user_id', $ctx->uid)->pluck('role')->all()
            : [];
    }

    public static function for(Ctx $ctx): self
    {
        static $cache = [];
        $k = $ctx->role.'|'.$ctx->uid.'|'.spl_object_id($ctx);

        return $cache[$k] ??= new self($ctx);
    }

    // ---- helper functions (same logic as the SQL definitions, for auth.uid()) ----

    public function isStaff(): bool
    {
        return (bool) array_intersect($this->userRoles, self::STAFF_ROLES);
    }

    public function canEditOrders(): bool
    {
        return (bool) array_intersect($this->userRoles, self::EDIT_ROLES);
    }

    public function isAdmin(): bool
    {
        return (bool) array_intersect($this->userRoles, self::ADMIN_ROLES);
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->userRoles, true);
    }

    public function canManageVideoFunnels(): bool
    {
        if ($this->cmvf !== null) {
            return $this->cmvf;
        }
        $uid = $this->ctx->uid;
        if (! $uid) {
            return $this->cmvf = false;
        }
        if ($this->isAdmin()) {
            return $this->cmvf = true;
        }
        $viaRole = DB::table('user_roles as ur')->join('role_permissions as rp', 'rp.role', '=', 'ur.role')
            ->where('ur.user_id', $uid)->whereIn('rp.permission_key', ['manage_funnels', 'all_access'])->exists();
        $grant = DB::table('user_permissions')->where(['user_id' => $uid, 'permission_key' => 'manage_funnels', 'override_type' => 'grant'])->exists();
        $revoke = DB::table('user_permissions')->where(['user_id' => $uid, 'permission_key' => 'manage_funnels', 'override_type' => 'revoke'])->exists();

        return $this->cmvf = ($viaRole || $grant) && ! $revoke;
    }

    // ---- grants ----

    public function assertGrant(string $table, string $cmd): void
    {
        if ($this->ctx->isService()) {
            return;
        }
        if (in_array($table, $this->noGrant($this->ctx->role.':'.$cmd), true)) {
            throw new PgError('42501', "permission denied for table $table", status: 403);
        }
    }

    private function noGrant(string $key): array
    {
        $out = [];
        foreach (self::NO_GRANT[$key] ?? [] as $t) {
            $out = array_merge($out, str_starts_with($t, '@') ? $this->noGrant(substr($t, 1)) : [$t]);
        }

        return $out;
    }

    // ---- RLS ----

    /**
     * SQL predicate (over alias $a) a row must satisfy to be visible/affected
     * for $cmd (SELECT|UPDATE|DELETE). null = no restriction (service_role).
     */
    public function using(string $table, string $cmd, string $a): ?string
    {
        if ($this->ctx->isService()) {
            return null;
        }
        $parts = [];
        foreach ($this->applicable($table, $cmd) as $p) {
            if ($p['using'] !== null) {
                $parts[] = '('.$this->sql($p['using'], $a).')';
            }
        }

        return $parts ? implode(' OR ', $parts) : '0=1';
    }

    /** WITH CHECK predicate for INSERT/UPDATE. */
    public function check(string $table, string $cmd, string $a): ?string
    {
        if ($this->ctx->isService()) {
            return null;
        }
        $parts = [];
        foreach ($this->applicable($table, $cmd) as $p) {
            $expr = $p['check'] ?? ($cmd === 'INSERT' && $p['cmd'] === 'INSERT' ? null : $p['using']);
            if ($expr !== null) {
                $parts[] = '('.$this->sql($expr, $a).')';
            }
        }

        return $parts ? implode(' OR ', $parts) : '0=1';
    }

    private function applicable(string $table, string $cmd): array
    {
        $out = [];
        foreach (self::POLICIES[$table] ?? [] as $p) {
            [$pcmd, $roles, $using, $check] = $p + [3 => null];
            if (($pcmd === $cmd || $pcmd === 'ALL') && in_array($this->ctx->role, $roles, true)) {
                $out[] = ['cmd' => $pcmd, 'using' => $using, 'check' => $check];
            }
        }

        return $out;
    }

    /** Expand macros: STAFF EDIT ADMIN SUPER CMVF UID and the row alias {a}. */
    private function sql(string $expr, string $a): string
    {
        $uid = $this->ctx->uid ? DB::getPdo()->quote($this->ctx->uid) : 'NULL';

        return strtr($expr, [
            '{a}' => $a,
            'STAFF' => $this->isStaff() ? '1=1' : '1=0',
            'EDIT' => $this->canEditOrders() ? '1=1' : '1=0',
            'ADMIN' => $this->isAdmin() ? '1=1' : '1=0',
            'SUPER' => $this->hasRole('super_admin') ? '1=1' : '1=0',
            'CMVF' => $this->canManageVideoFunnels() ? '1=1' : '1=0',
            'UID' => $uid,
        ]);
    }

    private const A = ['anon', 'authenticated'];

    private const U = ['authenticated'];

    private const N = ['anon'];

    private const STAFF_ALL = [['ALL', self::U, 'STAFF', 'STAFF']];

    private const ORDER_EDITORS = [
        ['DELETE', self::U, 'EDIT', null],
        ['INSERT', self::U, null, 'EDIT'],
        ['UPDATE', self::U, 'EDIT', 'EDIT'],
        ['SELECT', self::U, 'STAFF', null],
    ];

    private const LANDING_PRODUCT = "EXISTS (SELECT 1 FROM products p JOIN landing_pages lp ON lp.product_id = p.id WHERE p.id = {a}.product_id AND p.is_active = 1 AND lp.is_active = 1 AND lp.status = 'published')";

    /** table => list of [cmd, roles, using, check] */
    private const POLICIES = [
        'abandoned_checkouts' => self::ORDER_EDITORS,
        'activity_logs' => [['INSERT', self::U, null, 'STAFF'], ['SELECT', self::U, 'STAFF', null]],
        'banners' => [['SELECT', self::A, '{a}.is_active = 1', null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'blocked_entries' => self::STAFF_ALL,
        'branding' => self::STAFF_ALL,
        'brands' => self::STAFF_ALL,
        'call_click_events' => self::STAFF_ALL,
        'capi_dedupe' => [['ALL', self::U, 'ADMIN', 'ADMIN']],
        'categories' => self::STAFF_ALL,
        'checkout_locks' => [['SELECT', self::U, '1=0', null]],
        'colors' => self::STAFF_ALL,
        'coupons' => self::STAFF_ALL,
        'courier_api_logs' => [['SELECT', self::U, 'STAFF', null]],
        'courier_logs' => [['SELECT', self::U, 'STAFF', null], ['DELETE', self::U, 'EDIT', null], ['INSERT', self::U, null, 'EDIT'], ['UPDATE', self::U, 'EDIT', 'EDIT'], ['SELECT', self::U, 'STAFF', null]],
        'courier_provider_settings' => self::STAFF_ALL,
        'courier_settings' => self::STAFF_ALL,
        'courier_webhooks' => self::STAFF_ALL,
        'couriers' => self::STAFF_ALL,
        'customer_audit_history' => [['SELECT', self::U, 'STAFF', null]],
        'customer_devices' => [['SELECT', self::U, 'STAFF', null]],
        'customer_review_placements' => [
            ['SELECT', self::A, 'EXISTS (SELECT 1 FROM customer_reviews r WHERE r.id = {a}.review_id AND r.is_active = 1)', null],
            ['DELETE', self::U, 'STAFF', null], ['INSERT', self::U, null, 'STAFF'], ['SELECT', self::U, 'STAFF', null], ['UPDATE', self::U, 'STAFF', 'STAFF'],
        ],
        'customer_reviews' => [
            ['SELECT', self::A, '{a}.is_active = 1', null],
            ['DELETE', self::U, 'STAFF', null], ['INSERT', self::U, null, 'STAFF'], ['SELECT', self::U, 'STAFF', null], ['UPDATE', self::U, 'STAFF', 'STAFF'],
        ],
        'customers' => self::STAFF_ALL,
        'expense_categories' => self::STAFF_ALL,
        'expenses' => self::STAFF_ALL,
        'footer_links' => [['SELECT', self::A, '{a}.is_active = 1', null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'footer_settings' => [['SELECT', self::A, '1=1', null], ['ALL', self::U, 'STAFF', null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'fraud_check_cache' => [['ALL', self::U, 'STAFF', null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'fraud_check_logs' => [['SELECT', self::U, 'STAFF', null]],
        'income_categories' => self::STAFF_ALL,
        'incomes' => self::STAFF_ALL,
        'incomplete_checkout_audit' => [['SELECT', self::U, 'STAFF', null]],
        'inventory_adjustments' => [['SELECT', self::U, 'STAFF', null]],
        'landing_page_sections' => [
            ['SELECT', self::A, "{a}.is_active = 1 AND EXISTS (SELECT 1 FROM landing_pages lp WHERE lp.id = {a}.landing_page_id AND lp.is_active = 1 AND lp.status = 'published')", null],
            ['ALL', self::U, 'STAFF', 'STAFF'],
        ],
        'landing_pages' => [['SELECT', self::A, "{a}.is_active = 1 AND {a}.status = 'published'", null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'landing_settings' => self::STAFF_ALL,
        'meta_status_events' => self::STAFF_ALL,
        'order_access_tokens' => [['SELECT', self::U, 'STAFF', null]],
        'order_attempts' => [['SELECT', self::U, 'STAFF', null]],
        'order_audit_history' => [['SELECT', self::U, 'STAFF', null]],
        'order_deletion_log' => [['SELECT', self::U, 'SUPER', null]],
        'order_items' => self::ORDER_EDITORS,
        'order_lookup_attempts' => [['SELECT', self::U, 'STAFF', null]],
        'order_notes' => self::ORDER_EDITORS,
        'orders' => self::ORDER_EDITORS,
        'otp_audit_logs' => [['SELECT', self::U, 'STAFF', null]],
        'otp_verifications' => [['SELECT', self::U, 'STAFF', null]],
        'pathao_areas' => self::STAFF_ALL,
        'pathao_cities' => self::STAFF_ALL,
        'pathao_location_mappings' => self::STAFF_ALL,
        'pathao_settings' => self::STAFF_ALL,
        'pathao_shipments' => [['ALL', self::U, 'EDIT', 'EDIT'], ['SELECT', self::U, 'STAFF', null]],
        'pathao_stores' => self::STAFF_ALL,
        'pathao_tokens' => self::STAFF_ALL,
        'pathao_webhook_logs' => [['SELECT', self::U, 'STAFF', null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'pathao_zones' => self::STAFF_ALL,
        'payments' => [['SELECT', self::U, 'STAFF', null], ['ALL', self::U, 'EDIT', 'EDIT']],
        'permissions' => [['ALL', self::U, 'ADMIN', 'ADMIN'], ['SELECT', self::U, 'STAFF', null]],
        'product_categories' => self::STAFF_ALL,
        'product_images' => [['SELECT', self::A, self::LANDING_PRODUCT, null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'product_reviews' => [
            ['DELETE', self::U, '({a}.user_id = UID OR STAFF)', null],
            ['INSERT', self::U, null, '({a}.user_id = UID OR STAFF)'],
            ['SELECT', self::U, '(STAFF OR ({a}.user_id IS NOT NULL AND {a}.user_id = UID))', null],
            ['UPDATE', self::U, '({a}.user_id = UID OR STAFF)', '({a}.user_id = UID OR STAFF)'],
            ['SELECT', self::A, '{a}.is_approved = 1', null],
        ],
        'product_specifications' => self::STAFF_ALL,
        'product_variants' => [['SELECT', self::A, '{a}.is_active = 1 AND '.self::LANDING_PRODUCT, null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'products' => [
            ['SELECT', self::A, "{a}.is_active = 1 AND EXISTS (SELECT 1 FROM landing_pages lp WHERE lp.product_id = {a}.id AND lp.is_active = 1 AND lp.status = 'published')", null],
            ['ALL', self::U, 'STAFF', 'STAFF'],
        ],
        'role_permissions' => [['ALL', self::U, 'ADMIN', 'ADMIN'], ['SELECT', self::U, 'STAFF', null]],
        'site_settings' => [
            ['SELECT', self::A, "{a}.`key` IN ('site_info','shipping_rates','advance_payment_config','order_limit_config','checkout_otp_config','whatsapp_widget_config','call_center_config','homepage_landing','homepage_landing_slug','theme_config','risk_verification_config')", null],
            ['ALL', self::U, 'STAFF', 'STAFF'],
        ],
        'security_alerts' => self::STAFF_ALL,
        'tracking_event_mappings' => self::STAFF_ALL,
        'messenger_leads' => self::STAFF_ALL,
        'ga4_status_events' => self::STAFF_ALL,
        'sms_dedupe' => [['SELECT', self::U, 'STAFF', null]],
        'sms_logs' => [['SELECT', self::U, 'STAFF', null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'spin_funnels' => [
            ['DELETE', self::U, 'CMVF', null], ['INSERT', self::U, null, 'CMVF'], ['UPDATE', self::U, 'CMVF', 'CMVF'],
            ['SELECT', self::N, '{a}.is_active = 1', null], ['SELECT', self::U, '({a}.is_active = 1 OR CMVF)', null],
        ],
        'staff_profiles' => self::STAFF_ALL,
        'static_pages' => [['SELECT', self::A, '{a}.is_published = 1', null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'team_profiles' => [
            ['ALL', self::U, 'STAFF', 'STAFF'],
            ['SELECT', self::U, '({a}.user_id = UID OR STAFF)', null],
            ['UPDATE', self::U, '{a}.user_id = UID', '{a}.user_id = UID'],
        ],
        'tiktok_status_events' => self::STAFF_ALL,
        'tracking_alerts' => [['SELECT', self::U, 'STAFF', null]],
        'tracking_event_logs' => [['SELECT', self::U, 'STAFF', null]],
        'tracking_event_queue' => [['SELECT', self::U, 'STAFF', null]],
        'tracking_retry_queue' => [['SELECT', self::U, 'STAFF', null]],
        'tracking_sessions' => [['SELECT', self::U, 'STAFF', null]],
        'tracking_settings' => [['ALL', self::U, 'STAFF', null]],
        'tracking_touchpoints' => [['SELECT', self::U, 'STAFF', null]],
        'tracking_visitors' => [['SELECT', self::U, 'STAFF', null]],
        'user_permissions' => [['ALL', self::U, 'ADMIN', 'ADMIN'], ['SELECT', self::U, '({a}.user_id = UID OR STAFF)', null]],
        'user_roles' => [['ALL', self::U, 'ADMIN', 'ADMIN'], ['SELECT', self::U, '({a}.user_id = UID OR STAFF)', null]],
        'video_funnel_comments' => [['DELETE', self::U, 'CMVF', null], ['SELECT', self::U, 'CMVF', null], ['UPDATE', self::U, 'CMVF', 'CMVF']],
        'video_funnel_reviews' => [
            ['INSERT', self::U, null, 'CMVF'], ['DELETE', self::U, 'CMVF', null], ['UPDATE', self::U, 'CMVF', 'CMVF'],
            ['SELECT', self::U, '({a}.is_active = 1 OR CMVF)', null], ['SELECT', self::N, '{a}.is_active = 1', null],
        ],
        'video_funnels' => [['DELETE', self::U, 'CMVF', null], ['INSERT', self::U, null, 'CMVF'], ['SELECT', self::U, 'CMVF', null], ['UPDATE', self::U, 'CMVF', 'CMVF']],
        'visitor_attributions' => self::STAFF_ALL,
        'visitor_events' => self::STAFF_ALL,
        'webhook_logs' => [['SELECT', self::U, 'STAFF', null], ['ALL', self::U, 'STAFF', 'STAFF']],
        'whatsapp_click_events' => self::STAFF_ALL,
        'write_guard_config' => [['SELECT', self::U, 'SUPER', null]],
        'write_guard_history' => [['SELECT', self::U, 'SUPER', null]],
    ];
}
