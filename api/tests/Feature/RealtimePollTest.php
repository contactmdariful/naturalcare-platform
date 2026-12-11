<?php

namespace Tests\Feature;

use App\Edge\Registry;
use App\Supa\Jwt;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RealtimePollTest extends TestCase
{
    use DatabaseTransactions;

    private function poll(array $body, ?string $token = null)
    {
        $token ??= Registry::serviceToken();

        return $this->call('POST', '/realtime/v1/poll', [], [], [], $this->transformHeadersToServerVars(['Authorization' => 'Bearer '.$token, 'apikey' => 'x', 'Content-Type' => 'application/json', 'Accept' => 'application/json']), json_encode($body));
    }

    private function order(string $id, string $created, string $updated): void
    {
        DB::table('orders')->insert(['id' => $id, 'order_number' => 'rt'.substr($id, 0, 6), 'customer_name' => 'K', 'customer_phone' => '8801711000001', 'status' => 'pending', 'subtotal' => '10.00',
            'shipping_cost' => '0.00', 'total' => '10.00', 'created_at' => $created, 'updated_at' => $updated, 'metadata' => '{}', 'reship_count' => 0, 'previous_consignments' => '[]', 'is_deleted' => 0]);
    }

    public function test_poll_reports_inserts_and_updates_filters_and_respects_rls(): void
    {
        $init = $this->poll(['subs' => [['id' => 1, 'table' => 'orders', 'event' => '*', 'since' => null]]])->assertOk()->json();
        $this->assertSame([], $init['events']);
        $this->assertArrayHasKey('now', $init);
        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 30);

        $a = 'e1111111-1111-4111-8111-111111111111';
        $b = 'e2222222-2222-4222-8222-222222222222';
        $now = gmdate('Y-m-d H:i:s');
        $this->order($a, $now, $now);                                   // fresh insert
        $this->order($b, gmdate('Y-m-d H:i:s', time() - 7200), $now);  // old row updated just now

        $subs = [['id' => 1, 'table' => 'orders', 'event' => 'INSERT'], ['id' => 2, 'table' => 'orders', 'event' => 'UPDATE'],
            ['id' => 3, 'table' => 'orders', 'event' => '*', 'filter' => "id=eq.$b"], ['id' => 4, 'table' => 'secrets', 'event' => '*']];
        $subs = array_map(fn ($s) => $s + ['since' => $since], $subs);
        $r = $this->poll(['subs' => $subs])->assertOk()->json();
        $got = array_map(fn ($e) => $e['sub'].':'.$e['type'].':'.$e['record']['id'], $r['events']);
        sort($got);
        $this->assertSame(["1:INSERT:$a", "2:UPDATE:$b", "3:UPDATE:$b"], $got);
        $this->assertArrayHasKey('now', $r);

        // anon cannot read orders, so it sees nothing
        $anon = Jwt::encode(['role' => 'anon', 'exp' => time() + 600]);
        $this->assertSame([], $this->poll(['subs' => $subs], $anon)->assertOk()->json()['events']);
    }
}
