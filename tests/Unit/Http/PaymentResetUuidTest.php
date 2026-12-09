<?php

namespace Tests\Unit\Http;

use App\Http\Controllers\V2\Admin\PaymentController;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class PaymentResetUuidTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_uuid_rotates_value_and_returns_new_notify_url(): void
    {
        $payment = Payment::create([
            'uuid' => 'old-uuid-value-1234',
            'payment' => 'EPay',
            'name' => '测试支付',
            'config' => [],
            'enable' => true,
        ]);

        $controller = new PaymentController();
        $response = $controller->resetUuid(Request::create('', 'POST', ['id' => $payment->id]));

        $this->assertNotSame('old-uuid-value-1234', $payment->fresh()->uuid);
        $data = json_decode($response->getContent(), true)['data'];
        $this->assertSame($payment->fresh()->uuid, $data['uuid']);
        $this->assertStringEndsWith('/api/v1/guest/payment/notify/' . $data['uuid'], $data['notify_url']);
    }

    public function test_reset_uuid_fails_for_missing_payment(): void
    {
        $controller = new PaymentController();
        $response = $controller->resetUuid(Request::create('', 'POST', ['id' => 999999]));

        $body = json_decode($response->getContent(), true);
        $this->assertSame('fail', $body['status']);
        $this->assertSame('支付方式不存在', $body['message']);
        $this->assertSame(400, $response->getStatusCode());
    }
}
