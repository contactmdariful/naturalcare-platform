<?php
// READ-ONLY: Meta Purchase counts since the Laravel/cPanel cutover (2026-12-12 00:00 Dhaka). Counts only.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$p = function ($t, $rows) { echo "== $t ==\n".(count($rows) ? implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rows)) : '(none)')."\n\n"; };
$since = '2026-12-29 18:00:00';
$L = fn () => DB::table('tracking_event_logs')->where('platform', 'meta')->where('event_name', 'Purchase')->where('created_at', '>=', $since);
$p('Purchase log rows by status', $L()->selectRaw('status, count(*) rows_n, count(distinct event_id) distinct_ids, count(distinct order_id) orders')->groupBy('status')->get()->all());
$p('Purchase SUCCESS per day (Dhaka)', $L()->where('status', 'success')->selectRaw("date(convert_tz(created_at,'+00:00','+06:00')) d, count(*) sent, count(distinct event_id) distinct_ids")->groupBy('d')->orderBy('d')->get()->all());
$p('Purchase SUCCESS by action_source (dedupe table)', DB::table('capi_dedupe')->where('provider', 'meta')->where('event_name', 'Purchase')->where('created_at', '>=', $since)->selectRaw('action_source, count(*) n')->groupBy('action_source')->get()->all());
$p('event_ids sent more than once (success)', $L()->where('status', 'success')->selectRaw('event_id, count(*) n')->groupBy('event_id')->having('n', '>', 1)->get()->all());
$p('orders since cutover by status / purchase_event_status', DB::table('orders')->where('created_at', '>=', $since)->where('is_deleted', 0)->selectRaw('status, purchase_event_status, count(*) n')->groupBy('status', 'purchase_event_status')->orderBy('status')->get()->all());
$p('orders total since cutover', [['orders' => DB::table('orders')->where('created_at', '>=', $since)->where('is_deleted', 0)->count(), 'with_purchase_sent' => DB::table('orders')->where('created_at', '>=', $since)->where('purchase_event_status', 'sent')->count()]]);
$p('TODAY (30 Dec Dhaka): orders created by status', DB::table('orders')->where('created_at', '>=', $since)->where('created_at', '<', '2026-12-30 18:00:00')->selectRaw('status, count(*) n')->groupBy('status')->get()->all());
$p('TODAY: orders whose status became confirmed (audit, distinct orders)', [['n' => DB::table('order_audit_history')->where('field', 'status')->where('new_value', 'confirmed')->where('created_at', '>=', $since)->where('created_at', '<', '2026-12-30 18:00:00')->distinct()->count('order_id')]]);
$p('TODAY: all meta events sent from server/browser by name', DB::table('tracking_event_logs')->where('platform', 'meta')->where('created_at', '>=', $since)->where('created_at', '<', '2026-12-30 18:00:00')->whereIn('event_name', ['Purchase', 'OrderConfirmed', 'CancelOrder', 'InitiateCheckout', 'Lead'])->selectRaw('event_name, source, status, count(*) n, count(distinct event_id) ids')->groupBy('event_name', 'source', 'status')->get()->all());
