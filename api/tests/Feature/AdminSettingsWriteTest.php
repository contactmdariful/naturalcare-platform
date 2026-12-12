<?php

namespace Tests\Feature;

use App\Supa\Jwt;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The admin Settings pages write site_settings / footer_settings through the REST layer exactly like this. */
class AdminSettingsWriteTest extends TestCase
{
    use DatabaseTransactions;

    private string $boss = 'b2222222-2222-4222-8222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        $now = gmdate('Y-m-d H:i:s');
        DB::table('users')->insert(['id' => $this->boss, 'email' => 'boss@shop', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('user_roles')->insert(['id' => 'e5555555-5555-4555-8555-555555555552', 'user_id' => $this->boss, 'role' => 'super_admin']);
    }

    private function h(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::encode(['role' => 'authenticated', 'sub' => $this->boss, 'exp' => time() + 600]), 'apikey' => 'x'];
    }

    public function test_whatsapp_widget_can_be_switched_off_and_the_public_sees_it(): void
    {
        // first save: row does not exist → insert
        $this->flushHeaders();
        $this->postJson('/rest/v1/site_settings', ['key' => 'whatsapp_widget_config', 'value' => ['enabled' => true, 'auto_open_delay' => 0]], $this->h() + ['Prefer' => 'return=minimal'])->assertSuccessful();
        // switch off: update by key
        $this->flushHeaders();
        $this->patchJson('/rest/v1/site_settings?key=eq.whatsapp_widget_config', ['value' => ['enabled' => false, 'auto_open_delay' => 0]], $this->h() + ['Prefer' => 'return=minimal'])->assertSuccessful();
        $this->assertSame(false, json_decode(DB::table('site_settings')->where('key', 'whatsapp_widget_config')->value('value'), true)['enabled']);
        // anonymous visitor reads it
        $this->flushHeaders();
        $r = $this->getJson('/rest/v1/site_settings?select=value&key=eq.whatsapp_widget_config', ['apikey' => 'x', 'Accept' => 'application/vnd.pgrst.object+json'])->assertOk()->json();
        $this->assertSame(false, $r['value']['enabled']);
    }

    public function test_footer_settings_whatsapp_number_update(): void
    {
        DB::table('footer_settings')->insert(['id' => 'f1111111-1111-4111-8111-111111111111', 'whatsapp_number' => '8801700000000', 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->flushHeaders();
        $this->patchJson('/rest/v1/footer_settings?id=eq.f1111111-1111-4111-8111-111111111111', ['whatsapp_number' => '8801917646269', 'whatsapp_message' => 'hi'], $this->h() + ['Prefer' => 'return=minimal'])->assertSuccessful();
        $this->assertSame('8801917646269', DB::table('footer_settings')->where('id', 'f1111111-1111-4111-8111-111111111111')->value('whatsapp_number'));
    }

    public function test_call_center_config_and_sms_config_upsert(): void
    {
        foreach (['call_center_config' => ['number' => '09606121000', 'enabled' => true], 'sms_config' => ['is_enabled' => true], 'bdcourier_config' => ['api_key' => 'k']] as $key => $val) {
            $this->flushHeaders();
            $this->postJson('/rest/v1/site_settings?on_conflict=key', ['key' => $key, 'value' => $val], $this->h() + ['Prefer' => 'resolution=merge-duplicates,return=minimal'])->assertSuccessful();
            $this->flushHeaders();
            $this->postJson('/rest/v1/site_settings?on_conflict=key', ['key' => $key, 'value' => $val + ['x' => 1]], $this->h() + ['Prefer' => 'resolution=merge-duplicates,return=minimal'])->assertSuccessful();
            $this->assertSame(1, DB::table('site_settings')->where('key', $key)->count());
        }
    }

    public function test_bd_courier_cache_alerts_mappings_tables_and_permanent_delete_work(): void
    {
        $this->flushHeaders();
        $this->postJson('/rest/v1/fraud_check_cache?on_conflict=phone', ['phone' => '8801711000111', 'rating' => 80, 'total_deliveries' => 5, 'successful_deliveries' => 4, 'failed_deliveries' => 1,
            'source' => 'courier', 'courier_data' => ['pathao' => ['success' => 4, 'cancel' => 1, 'total' => 5]], 'cached_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + 3600)],
            $this->h() + ['Prefer' => 'resolution=merge-duplicates,return=minimal'])->assertSuccessful();
        $this->flushHeaders();
        $r = $this->getJson('/rest/v1/fraud_check_cache?select=phone,rating,source,courier_data&phone=eq.8801711000111', $this->h())->assertOk()->json();
        $this->assertSame(80, $r[0]['rating']);
        $this->flushHeaders();
        $this->getJson('/rest/v1/security_alerts?select=*&status=eq.new', $this->h())->assertOk();
        $this->flushHeaders();
        $m = $this->getJson('/rest/v1/tracking_event_mappings?select=*&order=internal_event.asc', $this->h())->assertOk()->json();
        $this->assertNotEmpty($m);
        DB::table('abandoned_checkouts')->insert(['id' => 'ac111111-1111-4111-8111-111111111111', 'visitor_id' => 'v1', 'cart_data' => '{}', 'customer_info' => '{}', 'status' => 'abandoned', 'is_deleted' => 1, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'), 'call_attempt_count' => 0]);
        $this->flushHeaders();
        $this->postJson('/rest/v1/rpc/permanent_delete_abandoned', ['_id' => 'ac111111-1111-4111-8111-111111111111'], $this->h())->assertSuccessful();
        $this->assertSame(0, DB::table('abandoned_checkouts')->where('id', 'ac111111-1111-4111-8111-111111111111')->count());
    }
}
