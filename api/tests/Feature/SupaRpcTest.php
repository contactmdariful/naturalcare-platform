<?php

namespace Tests\Feature;

use App\Supa\Jwt;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** End-to-end tests of the ported order functions through /rest/v1/rpc (MariaDB). */
class SupaRpcTest extends TestCase
{
    use DatabaseTransactions;

    private string $staff = 'a1111111-1111-4111-8111-111111111111';

    private string $boss = 'b2222222-2222-4222-8222-222222222222';

    private string $product = 'c3333333-3333-4333-8333-333333333333';

    private string $order = 'd4444444-4444-4444-8444-444444444444';

    protected function setUp(): void
    {
        parent::setUp();
        $now = gmdate('Y-m-d H:i:s');
        DB::table('users')->insert([
            ['id' => $this->staff, 'email' => 'rina@shop', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now],
            ['id' => $this->boss, 'email' => 'boss@shop', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('user_roles')->insert([
            ['id' => 'e5555555-5555-4555-8555-555555555551', 'user_id' => $this->staff, 'role' => 'staff'],
            ['id' => 'e5555555-5555-4555-8555-555555555552', 'user_id' => $this->boss, 'role' => 'super_admin'],
        ]);
        DB::table('products')->insert(['id' => $this->product, 'name_en' => 'Joint Fix', 'slug' => 'joint-fix', 'is_active' => 1, 'price' => '1500.00',
            'cost_price' => '400.00', 'stock_quantity' => 10, 'created_at' => $now]);
        DB::table('orders')->insert(['id' => $this->order, 'order_number' => '200', 'customer_name' => 'Karim', 'customer_phone' => '8801711000000',
            'status' => 'pending', 'subtotal' => '1500.00', 'shipping_cost' => '60.00', 'total' => '1560.00', 'created_at' => $now, 'metadata' => '{}',
            'reship_count' => 0, 'previous_consignments' => '[]', 'is_deleted' => 0]);
        DB::table('order_items')->insert(['id' => 'f6666666-6666-4666-8666-666666666666', 'order_id' => $this->order, 'product_id' => $this->product,
            'product_name' => 'Joint Fix', 'product_price' => '1500.00', 'quantity' => 1, 'total' => '1500.00']);
    }

    private function rpc(string $fn, array $args, ?string $uid, string $role = 'authenticated')
    {
        $h = ['Authorization' => 'Bearer '.Jwt::encode(['role' => $role, 'sub' => $uid, 'exp' => time() + 600]), 'apikey' => 'x'];

        return $this->postJson("/rest/v1/rpc/$fn", $args, $h);
    }

    private function ok($res): array
    {
        $this->assertSame(200, $res->status(), $res->getContent());

        return $res->json();
    }

    public function test_status_change_requires_lock_then_follows_transition_rules_and_audits(): void
    {
        $this->rpc('change_order_status', ['_order_id' => $this->order, '_new_status' => 'confirmed'], $this->staff)
            ->assertStatus(400)->assertJsonFragment(['message' => 'This order is currently being handled by another staff member. You can view it, but cannot edit it.']);

        $lock = $this->rpc('claim_order_lock', ['_order_id' => $this->order], $this->staff)->assertOk()->json();
        $this->assertTrue($lock['ok']);
        $this->assertSame('rina', $lock['locked_by_name']);

        $r = $this->rpc('change_order_status', ['_order_id' => $this->order, '_new_status' => 'confirmed'], $this->staff)->assertOk()->json();
        $this->assertSame(['ok' => true, 'source' => 'staff', 'status' => 'confirmed', 'old_status' => 'pending'], $r);
        $this->assertSame(['ok', 'source', 'status', 'old_status'], array_keys($r));  // jsonb key order
        $audit = DB::table('order_audit_history')->where('order_id', $this->order)->where('field', 'status')->first();
        $this->assertSame(['pending', 'confirmed', 'staff', 'rina'], [$audit->old_value, $audit->new_value, $audit->source, $audit->actor_name]);
        $this->assertNotNull(DB::table('orders')->where('id', $this->order)->value('status_changed_at'));

        $this->rpc('change_order_status', ['_order_id' => $this->order, '_new_status' => 'delivered'], $this->staff)
            ->assertStatus(400)->assertJson(['code' => 'P0001', 'message' => 'Cannot move order from confirmed to delivered']);
    }

    public function test_anon_cannot_execute_staff_functions(): void
    {
        $this->postJson('/rest/v1/rpc/change_order_status', ['_order_id' => $this->order, '_new_status' => 'confirmed'])
            ->assertStatus(401)->assertJson(['code' => '42501', 'message' => 'permission denied for function change_order_status']);
        $this->postJson('/rest/v1/rpc/nope_fn', [])->assertStatus(404)->assertJson(['code' => 'PGRST202']);
        $this->assertSame('"01711000000"', $this->postJson('/rest/v1/rpc/bd_phone_norm', ['p' => '+880 1711-000000'])->assertOk()->getContent());
    }

    public function test_modify_items_moves_stock_and_reprices(): void
    {
        $this->rpc('claim_order_lock', ['_order_id' => $this->order], $this->staff)->assertOk();
        $r = $this->ok($this->rpc('modify_order_items', ['_order_id' => $this->order, '_add' => [['product_id' => $this->product, 'quantity' => 2]]], $this->staff));
        $this->assertSame(2, $r['items']);                // rows: the original line + the added line
        $this->assertSame(2, DB::table('order_items')->where('order_id', $this->order)->count());
        $this->assertSame(8, (int) DB::table('products')->where('id', $this->product)->value('stock_quantity'));
        $this->assertSame(4560, $r['total']);           // 3 × 1500 + 60
        $this->assertSame(4500, $r['subtotal']);
        $this->rpc('modify_order_items', ['_order_id' => $this->order, '_add' => [['product_id' => $this->product, 'quantity' => 50]]], $this->staff)
            ->assertStatus(400)->assertJsonFragment(['message' => 'Not enough stock for "Joint Fix" (available: 8, requested: 50)']);
    }

    public function test_create_manual_order_end_to_end(): void
    {
        // sequences are non-transactional (like Postgres): read where it is instead of resetting it
        $next = str_pad((string) (DB::selectOne('SELECT NEXTVAL(order_number_seq) AS n')->n + 1), 2, '0', STR_PAD_LEFT); // next_order_number() pads 1-9
        $r = $this->ok($this->rpc('create_manual_order', [
            '_customer' => ['name' => 'Salma', 'phone' => '01812345678', 'address' => 'House 1, Road 2, Mirpur', 'shipping_zone' => 'inside_dhaka'],
            '_items' => [['product_id' => $this->product, 'quantity' => 2]],
            '_attribution' => ['utm_source' => 'facebook', 'evil_column' => 'x'],
            '_client_ref' => 'ref-1',
        ], $this->staff));
        $this->assertTrue($r['ok']);
        $this->assertSame($next, $r['order_number']);
        $this->assertTrue($r['new_customer']);
        $this->assertSame(3060, $r['total']);              // 2 × 1500 + 60 inside Dhaka
        $o = DB::table('orders')->where('id', $r['order_id'])->first();
        $this->assertSame(['confirmed', '8801812345678', 'facebook', null], [$o->status, $o->customer_phone, $o->utm_source, $o->locked_by]);
        $this->assertSame(8, (int) DB::table('products')->where('id', $this->product)->value('stock_quantity'));
        // same client_ref again -> duplicate, no second order
        $d = $this->rpc('create_manual_order', ['_customer' => ['name' => 'Salma'], '_items' => [], '_client_ref' => 'ref-1'], $this->staff)->json();
        $this->assertSame(['ok' => true, 'order_id' => $r['order_id'], 'duplicate' => true, 'order_number' => $next], $d);
    }

    public function test_trash_then_permanent_delete_by_super_admin_only(): void
    {
        $this->rpc('set_orders_trashed', ['_order_ids' => [$this->order], '_trashed' => true, '_reason' => 'test cleanup'], $this->staff)
            ->assertOk()->assertJson(['ok' => true, 'count' => 1]);
        $this->rpc('permanent_delete_orders', ['_order_ids' => [$this->order], '_reason' => 'test cleanup'], $this->staff)
            ->assertStatus(400)->assertJsonFragment(['message' => 'Only a Super Admin can permanently delete orders']);
        $this->rpc('permanent_delete_orders', ['_order_ids' => [$this->order], '_reason' => 'test cleanup'], $this->boss)
            ->assertOk()->assertJson(['ok' => true, 'deleted' => 1]);
        $this->assertFalse(DB::table('orders')->where('id', $this->order)->exists());
        $this->assertSame(0, DB::table('order_items')->where('order_id', $this->order)->count());   // FK cascade
        $snap = json_decode(DB::table('order_deletion_log')->where('order_id', $this->order)->value('snapshot'), true);
        $this->assertSame('200', $snap['order']['order_number']);
        $this->assertCount(1, $snap['items']);
    }

    public function test_advance_payment_and_cod(): void
    {
        $this->rpc('claim_order_lock', ['_order_id' => $this->order], $this->staff);
        $r = $this->ok($this->rpc('confirm_advance_payment', ['_order_id' => $this->order, '_amount' => 200, '_method' => 'bKash'], $this->staff));
        $this->assertSame(['ok' => true, 'cod' => 1360, 'amount' => 200, 'status' => 'confirmed', 'old_status' => 'pending', 'already_paid' => false], $r);
        $a = DB::table('order_audit_history')->where('order_id', $this->order)->where('field', 'advance_payment')->first();
        $this->assertSame(['not_required', 'paid 200 via bKash', 'payment_staff'], [$a->old_value, $a->new_value, $a->source]); // column default
        $st = DB::table('order_audit_history')->where('order_id', $this->order)->where('field', 'status')->first();
        $this->assertSame(['payment_staff', 'Advance payment confirmed'], [$st->source, $st->reason]);
    }

    public function test_public_readers(): void
    {
        DB::table('site_settings')->insert(['id' => 'a7777777-7777-4777-8777-777777777777', 'key' => 'meta_tracking_config', 'value' => '{"pixel_id":"123","browser_pixel_enabled":true}', 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $r = $this->postJson('/rest/v1/rpc/get_public_tracking_config', [])->assertOk()->json();
        $this->assertSame('123', $r['meta']['pixel_id']);
        $this->assertTrue($r['meta']['browser_pixel_enabled']);
        $this->assertNull($r['google']);
        $this->postJson('/rest/v1/rpc/get_order_for_customer', ['_order_number' => '200', '_phone' => '01711000000'])->assertStatus(401);
        $x = $this->rpc('get_order_for_customer', ['_order_number' => '200', '_phone' => '01711000000'], null, 'service_role')->assertOk()->json();
        $this->assertSame(1560, $x['total']);
        $this->assertSame('Joint Fix', $x['items'][0]['product_name']);
    }
}
