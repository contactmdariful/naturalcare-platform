<?php

namespace Tests\Feature;

use App\Supa\Jwt;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Two staff members + a manager working on the same order: auto-lock, auto-assign, notes, force unlock. */
class StaffCollaborationTest extends TestCase
{
    use DatabaseTransactions;

    private string $a = 'a1111111-1111-4111-8111-111111111111';
    private string $b = 'a2222222-2222-4222-8222-222222222222';
    private string $boss = 'b2222222-2222-4222-8222-222222222222';
    private string $order = 'd4444444-4444-4444-8444-444444444444';

    protected function setUp(): void
    {
        parent::setUp();
        $now = gmdate('Y-m-d H:i:s');
        DB::table('users')->insert([
            ['id' => $this->a, 'email' => 'rina@shop', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now],
            ['id' => $this->b, 'email' => 'karim@shop', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now],
            ['id' => $this->boss, 'email' => 'boss@shop', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('user_roles')->insert([
            ['id' => 'e5555555-5555-4555-8555-555555555551', 'user_id' => $this->a, 'role' => 'staff'],
            ['id' => 'e5555555-5555-4555-8555-555555555553', 'user_id' => $this->b, 'role' => 'staff'],
            ['id' => 'e5555555-5555-4555-8555-555555555552', 'user_id' => $this->boss, 'role' => 'super_admin'],
        ]);
        DB::table('orders')->insert(['id' => $this->order, 'order_number' => '300', 'customer_name' => 'Karim', 'customer_phone' => '8801711000000',
            'status' => 'pending', 'subtotal' => '1500.00', 'shipping_cost' => '60.00', 'total' => '1560.00', 'created_at' => $now, 'metadata' => '{}',
            'reship_count' => 0, 'previous_consignments' => '[]', 'is_deleted' => 0]);
    }

    private function h(string $uid): array
    {
        return ['Authorization' => 'Bearer '.Jwt::encode(['role' => 'authenticated', 'sub' => $uid, 'exp' => time() + 600]), 'apikey' => 'x', 'Prefer' => 'return=representation'];
    }

    private function rpc(string $fn, array $args, string $uid)
    {
        $this->flushHeaders();

        return $this->postJson("/rest/v1/rpc/$fn", $args, $this->h($uid));
    }

    private function row(): object
    {
        return DB::table('orders')->where('id', $this->order)->first();
    }

    public function test_auto_lock_assign_blocks_other_staff_and_notes_track_authors(): void
    {
        // A opens the order: lock + auto-assign
        $r = $this->rpc('claim_order_lock', ['_order_id' => $this->order], $this->a)->assertOk()->json();
        $this->assertTrue($r['ok']);
        $o = $this->row();
        $this->assertSame([$this->a, 'rina', $this->a, 'rina'], [$o->locked_by, $o->locked_by_name, $o->assigned_to, $o->assigned_to_name]);
        $this->assertNotNull($o->lock_started_at);

        // B is told who holds it, and cannot edit or add notes meanwhile
        $r = $this->rpc('claim_order_lock', ['_order_id' => $this->order], $this->b)->assertOk()->json();
        $this->assertFalse($r['ok']);
        $this->assertSame('locked', $r['reason']);
        $this->assertSame('rina', $r['locked_by_name']);
        $this->assertSame($this->a, $this->row()->assigned_to);  // B's failed attempt does not steal the assignment

        $this->flushHeaders();
        $res = $this->patchJson('/rest/v1/orders?id=eq.'.$this->order, ['customer_name' => 'Hacked'], $this->h($this->b));
        $this->assertGreaterThanOrEqual(400, $res->status(), $res->getContent());
        $this->assertSame('Karim', $this->row()->customer_name);

        $this->flushHeaders();
        $res = $this->postJson('/rest/v1/order_notes', ['order_id' => $this->order, 'note' => 'sneaky', 'note_type' => 'internal'], $this->h($this->b));
        $this->assertGreaterThanOrEqual(400, $res->status(), $res->getContent());
        $this->assertSame(0, DB::table('order_notes')->where('order_id', $this->order)->count());

        // A adds notes: author and time are stamped by the server, spoofing is ignored
        $this->flushHeaders();
        $this->postJson('/rest/v1/order_notes', ['order_id' => $this->order, 'note' => 'Customer will pay on delivery', 'note_type' => 'internal',
            'author_name' => 'Boss', 'created_by' => $this->boss, 'created_at' => '2020-01-01T00:00:00Z'], $this->h($this->a))->assertStatus(201);
        DB::table('order_notes')->where('order_id', $this->order)->update(['created_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->flushHeaders();
        $this->postJson('/rest/v1/order_notes', ['order_id' => $this->order, 'note' => 'Call back at 5pm', 'note_type' => 'internal'], $this->h($this->a))->assertStatus(201);
        $notes = DB::table('order_notes')->where('order_id', $this->order)->orderByDesc('created_at')->get();
        $this->assertCount(2, $notes);
        $this->assertSame('Call back at 5pm', $notes[0]->note);  // latest first
        foreach ($notes as $n) {
            $this->assertSame([$this->a, 'rina'], [$n->created_by, $n->author_name]);
            $this->assertGreaterThan('2024-01-01', substr((string) $n->created_at, 0, 10));
        }

        // notes are append-only for everyone using the app
        $this->flushHeaders();
        $this->assertGreaterThanOrEqual(400, $this->patchJson('/rest/v1/order_notes?id=eq.'.$notes[0]->id, ['note' => 'edited'], $this->h($this->a))->status());
        $this->flushHeaders();
        $this->assertGreaterThanOrEqual(400, $this->deleteJson('/rest/v1/order_notes?id=eq.'.$notes[0]->id, [], $this->h($this->a))->status());
        $this->assertSame(2, DB::table('order_notes')->where('order_id', $this->order)->count());

        // heartbeat: holder ok, others refused
        $this->assertTrue($this->rpc('order_lock_heartbeat', ['_order_id' => $this->order], $this->a)->assertOk()->json()['ok']);
        $hb = $this->rpc('order_lock_heartbeat', ['_order_id' => $this->order], $this->b)->assertOk()->json();
        $this->assertSame(['ok' => false, 'reason' => 'not_holder'], $hb);

        // a non-holder cannot release it
        $this->assertGreaterThanOrEqual(400, $this->rpc('release_order_lock', ['_order_id' => $this->order], $this->b)->status());
        $this->assertSame($this->a, $this->row()->locked_by);

        // A finishes: released, assignment stays with A; B can now take over and becomes the assignee
        $this->assertTrue($this->rpc('release_order_lock', ['_order_id' => $this->order], $this->a)->assertOk()->json()['ok']);
        $o = $this->row();
        $this->assertNull($o->locked_by);
        $this->assertSame('rina', $o->assigned_to_name);
        $r = $this->rpc('claim_order_lock', ['_order_id' => $this->order], $this->b)->assertOk()->json();
        $this->assertTrue($r['ok']);
        $this->assertSame(['karim', $this->b], [$this->row()->assigned_to_name, $this->row()->assigned_to]);

        // abandoned session: lock older than 5 minutes lets the other staff continue, and the old holder is told it expired
        DB::table('orders')->where('id', $this->order)->update(['locked_at' => gmdate('Y-m-d H:i:s', time() - 400)]);
        $hb = $this->rpc('order_lock_heartbeat', ['_order_id' => $this->order], $this->b)->assertOk()->json();
        $this->assertSame('expired', $hb['reason']);
        $this->assertTrue($this->rpc('claim_order_lock', ['_order_id' => $this->order], $this->a)->assertOk()->json()['ok']);
        $this->assertSame($this->a, $this->row()->locked_by);

        // force unlock: staff cannot; a manager needs a reason, and it is audited
        $this->assertGreaterThanOrEqual(400, $this->rpc('claim_order_lock_reason', ['_order_id' => $this->order, '_force' => true, '_reason' => 'urgent'], $this->b)->status());
        $this->assertGreaterThanOrEqual(400, $this->rpc('claim_order_lock_reason', ['_order_id' => $this->order, '_force' => true, '_reason' => ''], $this->boss)->status());
        $this->assertTrue($this->rpc('claim_order_lock_reason', ['_order_id' => $this->order, '_force' => true, '_reason' => 'Staff left for the day'], $this->boss)->assertOk()->json()['ok']);
        $this->assertSame($this->boss, $this->row()->locked_by);
        $this->assertTrue(DB::table('order_audit_history')->where('order_id', $this->order)->where('source', 'force_unlock')->exists());

        // the audit trail shows who locked / was assigned and when
        $fields = DB::table('order_audit_history')->where('order_id', $this->order)->pluck('field')->all();
        $this->assertContains('lock', $fields);
        $this->assertContains('assigned_to', $fields);
        $this->assertSame(0, DB::table('order_audit_history')->where('order_id', $this->order)->whereNull('actor_name')->count());
    }

    public function test_manual_assignment_by_manager_and_assignable_staff_list(): void
    {
        $list = $this->rpc('list_assignable_staff', [], $this->boss)->assertOk()->json();
        $ids = array_column($list, 'user_id');
        $this->assertContains($this->a, $ids);
        $this->assertContains($this->b, $ids);
        $this->assertTrue($this->rpc('claim_order_lock', ['_order_id' => $this->order], $this->boss)->assertOk()->json()['ok']);
        $this->assertTrue($this->rpc('assign_order', ['_order_id' => $this->order, '_user_id' => $this->b], $this->boss)->assertOk()->status() === 200);
        $this->assertSame([$this->b, 'karim'], [$this->row()->assigned_to, $this->row()->assigned_to_name]);
    }
}
