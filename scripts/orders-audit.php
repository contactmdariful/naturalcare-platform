<?php
// READ-ONLY order audit: aggregate counts and order numbers only (no customer data). Run on the server from the app directory.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$p = fn ($t, $rows) => print("== $t ==\n".(count($rows) ? implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rows)) : '(none)')."\n\n");
$tz = 'Asia/Dhaka';
$p('transitions OUT of confirmed, last 7 days (order, actor, to, when Dhaka)', DB::table('order_audit_history as a')->leftJoin('orders as o', 'o.id', '=', 'a.order_id')->where('a.field', 'status')->where('a.old_value', 'confirmed')->where('a.created_at', '>=', gmdate('Y-m-d H:i:s', time() - 7 * 86400))->orderBy('a.created_at')->get(['o.order_number', 'a.actor_name', 'a.new_value', 'a.reason', DB::raw("convert_tz(a.created_at,'+00:00','+06:00') as at_dhaka"), 'o.is_deleted'])->all());
$p('now', [['server_utc' => gmdate('c'), 'dhaka' => (new DateTime('now', new DateTimeZone($tz)))->format('c')]]);
$p('orders by status / is_deleted', DB::table('orders')->selectRaw('status, is_deleted, count(*) n')->groupBy('status', 'is_deleted')->orderBy('status')->get()->all());
$p('orders created per day (Dhaka) last 8 days, with deleted count', DB::table('orders')->selectRaw("date(convert_tz(created_at,'+00:00','+06:00')) d, count(*) n, sum(is_deleted) deleted")->where('created_at', '>=', gmdate('Y-m-d H:i:s', time() - 8 * 86400))->groupBy('d')->orderBy('d')->get()->all());
$p('orders currently in Trash (is_deleted=1)', DB::table('orders')->where('is_deleted', 1)->orderByDesc('deleted_at')->limit(60)->get(['order_number', 'status', 'deleted_at', 'created_at'])->all());
$p('order_deletion_log last 14 days (who deleted permanently)', DB::table('order_deletion_log')->where('created_at', '>=', gmdate('Y-m-d H:i:s', time() - 14 * 86400))->orderByDesc('created_at')->limit(60)->get(['order_number', 'actor_name', 'reason', 'created_at'])->all());
$p('status changes last 7 days by actor: from -> to', DB::table('order_audit_history')->selectRaw('actor_name, source, old_value, new_value, count(*) n')->where('field', 'status')->where('created_at', '>=', gmdate('Y-m-d H:i:s', time() - 7 * 86400))->groupBy('actor_name', 'source', 'old_value', 'new_value')->orderByDesc('n')->limit(80)->get()->all());
$p('audit fields touched last 7 days', DB::table('order_audit_history')->selectRaw('field, source, count(*) n')->where('created_at', '>=', gmdate('Y-m-d H:i:s', time() - 7 * 86400))->groupBy('field', 'source')->orderByDesc('n')->limit(30)->get()->all());
$p('activity_logs last 7 days (delete/trash/bulk/restore actions)', DB::table('activity_logs')->selectRaw('action, entity_type, count(*) n, max(created_at) last')->where('created_at', '>=', gmdate('Y-m-d H:i:s', time() - 7 * 86400))->where(function ($q) { $q->where('action', 'like', '%delete%')->orWhere('action', 'like', '%trash%')->orWhere('action', 'like', '%restore%')->orWhere('action', 'like', '%bulk%')->orWhere('action', 'like', '%status%'); })->groupBy('action', 'entity_type')->orderByDesc('n')->limit(40)->get()->all());
$p('write_guard_history last 10', DB::table('write_guard_history')->orderByDesc('created_at')->limit(10)->get(['enabled', 'reason', 'created_at'])->all());
$p('courier-driven status changes last 7 days (webhooks applied)', DB::table('order_audit_history')->selectRaw('old_value, new_value, count(*) n')->where('field', 'status')->where('created_at', '>=', gmdate('Y-m-d H:i:s', time() - 7 * 86400))->where('source', 'like', '%courier%')->groupBy('old_value', 'new_value')->limit(30)->get()->all());
$nums = DB::table('orders')->pluck('order_number')->map(fn ($n) => (int) preg_replace('/\D/', '', (string) $n))->filter()->sort()->values()->all();
$missing = [];
if ($nums) { $set = array_flip($nums); for ($i = min($nums); $i <= max($nums); $i++) { if (! isset($set[$i])) { $missing[] = $i; } } }
$p('order number range / gaps (numbers with no row at all)', [['min' => $nums ? min($nums) : null, 'max' => $nums ? max($nums) : null, 'rows' => count($nums), 'gaps_since_480' => array_values(array_filter($missing, fn ($g) => $g >= 480))]]);
$p('orders whose status changed in last 3 days but not via audit (status_changed_at)', DB::table('orders')->selectRaw('status, count(*) n')->where('status_changed_at', '>=', gmdate('Y-m-d H:i:s', time() - 3 * 86400))->groupBy('status')->get()->all());
$p('orders locked / assigned', [['locked' => DB::table('orders')->whereNotNull('locked_by')->count(), 'assigned' => DB::table('orders')->whereNotNull('assigned_to')->count()]]);
