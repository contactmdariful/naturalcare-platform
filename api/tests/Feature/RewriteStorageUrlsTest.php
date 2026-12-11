<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RewriteStorageUrlsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_rewrites_signed_and_public_urls_idempotently(): void
    {
        $id = 'f1111111-1111-4111-8111-111111111111';
        $a = 'https://jwudzxastqtmigrymovr.supabase.co/storage/v1/object/sign/product-images/a-1.webp?token=eyJhbGciOi.eyJ1cmwi.sig-_x';
        $b = 'https://jwudzxastqtmigrymovr.supabase.co/storage/v1/object/public/branding/logo.png';
        DB::table('orders')->insert(['id' => $id, 'order_number' => 'rw'.substr($id, 0, 6), 'customer_name' => 'K', 'customer_phone' => '8801711000001', 'status' => 'pending', 'subtotal' => '10.00',
            'shipping_cost' => '0.00', 'total' => '10.00', 'metadata' => json_encode(['a' => $a, 'b' => $b, 'keep' => 'https://example.com/x.png']), 'reship_count' => 0, 'previous_consignments' => '[]', 'is_deleted' => 0]);

        $this->artisan('storage:rewrite-urls', ['--base' => 'https://naturalcareltd.com/api', '--dry-run' => true])->assertSuccessful();
        $this->assertStringContainsString('supabase.co', DB::table('orders')->where('id', $id)->value('metadata'));

        $this->artisan('storage:rewrite-urls', ['--base' => 'https://naturalcareltd.com/api'])->assertSuccessful();
        $raw = DB::table('orders')->where('id', $id)->value('metadata');
        $this->assertStringNotContainsString('supabase.co', $raw);
        $m = json_decode($raw, true);
        $this->assertSame('https://naturalcareltd.com/api/storage/v1/object/public/product-images/a-1.webp', $m['a']);
        $this->assertSame('https://naturalcareltd.com/api/storage/v1/object/public/branding/logo.png', $m['b']);
        $this->assertSame('https://example.com/x.png', $m['keep']);

        $this->artisan('storage:rewrite-urls', ['--base' => 'https://naturalcareltd.com/api'])->expectsOutputToContain('0 row(s)')->assertSuccessful();
        $this->artisan('storage:rewrite-urls', ['--base' => 'http://bad'])->assertFailed();
    }
}
