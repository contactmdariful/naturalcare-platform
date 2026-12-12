<?php

namespace App\Supa\Rpc;

use App\Supa\Casts;
use App\Supa\Ctx;
use App\Supa\PgError;

/**
 * /rest/v1/rpc/{fn} dispatcher for the PHP ports of the 95 callable public
 * functions (live catalog, 2026-12-11): same names, parameter names/types/
 * defaults, EXECUTE privileges (A = anon, U = authenticated; service_role
 * always) and SECURITY DEFINER/INVOKER as in Postgres.
 */
class Rpc
{
    public const R = "\0required";

    /** functions whose declared result type is a scalar numeric */
    private const RETURNS_NUMERIC = ['order_cod_amount'];

    /** fn => [class, method, [param => [type, default]], privileges, security] */
    public static function registry(): array
    {
        return [
            '_assert_incomplete_editable' => [Incomplete::class, '_assertIncompleteEditable', ['_id' => ['uuid', self::R]], '--', 'definer'],
            '_assert_order_editable' => [Orders::class, '_assertOrderEditable', ['_order_id' => ['uuid', self::R]], '--', 'definer'],
            '_assert_order_not_locked_by_other' => [Orders::class, '_assertOrderNotLockedByOther', ['_order_id' => ['uuid', self::R]], '--', 'definer'],
            '_inc_audit' => [Incomplete::class, '_incAudit', ['_id' => ['uuid', self::R], '_f' => ['text', self::R], '_o' => ['text', self::R], '_n' => ['text', self::R], '_r' => ['text', self::R], '_s' => ['text', self::R]], '--', 'definer'],
            '_live_video_funnel_id' => [VideoFunnel::class, '_liveVideoFunnelId', ['_slug' => ['text', self::R]], '--', 'definer'],
            '_may_inspect_user' => [Access::class, '_mayInspectUser', ['_user_id' => ['uuid', self::R]], '--', 'definer'],
            '_order_audit' => [Orders::class, '_orderAudit', ['_order_id' => ['uuid', self::R], '_field' => ['text', self::R], '_old' => ['text', self::R], '_new' => ['text', self::R], '_reason' => ['text', self::R], '_source' => ['text', self::R]], '--', 'definer'],
            '_permanent_delete_order_internal' => [Orders::class, '_permanentDeleteOrderInternal', ['_order_id' => ['uuid', self::R], '_reason' => ['text', self::R]], '--', 'definer'],
            '_request_ip_hash' => [VideoFunnel::class, '_requestIpHash', ['_salt' => ['text', self::R]], '--', 'invoker'],
            '_video_funnel_stats' => [VideoFunnel::class, '_videoFunnelStats', ['_funnel_id' => ['uuid', self::R], '_device_id' => ['text', self::R]], '--', 'definer'],
            '_write_guard_enabled' => [Access::class, '_writeGuardEnabled', [], '-U', 'definer'],
            'acquire_checkout_lock' => [Locks::class, 'acquireCheckoutLock', ['_key' => ['text', self::R], '_ttl_seconds' => ['int', 20]], '--', 'definer'],
            'add_incomplete_note' => [Incomplete::class, 'addIncompleteNote', ['_id' => ['uuid', self::R], '_note' => ['text', self::R]], '-U', 'definer'],
            'adjust_product_stock' => [Stock::class, 'adjustProductStock', ['_product_id' => ['uuid', self::R], '_mode' => ['text', self::R], '_value' => ['int', self::R], '_reason' => ['text', self::R], '_notes' => ['text', null]], '-U', 'definer'],
            'adjust_variant_stock' => [Stock::class, 'adjustVariantStock', ['_variant_id' => ['uuid', self::R], '_mode' => ['text', self::R], '_value' => ['int', self::R], '_reason' => ['text', self::R], '_notes' => ['text', null]], '-U', 'definer'],
            'analytics_attribution' => [Analytics::class, 'analyticsAttribution', ['_start_date' => ['timestamptz', null], '_end_date' => ['timestamptz', null], 'p_dimension' => ['text', 'utm_source'], 'p_from' => ['text', null], 'p_to' => ['text', null]], '-U', 'definer'],
            'analytics_cod_quality' => [Analytics::class, 'analyticsCodQuality', ['_start_date' => ['timestamptz', null], '_end_date' => ['timestamptz', null], 'p_filters' => ['jsonb', null]], '-U', 'definer'],
            'analytics_district_rollup' => [Analytics::class, 'analyticsDistrictRollup', ['_start_date' => ['timestamptz', null], '_end_date' => ['timestamptz', null], 'p_from' => ['text', null], 'p_to' => ['text', null]], '-U', 'definer'],
            'analytics_funnel' => [Analytics::class, 'analyticsFunnel', ['_start_date' => ['timestamptz', null], '_end_date' => ['timestamptz', null], 'p_filters' => ['jsonb', null]], '-U', 'definer'],
            'apply_courier_event' => [Courier::class, 'applyCourierEvent', ['_order_id' => ['uuid', self::R], '_consignment_id' => ['text', self::R], '_internal_status' => ['text', self::R], '_raw_status' => ['text', self::R], '_provider' => ['text', self::R], '_source' => ['text', 'courier']], '--', 'definer'],
            'apply_stock_delta' => [Stock::class, 'applyStockDelta', ['_product_id' => ['uuid', self::R], '_delta' => ['int', self::R], '_reason' => ['text', null], '_reference_id' => ['uuid', null]], '--', 'definer'],
            'assign_order' => [Orders::class, 'assignOrder', ['_order_id' => ['uuid', self::R], '_user_id' => ['uuid', self::R]], '-U', 'definer'],
            'bd_phone_norm' => [Orders::class, 'bdPhoneNormFn', ['p' => ['text', self::R]], 'AU', 'invoker'],
            'can_edit_orders' => [Access::class, 'canEditOrdersFn', ['_user_id' => ['uuid', self::R]], '-U', 'definer'],
            'can_force_unlock' => [Locks::class, 'canForceUnlock', ['_uid' => ['uuid', self::R]], '-U', 'definer'],
            'can_manage_video_funnels' => [Access::class, 'canManageVideoFunnels', ['_uid' => ['uuid', self::R]], '-U', 'definer'],
            'change_order_status' => [Orders::class, 'changeOrderStatus', ['_order_id' => ['uuid', self::R], '_new_status' => ['text', self::R], '_reason' => ['text', null], '_follow_up_at' => ['timestamptz', null], '_override' => ['bool', false]], '-U', 'definer'],
            'claim_incomplete_lock' => [Incomplete::class, 'claimIncompleteLock', ['_id' => ['uuid', self::R], '_force' => ['bool', false], '_reason' => ['text', null]], '-U', 'definer'],
            'claim_order_lock' => [Locks::class, 'claimOrderLock', ['_order_id' => ['uuid', self::R], '_force' => ['bool', false]], '-U', 'invoker'],
            'claim_order_lock_reason' => [Locks::class, 'claimOrderLockReason', ['_order_id' => ['uuid', self::R], '_force' => ['bool', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'clear_advance_payment' => [Orders::class, 'clearAdvancePayment', ['_order_id' => ['uuid', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'confirm_advance_payment' => [Orders::class, 'confirmAdvancePayment', ['_order_id' => ['uuid', self::R], '_transaction_id' => ['text', null], '_source' => ['text', 'payment'], '_amount' => ['numeric', null], '_method' => ['text', null], '_notes' => ['text', null], '_reason' => ['text', null]], '-U', 'definer'],
            'convert_incomplete_checkout' => [Incomplete::class, 'convertIncompleteCheckout', ['_checkout_id' => ['uuid', self::R], '_order_id' => ['uuid', self::R]], '-U', 'definer'],
            'create_manual_order' => [Orders::class, 'createManualOrder', ['_customer' => ['jsonb', self::R], '_items' => ['jsonb', self::R], '_attribution' => ['jsonb', '{}'], '_client_ref' => ['text', null]], '-U', 'definer'],
            'delete_or_archive_product' => [Stock::class, 'deleteOrArchiveProduct', ['_product_id' => ['uuid', self::R], '_reason' => ['text', null]], '-U', 'definer'],
            'get_courier_provider_safe' => [Courier::class, 'getCourierProviderSafe', ['_provider' => ['text', self::R]], '-U', 'definer'],
            'get_courier_settings_safe' => [Courier::class, 'getCourierSettingsSafe', [], '-U', 'definer'],
            'get_file_extension' => [Landing::class, 'getFileExtension', ['name' => ['text', self::R]], '--', 'definer'],
            'get_label_dispatch_eligibility' => [Orders::class, 'getLabelDispatchEligibility', ['_order_ids' => ['uuid[]', self::R]], '-U', 'invoker'],
            'get_landing_homepage_product' => [Landing::class, 'getLandingHomepageProduct', [], 'AU', 'definer'],
            'get_landing_page_sections' => [Landing::class, 'getLandingPageSections', ['_landing_page_id' => ['uuid', self::R]], 'AU', 'definer'],
            'get_landing_product_by_landing_slug' => [Landing::class, 'getLandingProductByLandingSlug', ['_landing_slug' => ['text', self::R]], 'AU', 'invoker'],
            'get_landing_product_by_slug' => [Landing::class, 'getLandingProductBySlug', ['_slug' => ['text', self::R]], 'AU', 'definer'],
            'get_landing_product_meta_by_id' => [Landing::class, 'getLandingProductMetaById', ['_product_id' => ['uuid', self::R]], 'AU', 'definer'],
            'get_order_by_access_token' => [Orders::class, 'getOrderByAccessToken', ['_token' => ['text', self::R], '_phone' => ['text', self::R]], 'AU', 'definer'],
            'get_order_for_customer' => [Orders::class, 'getOrderForCustomer', ['_order_number' => ['text', self::R], '_phone' => ['text', self::R]], '--', 'definer'],
            'get_pathao_settings_safe' => [Courier::class, 'getPathaoSettingsSafe', [], '-U', 'definer'],
            'get_public_tracking_config' => [Landing::class, 'getPublicTrackingConfig', [], 'AU', 'definer'],
            'get_public_video_funnel' => [VideoFunnel::class, 'getPublicVideoFunnel', ['_slug' => ['text', self::R]], 'AU', 'definer'],
            'get_shipping_label_orders' => [Orders::class, 'getShippingLabelOrders', ['_order_ids' => ['uuid[]', self::R]], '-U', 'invoker'],
            'get_video_funnel_comments' => [VideoFunnel::class, 'getVideoFunnelComments', ['_slug' => ['text', self::R], '_limit' => ['int', 30], '_before' => ['timestamptz', null]], 'AU', 'definer'],
            'get_video_funnel_stats' => [VideoFunnel::class, 'getVideoFunnelStats', ['_slug' => ['text', self::R], '_device_id' => ['text', null]], 'AU', 'definer'],
            'has_permission' => [Access::class, 'hasPermission', ['_user_id' => ['uuid', self::R], '_permission' => ['text', self::R]], '-U', 'definer'],
            'has_role' => [Access::class, 'hasRoleFn', ['_user_id' => ['uuid', self::R], '_role' => ['app_role', self::R]], '-U', 'definer'],
            'incomplete_lock_heartbeat' => [Incomplete::class, 'incompleteLockHeartbeat', ['_id' => ['uuid', self::R]], '-U', 'definer'],
            'is_admin' => [Access::class, 'isAdminFn', ['_user_id' => ['uuid', self::R]], '-U', 'definer'],
            'is_staff' => [Access::class, 'isStaffFn', ['_user_id' => ['uuid', self::R]], '-U', 'definer'],
            'issue_order_access_token' => [Orders::class, 'issueOrderAccessToken', ['_order_id' => ['uuid', self::R], '_ttl_hours' => ['int', 72]], '--', 'definer'],
            'list_assignable_staff' => [Orders::class, 'listAssignableStaff', [], '-U', 'definer'],
            'merge_courier_provider_credentials' => [Courier::class, 'mergeCourierProviderCredentials', ['_provider' => ['text', self::R], '_credentials' => ['jsonb', '{}'], '_patch' => ['jsonb', null]], '-U', 'definer'],
            'modify_order_items' => [Orders::class, 'modifyOrderItems', ['_order_id' => ['uuid', self::R], '_add' => ['jsonb', '[]'], '_remove_ids' => ['uuid[]', []], '_reason' => ['text', null], '_quantities' => ['jsonb', '[]']], '-U', 'definer'],
            'next_order_number' => [Orders::class, 'nextOrderNumber', [], '--', 'definer'],
            'order_cod_amount' => [Orders::class, 'orderCodAmount', ['_order_id' => ['uuid', self::R]], '--', 'definer'],
            'order_lock_heartbeat' => [Locks::class, 'orderLockHeartbeat', ['_order_id' => ['uuid', self::R]], '-U', 'definer'],
            'order_transition_allowed' => [Orders::class, 'orderTransitionAllowed', ['_from' => ['text', self::R], '_to' => ['text', self::R], '_hold_prev' => ['text', null], '_cancel_source' => ['text', null]], 'AU', 'invoker'],
            'permanent_delete_abandoned' => [Incomplete::class, 'permanentDeleteAbandoned', ['_id' => ['uuid', self::R]], '-U', 'definer'],
            'permanent_delete_customers' => [Orders::class, 'permanentDeleteCustomers', ['_customer_ids' => ['uuid[]', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'permanent_delete_orders' => [Orders::class, 'permanentDeleteOrders', ['_order_ids' => ['uuid[]', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'prepare_reship' => [Orders::class, 'prepareReship', ['_order_id' => ['uuid', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'record_courier_dispatch' => [Courier::class, 'recordCourierDispatch', ['_order_id' => ['uuid', self::R], '_consignment_id' => ['text', self::R], '_tracking_code' => ['text', self::R], '_courier_id' => ['uuid', self::R], '_courier_name' => ['text', self::R], '_source' => ['text', 'dispatch']], '--', 'definer'],
            'record_gateway_invoice' => [Orders::class, 'recordGatewayInvoice', ['_order_id' => ['uuid', self::R], '_invoice_id' => ['text', self::R]], '--', 'definer'],
            'record_gateway_payment_failure' => [Orders::class, 'recordGatewayPaymentFailure', ['_order_id' => ['uuid', self::R], '_invoice_id' => ['text', self::R]], '--', 'definer'],
            'record_item_delivery' => [Orders::class, 'recordItemDelivery', ['_order_id' => ['uuid', self::R], '_items' => ['jsonb', self::R], '_reason' => ['text', null]], '-U', 'definer'],
            'record_video_funnel_share' => [VideoFunnel::class, 'recordVideoFunnelShare', ['_slug' => ['text', self::R], '_device_id' => ['text', self::R]], 'AU', 'definer'],
            'release_checkout_lock' => [Locks::class, 'releaseCheckoutLock', ['_key' => ['text', self::R]], '--', 'definer'],
            'release_incomplete_lock' => [Incomplete::class, 'releaseIncompleteLock', ['_id' => ['uuid', self::R], '_force' => ['bool', false], '_reason' => ['text', null]], '-U', 'definer'],
            'release_order_lock' => [Locks::class, 'releaseOrderLock', ['_order_id' => ['uuid', self::R], '_force' => ['bool', false]], '-U', 'invoker'],
            'release_order_lock_reason' => [Locks::class, 'releaseOrderLockReason', ['_order_id' => ['uuid', self::R], '_force' => ['bool', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'restore_order_stock' => [Orders::class, 'restoreOrderStock', ['_order_id' => ['uuid', self::R], '_reason' => ['text', null]], '-U', 'definer'],
            'set_customers_trashed' => [Orders::class, 'setCustomersTrashed', ['_customer_ids' => ['uuid[]', self::R], '_trashed' => ['bool', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'set_dispatch_location' => [Orders::class, 'setDispatchLocation', ['_order_id' => ['uuid', self::R], '_city_id' => ['int', self::R], '_zone_id' => ['int', self::R], '_district' => ['text', self::R], '_thana' => ['text', self::R]], '-U', 'definer'],
            'set_incomplete_hold' => [Incomplete::class, 'setIncompleteHold', ['_id' => ['uuid', self::R], '_until' => ['timestamptz', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'set_manual_cod' => [Orders::class, 'setManualCod', ['_order_id' => ['uuid', self::R], '_amount' => ['numeric', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'set_manual_review' => [Orders::class, 'setManualReview', ['_order_id' => ['uuid', self::R], '_status' => ['text', self::R], '_note' => ['text', null]], '-U', 'definer'],
            'set_orders_trashed' => [Orders::class, 'setOrdersTrashed', ['_order_ids' => ['uuid[]', self::R], '_trashed' => ['bool', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'set_video_funnel_like' => [VideoFunnel::class, 'setVideoFunnelLike', ['_slug' => ['text', self::R], '_device_id' => ['text', self::R], '_liked' => ['bool', self::R]], 'AU', 'definer'],
            'set_write_guard' => [Access::class, 'setWriteGuard', ['_enabled' => ['bool', self::R], '_reason' => ['text', self::R]], '-U', 'definer'],
            'spin_funnel_result' => [Spin::class, 'spinFunnelResult', ['_slug' => ['text', self::R], '_device_id' => ['uuid', self::R], '_claim' => ['bool', false]], '--', 'definer'],
            'staff_display_name' => [Orders::class, 'staffDisplayName', ['_uid' => ['uuid', self::R]], '--', 'definer'],
            'submit_video_funnel_comment' => [VideoFunnel::class, 'submitVideoFunnelComment', ['_slug' => ['text', self::R], '_name' => ['text', self::R], '_body' => ['text', self::R], '_avatar' => ['text', null], '_device_id' => ['text', null]], 'AU', 'definer'],
            'tracking_provider_integrity' => [Analytics::class, 'trackingProviderIntegrity', ['p_from' => ['timestamptz', self::R], 'p_to' => ['timestamptz', self::R]], '-U', 'definer'],
            'try_lock_order' => [Locks::class, 'tryLockOrder', ['_order_id' => ['uuid', self::R]], '--', 'definer'],
            'update_incomplete_checkout' => [Incomplete::class, 'updateIncompleteCheckout', ['_id' => ['uuid', self::R], '_patch' => ['jsonb', self::R], '_reason' => ['text', null]], '-U', 'definer'],
            'update_order_address' => [Orders::class, 'updateOrderAddress', ['_order_id' => ['uuid', self::R], '_address' => ['text', self::R], '_shipping_zone' => ['text', self::R], '_reason' => ['text', null]], '-U', 'definer'],
            'update_order_customer' => [Orders::class, 'updateOrderCustomer', ['_order_id' => ['uuid', self::R], '_name' => ['text', self::R], '_phone' => ['text', self::R], '_email' => ['text', self::R], '_gender' => ['text', self::R], '_customer_note' => ['text', self::R], '_courier_id' => ['uuid', self::R], '_reason' => ['text', null]], '-U', 'definer'],
            'update_order_pricing' => [Orders::class, 'updateOrderPricing', ['_order_id' => ['uuid', self::R], '_items' => ['jsonb', '[]'], '_discount' => ['numeric', null], '_shipping' => ['numeric', null], '_reason' => ['text', null]], '-U', 'definer'],
        ];
    }

    public static function call(string $fn, array $args, Ctx $ctx): mixed
    {
        $def = self::registry()[$fn] ?? null;
        $sig = '('.implode(', ', array_keys($args)).')';
        $notFound = fn () => new PgError('PGRST202', "Could not find the function public.$fn$sig in the schema cache",
            'Searched for the function public.'.$fn.(count($args) ? ' with parameters '.implode(', ', array_keys($args)) : ' without parameters').', but no matches were found in the schema cache.', status: 404);
        if ($def === null) {
            throw $notFound();
        }
        [$class, $method, $params, $privs, $security] = $def;
        foreach (array_keys($args) as $k) {
            if (! array_key_exists($k, $params)) {
                throw $notFound();
            }
        }
        $call = [];
        foreach ($params as $name => [$type, $default]) {
            if (array_key_exists($name, $args)) {
                $call[] = self::cast($type, $args[$name]);
            } elseif ($default !== self::R) {
                $call[] = $type === 'jsonb' && is_string($default) ? json_decode($default, true) : $default;
            } else {
                throw $notFound();
            }
        }
        $need = ['anon' => 'A', 'authenticated' => 'U'][$ctx->role] ?? null;
        if ($need !== null && ! str_contains($privs, $need)) {
            throw new PgError('42501', "permission denied for function $fn", status: $ctx->role === 'anon' ? 401 : 403);
        }
        if (! method_exists($class, $method)) {
            throw new PgError('XX000', "function $fn is not available on this backend yet");
        }

        $saved = $ctx->settings;
        try {
            $out = Ctx::as($ctx, fn () => $class::$method($ctx, ...$call));

            // scalar `numeric` results go out as JSON numbers, like PostgREST
            return in_array($fn, self::RETURNS_NUMERIC, true) ? N::json($out) : $out;
        } finally {
            $ctx->settings = $saved;   // set_config(..., true) is transaction-local
        }
    }

    /** JSON argument -> PHP value with Postgres input semantics (errors as SQLSTATE). */
    public static function cast(string $type, mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }
        if (is_object($v) || is_array($v)) {
            // request bodies decode objects as stdClass (to keep {} vs []); ports read assoc arrays
            $v = json_decode(json_encode($v), true);
        }

        return match ($type) {
            'uuid' => Casts::fromJson('uuid', $v),
            'text' => is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v),
            'int' => Casts::fromJson('int', $v),
            'numeric' => N::of(is_bool($v) ? throw new PgError('22P02', 'invalid input syntax for type numeric') : $v),
            'bool' => (bool) Casts::fromJson('bool', $v),
            'timestamptz' => Casts::parseTimestamp($v),
            'jsonb' => $v,   // already decoded from the request body
            'uuid[]' => array_map(fn ($x) => Casts::fromJson('uuid', $x), is_array($v) ? $v : Casts::parsePgArrayLiteral((string) $v)),
            'app_role' => in_array($v, Casts::ENUMS['app_role'], true) ? $v : throw new PgError('22P02', "invalid input value for enum app_role: \"$v\""),
            default => $v,
        };
    }
}
