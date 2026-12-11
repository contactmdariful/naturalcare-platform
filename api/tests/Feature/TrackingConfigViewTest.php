<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrackingConfigViewTest extends TestCase
{
    use DatabaseTransactions;

    public function test_tracking_config_public_view_exposes_only_the_public_pixel_settings(): void
    {
        DB::table('site_settings')->where('key', 'meta_tracking_config')->delete();
        DB::table('site_settings')->insert(['id' => (string) Str::uuid(), 'key' => 'meta_tracking_config',
            'value' => json_encode(['pixel_id' => '999', 'browser_pixel_enabled' => true, 'server_capi_enabled' => true, 'capi_access_token' => 'SECRET-TOKEN'])]);
        $h = ['apikey' => 'x', 'Accept' => 'application/vnd.pgrst.object+json'];
        $r = $this->getJson('/rest/v1/tracking_config_public?select=config', $h)->assertOk();
        $this->assertSame('999', $r->json('config.meta.pixel_id'));
        $this->assertStringNotContainsString('SECRET-TOKEN', $r->getContent());
        $list = $this->getJson('/rest/v1/tracking_config_public?select=config', ['apikey' => 'x'])->assertOk()->json();
        $this->assertCount(1, $list);
    }
}
