<?php
// READ-ONLY Meta Purchase audit: counts and order numbers only (no customer data).
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$p = function ($t, $rows) { echo "== $t ==\n".(count($rows) ? implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rows)) : '(none)')."\n\n"; };
$since = gmdate('Y-m-d H:i:s', time() - 10 * 86400);
$d = "date(convert_tz(created_at,'+00:00','+06:00'))";
$p('meta events by name/source/status, last 10 days', DB::table('tracking_event_logs')->selectRaw('event_name, source, status, count(*) n')->where('platform', 'meta')->where('created_at', '>=', $since)->groupBy('event_name', 'source', 'status')->orderBy('event_name')->get()->all());
$p('Purchase SUCCESS per day (Dhaka) vs distinct event_id', DB::table('tracking_event_logs')->selectRaw("$d d, count(*) sent, count(distinct event_id) distinct_ids")->where('platform', 'meta')->where('event_name', 'Purchase')->where('status', 'success')->where('created_at', '>=', $since)->groupBy(DB::raw($d))->orderBy('d')->get()->all());
$p('Purchase event_ids with >1 success', DB::table('tracking_event_logs')->selectRaw('event_id, count(*) n, group_concat(source) sources, min(created_at) first_at, max(created_at) last_at')->where('platform', 'meta')->where('event_name', 'Purchase')->where('status', 'success')->where('created_at', '>=', $since)->groupBy('event_id')->having('n', '>', 1)->limit(40)->get()->all());
$p('Purchase event_ids that are resend variants', DB::table('tracking_event_logs')->selectRaw('event_id, status, source, created_at')->where('platform', 'meta')->where('event_name', 'Purchase')->where('event_id', 'like', '%resend%')->orderByDesc('created_at')->limit(40)->get()->all());
$p('orders currently Confirmed+ per day (Dhaka) by status_changed_at', DB::table('orders')->selectRaw("date(convert_tz(status_changed_at,'+00:00','+06:00')) d, count(*) n")->whereIn('status', ['confirmed', 'shipped', 'delivered'])->where('status_changed_at', '>=', $since)->groupBy(DB::raw("date(convert_tz(status_changed_at,'+00:00','+06:00'))"))->orderBy('d')->get()->all());
$p('orders purchase_event_status', DB::table('orders')->selectRaw('purchase_event_status, status, count(*) n')->where('created_at', '>=', $since)->groupBy('purchase_event_status', 'status')->get()->all());
$p('orders with Purchase sent but now cancelled/returned (counted in Meta though not real sales)', DB::table('orders')->selectRaw('status, count(*) n')->where('purchase_event_status', 'sent')->whereIn('status', ['cancelled', 'returned', 'refunded'])->where('created_at', '>=', $since)->groupBy('status')->get()->all());
$p('orders status flips into confirmed (audit), last 10 days: orders confirmed more than once', DB::table('order_audit_history')->selectRaw('order_id, count(*) n')->where('field', 'status')->where('new_value', 'confirmed')->where('created_at', '>=', $since)->groupBy('order_id')->having('n', '>', 1)->limit(30)->get()->all());
$p('Purchase-related events by order_id: orders with >1 Purchase log row of any status', DB::table('tracking_event_logs')->selectRaw('order_id, count(*) n, group_concat(distinct status) st, group_concat(distinct source) src')->where('platform', 'meta')->where('event_name', 'Purchase')->where('created_at', '>=', $since)->whereNotNull('order_id')->groupBy('order_id')->having('n', '>', 1)->limit(30)->get()->all());
$p('queue: meta Purchase rows', DB::table('tracking_event_queue')->selectRaw('status, count(*) n')->where('platform', 'meta')->where('event_name', 'Purchase')->groupBy('status')->get()->all());
$p('capi_dedupe meta Purchase rows', DB::table('capi_dedupe')->selectRaw('action_source, count(*) n')->where('provider', 'meta')->where('event_name', 'Purchase')->groupBy('action_source')->get()->all());
$p('meta tracking cfg flags', [array_intersect_key((array) (json_decode(DB::table('site_settings')->where('key', 'meta_tracking_config')->value('value') ?? '{}', true) ?: []), array_flip(['server_capi_enabled', 'purchase_on_confirm_enabled', 'browser_pixel_enabled', 'pixel_enabled', 'client_purchase_enabled', 'fire_purchase_on_submit']))]);
$cfg = json_decode((string) DB::table('tracking_config_public')->value('config'), true) ?: [];
$g = $cfg['google'] ?? [];
$p('public tracking config (ids are public)', [['google_mode' => $g['tracking_mode'] ?? null, 'gtm' => $g['gtm_container_id'] ?? null, 'ga4' => $g['ga4_measurement_id'] ?? null, 'meta_keys' => array_keys($cfg['meta'] ?? []), 'pixel' => ($cfg['meta']['pixel_id'] ?? null)]]);
