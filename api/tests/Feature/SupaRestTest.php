<?php

namespace Tests\Feature;

use App\Supa\Jwt;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Behavioural tests for the PostgREST-compatible layer against real MariaDB
 * (CI service container). Each case encodes something the frontend relies on.
 */
class SupaRestTest extends TestCase
{
    use DatabaseTransactions;

    private string $staffId = '11111111-1111-4111-8111-111111111111';

    private string $productId = '22222222-2222-4222-8222-222222222222';

    private string $hiddenProductId = '33333333-3333-4333-8333-333333333333';

    private string $orderId = '44444444-4444-4444-8444-444444444444';

    protected function setUp(): void
    {
        parent::setUp();
        $now = '2026-12-07 12:12:21.926960';
        DB::table('users')->insert(['id' => $this->staffId, 'email' => 'staff@test', 'password' => password_hash('pw', PASSWORD_BCRYPT), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('user_roles')->insert(['id' => '55555555-5555-4555-8555-555555555555', 'user_id' => $this->staffId, 'role' => 'staff']);
        DB::table('products')->insert([
            ['id' => $this->productId, 'name_en' => 'Visible', 'slug' => 'visible', 'is_active' => 1, 'price' => '2250.00', 'created_at' => $now],
            ['id' => $this->hiddenProductId, 'name_en' => 'Hidden', 'slug' => 'hidden', 'is_active' => 1, 'price' => '10.50', 'created_at' => $now],
        ]);
        DB::table('landing_pages')->insert(['id' => '66666666-6666-4666-8666-666666666666', 'slug' => 'lp', 'title' => 'LP', 'product_id' => $this->productId, 'is_active' => 1, 'status' => 'published']);
        DB::table('orders')->insert(['id' => $this->orderId, 'order_number' => '100', 'customer_name' => 'A', 'customer_phone' => '017', 'status' => 'pending', 'total' => '2250.00', 'created_at' => $now, 'metadata' => '{}']);
        DB::table('order_items')->insert([
            ['id' => '77777777-7777-4777-8777-777777777777', 'order_id' => $this->orderId, 'product_name' => 'Visible', 'quantity' => 2, 'product_id' => $this->productId],
            ['id' => '88888888-8888-4888-8888-888888888888', 'order_id' => $this->orderId, 'product_name' => 'Other', 'quantity' => 1, 'product_id' => null],
        ]);
    }

    private function token(string $role, ?string $uid = null): string
    {
        return Jwt::encode(['role' => $role, 'sub' => $uid, 'aud' => 'authenticated', 'exp' => time() + 600]);
    }

    private function as(string $role, ?string $uid = null): array
    {
        return ['Authorization' => 'Bearer '.$this->token($role, $uid), 'apikey' => 'x'];
    }

    public function test_anon_sees_only_published_landing_products_with_postgrest_types(): void
    {
        $r = $this->get('/rest/v1/products?select=id,name_en,price,is_active,created_at&order=name_en.asc');
        $r->assertOk();
        $rows = $r->json();
        $this->assertCount(1, $rows);
        $this->assertSame($this->productId, $rows[0]['id']);
        $this->assertSame(2250, $rows[0]['price']);           // number, not "2250.00"
        $this->assertTrue($rows[0]['is_active']);              // bool, not 1
        $this->assertSame('2026-12-07T12:12:21.92696+00:00', $rows[0]['created_at']);
    }

    public function test_anon_cannot_read_orders_but_staff_can_with_embeds_and_count(): void
    {
        $this->get('/rest/v1/orders?select=*')->assertOk()->assertExactJson([]);

        $r = $this->get('/rest/v1/orders?select=id,order_items(product_name,quantity),metadata&id=eq.'.$this->orderId,
            $this->as('authenticated', $this->staffId) + ['Prefer' => 'count=exact']);
        $r->assertOk();
        $this->assertSame('0-0/1', $r->headers->get('Content-Range'));
        $o = $r->json()[0];
        $this->assertCount(2, $o['order_items']);
        $this->assertSame([], (array) $o['metadata']);
        $this->assertStringStartsWith('[{"id":"'.$this->orderId.'","order_items":', $r->getContent()); // key order = select order
        $this->assertStringContainsString('"metadata":{}', $r->getContent()); // {} stays an object
    }

    public function test_many_to_one_alias_embed_and_inner_join(): void
    {
        $h = $this->as('authenticated', $this->staffId);
        $r = $this->get('/rest/v1/order_items?select=product_name,products:product_id(name_en)&order=product_name.asc', $h)->json();
        $this->assertSame(['name_en' => 'Visible'], $r[1]['products']);
        $this->assertNull($r[0]['products']);

        $r = $this->get('/rest/v1/order_items?select=product_name,products!inner(name_en)', $h)->json();
        $this->assertCount(1, $r);
    }

    public function test_filters_or_in_is_and_postgres_null_ordering(): void
    {
        $h = $this->as('authenticated', $this->staffId);
        $r = $this->get('/rest/v1/order_items?select=product_name&order=product_id.asc', $h)->json();
        $this->assertSame('Other', $r[1]['product_name']);       // NULL last on ASC (Postgres)
        $r = $this->get('/rest/v1/order_items?select=product_name&order=product_id.desc', $h)->json();
        $this->assertSame('Other', $r[0]['product_name']);       // NULL first on DESC

        $r = $this->get('/rest/v1/order_items?select=product_name&or=(quantity.gt.1,product_id.is.null)&order=product_name', $h)->json();
        $this->assertCount(2, $r);
        $r = $this->get('/rest/v1/order_items?select=product_name&product_name=in.(Other,"x,y")', $h)->json();
        $this->assertSame([['product_name' => 'Other']], $r);
        $r = $this->get('/rest/v1/order_items?select=product_name&quantity=gte.1&quantity=lte.1', $h)->json();
        $this->assertCount(1, $r);                                 // repeated keys both apply
        $r = $this->get('/rest/v1/order_items?select=product_name&product_name=eq.other', $h)->json();
        $this->assertCount(0, $r);                                 // eq is case-sensitive like Postgres
        $r = $this->get('/rest/v1/order_items?select=product_name&product_name=ilike.*THER*', $h)->json();
        $this->assertCount(1, $r);
    }

    public function test_single_object_and_406(): void
    {
        $h = $this->as('authenticated', $this->staffId) + ['Accept' => 'application/vnd.pgrst.object+json'];
        $this->get('/rest/v1/orders?select=id&id=eq.'.$this->orderId, $h)->assertOk()->assertJson(['id' => $this->orderId]);
        $this->get('/rest/v1/order_items?select=id', $h)->assertStatus(406)->assertJson(['code' => 'PGRST116']);
    }

    public function test_unknown_table_column_and_bad_uuid_errors_match_postgrest(): void
    {
        $this->get('/rest/v1/reviews?select=*')->assertStatus(404)->assertJson(['code' => 'PGRST205']);
        $this->get('/rest/v1/products?select=nope')->assertStatus(400)->assertJson(['code' => '42703']);
        $this->get('/rest/v1/products?id=eq.not-a-uuid')->assertStatus(400)->assertJson(['code' => '22P02']);
    }

    public function test_anon_insert_is_denied_by_rls(): void
    {
        $this->postJson('/rest/v1/customers', ['name' => 'x', 'phone' => '1'])->assertStatus(403)->assertJson(['code' => '42501']);
    }

    public function test_staff_insert_applies_postgres_defaults_and_returns_representation(): void
    {
        $r = $this->postJson('/rest/v1/order_notes?select=id,note,note_type,created_at', ['order_id' => $this->orderId, 'note' => 'hi', 'note_type' => 'internal'],
            $this->as('authenticated', $this->staffId) + ['Prefer' => 'return=representation']);
        // order_notes_validate requires the staff member to hold the order's edit lock
        $r->assertStatus(400)->assertJsonFragment(['message' => 'This order is currently being handled by another staff member. You can view it, but cannot edit it.']);

        DB::table('orders')->where('id', $this->orderId)->update(['locked_by' => $this->staffId, 'locked_at' => gmdate('Y-m-d H:i:s')]);
        $r = $this->postJson('/rest/v1/order_notes?select=id,note,created_by,author_name', ['order_id' => $this->orderId, 'note' => 'hi', 'note_type' => 'internal'],
            $this->as('authenticated', $this->staffId) + ['Prefer' => 'return=representation']);
        $r->assertStatus(201);
        $row = $r->json()[0];
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $row['id']);   // gen_random_uuid()
        $this->assertSame($this->staffId, $row['created_by']);
        $this->assertSame('staff', $row['author_name']);                         // staff_display_name falls back to email local part
    }

    public function test_order_insert_by_service_assigns_number_from_sequence(): void
    {
        $next = str_pad((string) (DB::selectOne('SELECT NEXTVAL(order_number_seq) AS n')->n + 1), 2, '0', STR_PAD_LEFT); // next_order_number() pads 1-9
        $r = $this->postJson('/rest/v1/orders?select=order_number,legacy_order_number,status,payment_status', ['customer_name' => 'B', 'customer_phone' => '018', 'order_number' => 'NC-1'],
            $this->as('service_role') + ['Prefer' => 'return=representation']);
        $r->assertStatus(201);
        $this->assertSame(['order_number' => $next, 'legacy_order_number' => 'NC-1', 'status' => 'pending', 'payment_status' => 'unpaid'], $r->json()[0]);
    }

    public function test_client_cannot_delete_orders_no_grant(): void
    {
        $this->delete('/rest/v1/orders?id=eq.'.$this->orderId, [], $this->as('authenticated', $this->staffId))
            ->assertStatus(403)->assertJson(['code' => '42501', 'message' => 'permission denied for table orders']);
    }

    public function test_upsert_merge_duplicates(): void
    {
        $h = $this->as('authenticated', $this->staffId) + ['Prefer' => 'resolution=merge-duplicates,return=representation'];
        $r = $this->postJson('/rest/v1/site_settings?on_conflict=key&select=key,value', ['key' => 'k1', 'value' => ['a' => 1]], $h);
        $r->assertStatus(201);
        $r = $this->postJson('/rest/v1/site_settings?on_conflict=key&select=key,value', ['key' => 'k1', 'value' => ['a' => 2]], $h);
        $this->assertSame([['key' => 'k1', 'value' => ['a' => 2]]], $r->json());
        $this->assertSame(1, DB::table('site_settings')->where('key', 'k1')->count());
    }
}
