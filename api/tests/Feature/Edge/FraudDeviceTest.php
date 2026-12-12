<?php

namespace Tests\Feature\Edge;

use Illuminate\Support\Facades\DB;

/** VPN / new phone number / cleared storage: the device (id or fingerprint) is what gets blocked, not the IP. */
class FraudDeviceTest extends EdgeTestCase
{
    private string $dev1 = '8a1d2c3e-4f50-4a61-8b72-93a4b5c6d7e8';

    private string $dev2 = '9b2e3d4f-5061-4b72-9c83-a4b5c6d7e8f9';

    private string $fp = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private int $n = 0;

    private function payload(array $over = []): array
    {
        $this->n++;

        return $over + [
            'name' => 'Karim Uddin', 'phone' => '0171100'.str_pad((string) (1000 + $this->n), 4, '0', STR_PAD_LEFT), 'address' => 'House 12, Road 5, Dhanmondi, Dhaka',
            'district' => 'Dhaka', 'area' => 'Dhanmondi', 'subtotal' => 1500, 'shipping_cost' => 60, 'total' => 1560, 'shipping_zone' => 'inside_dhaka',
            'items' => [['product_id' => $this->product, 'product_name' => 'x', 'product_price' => 1500, 'quantity' => 1]],
            'device_id' => $this->dev1, 'device_fp' => $this->fp, 'idempotency_key' => 'idem-'.$this->n,
            'client_signals' => ['fill_ms' => 30000, 'tz' => 'Asia/Dhaka', 'webdriver' => false],
        ];
    }

    private function place(array $over = [], array $headers = [])
    {
        $this->withServerVariables(['REMOTE_ADDR' => $headers['X-Forwarded-For'] ?? '127.0.0.1']);

        return $this->fn('create-order-secure', $this->payload($over), $headers)->assertOk()->json();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('order_limit_config', ['is_enabled' => true, 'max_orders' => 1, 'time_window_hours' => 24]);
    }

    public function test_same_device_cannot_order_again_with_a_new_phone_even_from_another_ip(): void
    {
        $this->assertTrue($this->place([], ['X-Forwarded-For' => '1.1.1.1'])['success']);
        $r = $this->place([], ['X-Forwarded-For' => '203.0.113.9']);  // VPN: new IP, new phone, different typed name below too
        $this->assertFalse($r['success']);
        $this->assertContains($r['code'], ['ORDER_LIMIT_EXCEEDED', 'DUPLICATE_PENDING_ORDER']);
    }

    public function test_cleared_storage_is_still_caught_by_the_fingerprint_when_the_same_name_comes_with_it(): void
    {
        $this->assertTrue($this->place()['success']);
        // new device id (storage cleared), new phone, new IP, same fingerprint + same name
        $r = $this->place(['device_id' => $this->dev2], ['X-Forwarded-For' => '198.51.100.7']);
        $this->assertFalse($r['success']);
        $this->assertSame('device', $r['matched_by']);
    }

    public function test_fingerprint_alone_does_not_block_a_different_person_with_an_identical_phone_model(): void
    {
        $this->assertTrue($this->place()['success']);
        $r = $this->place(['device_id' => $this->dev2, 'name' => 'Rahim Mia', 'address' => 'Flat 4B, Mirpur 10, Dhaka 1216'], ['X-Forwarded-For' => '198.51.100.7']);
        $this->assertTrue($r['success'], json_encode($r));  // allowed (no OTP: SMS is not enabled in this test)
        $flags = DB::table('orders')->where('id', $r['order_id'])->first();
        $this->assertSame('pending_review', $flags->manual_review_status);  // but flagged for staff: fingerprint seen with another identity
        $this->assertSame($this->fp, $flags->device_fp);
        $signals = json_encode(DB::table('fraud_check_logs')->where('order_id', $r['order_id'])->value('metadata'));
        $this->assertStringContainsString('fingerprint_reuse', $signals);
    }

    public function test_blocked_fingerprint_device_and_expiry(): void
    {
        $blocks = fn (string $type, string $value, ?string $exp = null) => DB::table('blocked_entries')->insert(['id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => $type, 'value' => $value, 'reason' => 'fake order', 'expires_at' => $exp]);
        $blocks('device', 'fp:'.$this->fp);
        $r = $this->place(['device_id' => $this->dev2]);  // brand-new device id, blocked by fingerprint
        $this->assertFalse($r['success']);
        $this->assertSame('BLOCKED', $r['code']);

        DB::table('blocked_entries')->delete();
        $blocks('device', $this->dev1, gmdate('Y-m-d H:i:s', time() - 60));  // 30-day / temporary block that already expired
        $this->assertTrue($this->place()['success']);

        DB::table('orders')->delete();
        DB::table('blocked_entries')->delete();
        $blocks('device', $this->dev1, gmdate('Y-m-d H:i:s', time() + 3600));  // still active
        $this->assertSame('BLOCKED', $this->place()['code']);
        DB::table('blocked_entries')->delete();
        $blocks('phone', '8801799990001');  // permanent phone block
        $this->assertSame('BLOCKED', $this->place(['phone' => '01799990001'])['code']);
    }

    public function test_suspicious_order_must_verify_by_otp_only_when_sms_is_available(): void
    {
        $bad = ['name' => 'asdf', 'phone' => '01711234568', 'address' => 'dhaka',
            'client_signals' => ['fill_ms' => 800, 'tz' => 'Europe/Berlin', 'webdriver' => false]];
        // SMS not enabled: never lock a customer out, the order goes to manual review instead
        $r = $this->place($bad);
        $this->assertTrue($r['success']);
        $this->assertSame('pending_review', DB::table('orders')->where('id', $r['order_id'])->value('manual_review_status'));

        DB::table('orders')->delete();
        $this->setting('sms_config', ['is_enabled' => true]);
        $r = $this->place($bad + ['idempotency_key' => 'again']);
        $this->assertFalse($r['success']);
        $this->assertSame('OTP_REQUIRED', $r['code']);
        $this->assertSame('risk', $r['reason']);

        // a normal customer is not asked
        $ok = $this->place(['phone' => '01822334455', 'device_id' => $this->dev2, 'device_fp' => 'ffffffffffffffffffffffffffffffff']);
        $this->assertTrue($ok['success'], json_encode($ok));

        // switch off by setting
        DB::table('orders')->delete();
        $this->setting('risk_config', ['otp_on_risk' => false]);
        $this->assertTrue($this->place($bad + ['idempotency_key' => 'third'])['success']);
    }
}
