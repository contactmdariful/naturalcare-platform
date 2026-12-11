<?php

namespace Tests\Feature\Edge;

use App\Edge\Registry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class EdgeTestCase extends TestCase
{
    use DatabaseTransactions;

    protected string $product = 'c3333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();
        $now = gmdate('Y-m-d H:i:s');
        DB::table('products')->insert(['id' => $this->product, 'name' => 'জয়েন্ট ফিক্স', 'name_en' => 'Joint Fix', 'slug' => 'joint-fix', 'is_active' => 1, 'price' => '1500.00',
            'compare_price' => '2000.00', 'cost_price' => '400.00', 'stock_quantity' => 10, 'free_shipping' => 0, 'created_at' => $now]);
        DB::table('site_settings')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'key' => 'shipping_rates', 'value' => json_encode(['inside_dhaka' => 60, 'outside_dhaka' => 120])]);
    }

    protected function setting(string $key, array $value): void
    {
        DB::table('site_settings')->where('key', $key)->delete();
        DB::table('site_settings')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'key' => $key, 'value' => json_encode($value)]);
    }

    protected function fn(string $name, array $body, array $headers = [], string $method = 'POST')
    {
        return $this->call($method, "/functions/v1/$name", [], [], [], $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json']), json_encode($body));
    }

    protected function service(): array
    {
        return ['Authorization' => 'Bearer '.Registry::serviceToken()];
    }
}
