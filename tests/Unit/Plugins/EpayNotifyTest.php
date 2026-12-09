<?php

namespace Tests\Unit\Plugins;

use Plugin\Epay\Plugin;
use Tests\TestCase;

/**
 * 易支付回调：签名合法 + TRADE_SUCCESS + money 为数值时，
 * 返回 paid_amount（money 元 ×100 四舍五入为整数分），供控制器与订单应付比对。
 */
class EpayNotifyTest extends TestCase
{
    private function makePlugin(string $key = 'test-secret', array $config = []): Plugin
    {
        $plugin = new Plugin('Epay');
        $plugin->setConfig(array_merge([
            'url' => 'https://pay.example.com',
            'pid' => '1000',
            'key' => $key,
            'enabled' => true,
        ], $config));
        return $plugin;
    }

    private function sign(array $params, string $key): string
    {
        unset($params['sign'], $params['sign_type']);
        ksort($params);
        $str = stripslashes(urldecode(http_build_query($params))) . $key;
        return md5($str);
    }

    public function test_notify_accepts_valid_signature_and_returns_paid_amount(): void
    {
        $plugin = $this->makePlugin();
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-1',
            'out_trade_no' => 'ORDER-100',
            'type' => 'alipay',
            'name' => 'ORDER-100',
            'money' => '100.00',
            'trade_status' => 'TRADE_SUCCESS',
        ];
        $params['sign'] = $this->sign($params, 'test-secret');
        $params['sign_type'] = 'MD5';

        $result = $plugin->notify($params);

        $this->assertIsArray($result);
        $this->assertSame('ORDER-100', $result['trade_no']);
        $this->assertSame('gw-1', $result['callback_no']);
        $this->assertSame(10000, $result['paid_amount']);
    }

    public function test_notify_returns_paid_amount_for_underpayment(): void
    {
        $plugin = $this->makePlugin();
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-2',
            'out_trade_no' => 'ORDER-101',
            'type' => 'alipay',
            'name' => 'ORDER-101',
            'money' => '0.01', // 签名覆盖的实付金额原样换算，由控制器比对订单应付后拒绝
            'trade_status' => 'TRADE_SUCCESS',
        ];
        $params['sign'] = $this->sign($params, 'test-secret');
        $params['sign_type'] = 'MD5';

        $result = $plugin->notify($params);

        $this->assertIsArray($result);
        $this->assertSame('ORDER-101', $result['trade_no']);
        $this->assertSame(1, $result['paid_amount']);
    }

    public function test_notify_rejects_missing_money(): void
    {
        $plugin = $this->makePlugin();
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-4',
            'out_trade_no' => 'ORDER-103',
            'trade_status' => 'TRADE_SUCCESS',
        ];
        $params['sign'] = $this->sign($params, 'test-secret');
        $params['sign_type'] = 'MD5';

        $this->assertFalse($plugin->notify($params));
    }

    public function test_notify_rejects_non_numeric_money(): void
    {
        $plugin = $this->makePlugin();
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-6',
            'out_trade_no' => 'ORDER-105',
            'money' => 'not-a-number',
            'trade_status' => 'TRADE_SUCCESS',
        ];
        $params['sign'] = $this->sign($params, 'test-secret');
        $params['sign_type'] = 'MD5';

        $this->assertFalse($plugin->notify($params));
    }

    public function test_notify_returns_paid_amount_rounded_to_cents(): void
    {
        $plugin = $this->makePlugin();
        // 10.006 元 ×100 = 1000.6 分四舍五入为 1001；10.004 元为 1000.4 分四舍五入为 1000
        foreach ([['10.006', 1001], ['10.004', 1000]] as $index => [$money, $expectedCents]) {
            $params = [
                'pid' => '1000',
                'trade_no' => 'gw-round-' . $index,
                'out_trade_no' => 'ORDER-11' . $index,
                'money' => $money,
                'trade_status' => 'TRADE_SUCCESS',
            ];
            $params['sign'] = $this->sign($params, 'test-secret');
            $params['sign_type'] = 'MD5';

            $result = $plugin->notify($params);

            $this->assertIsArray($result);
            $this->assertSame($expectedCents, $result['paid_amount']);
        }
    }

    public function test_notify_rejects_empty_key(): void
    {
        $plugin = $this->makePlugin('');
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-7',
            'out_trade_no' => 'ORDER-106',
            'money' => '100.00',
            'trade_status' => 'TRADE_SUCCESS',
        ];
        $params['sign'] = $this->sign($params, '');
        $params['sign_type'] = 'MD5';

        $this->assertFalse($plugin->notify($params));
    }

    public function test_notify_rejects_mismatched_pid(): void
    {
        $plugin = $this->makePlugin();
        $params = [
            'pid' => '9999',
            'trade_no' => 'gw-8',
            'out_trade_no' => 'ORDER-107',
            'money' => '100.00',
            'trade_status' => 'TRADE_SUCCESS',
        ];
        $params['sign'] = $this->sign($params, 'test-secret');
        $params['sign_type'] = 'MD5';

        $this->assertFalse($plugin->notify($params));
    }

    public function test_notify_rejects_non_scalar_params(): void
    {
        $plugin = $this->makePlugin();
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-9',
            'out_trade_no' => 'ORDER-108',
            'money' => ['100.00'],
            'trade_status' => 'TRADE_SUCCESS',
        ];
        $params['sign'] = $this->sign($params, 'test-secret');
        $params['sign_type'] = 'MD5';

        $this->assertFalse($plugin->notify($params));
    }

    public function test_notify_rejects_invalid_signature(): void
    {
        $plugin = $this->makePlugin();
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-5',
            'out_trade_no' => 'ORDER-104',
            'money' => '100.00',
            'trade_status' => 'TRADE_SUCCESS',
            'sign' => 'bad-sign',
            'sign_type' => 'MD5',
        ];

        $this->assertFalse($plugin->notify($params));
    }

    public function test_notify_rejects_non_success_status(): void
    {
        $plugin = $this->makePlugin();
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-3',
            'out_trade_no' => 'ORDER-102',
            'money' => '100.00',
            'trade_status' => 'TRADE_PENDING',
        ];
        $params['sign'] = $this->sign($params, 'test-secret');
        $params['sign_type'] = 'MD5';

        $this->assertFalse($plugin->notify($params));
    }

    public function test_pay_defaults_to_mapi_payurl_redirect(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'pay.example.com/mapi.php' => \Illuminate\Support\Facades\Http::response([
                'code' => 1,
                'payurl' => 'https://pay.example.com/pay/GW-200',
            ]),
        ]);
        $plugin = $this->makePlugin('test-secret');
        $result = $plugin->pay([
            'trade_no' => 'ORDER-200',
            'total_amount' => 123400,
            'notify_url' => 'https://panel.test/api/v1/guest/payment/notify/abc',
            'return_url' => 'https://panel.test/#/order/ORDER-200',
        ]);

        $this->assertSame(1, $result['type']);
        $this->assertSame('https://pay.example.com/pay/GW-200', $result['data']);
    }

    public function test_notify_v2_verifies_rsa_signature_with_platform_public_key(): void
    {
        $plugin = $this->makePlugin('', [
            'api_version' => 'v2',
            'platform_public_key' => EpayTestKeys::PUBLIC_KEY,
        ]);
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-v2-1',
            'out_trade_no' => 'ORDER-V2-1',
            'type' => 'alipay',
            'name' => 'ORDER-V2-1',
            'money' => '100.00',
            'trade_status' => 'TRADE_SUCCESS',
            'timestamp' => '1721206072',
        ];
        $params['sign'] = EpayTestKeys::sign($params);
        $params['sign_type'] = 'RSA';

        $result = $plugin->notify($params);

        $this->assertIsArray($result);
        $this->assertSame('ORDER-V2-1', $result['trade_no']);
        $this->assertSame('gw-v2-1', $result['callback_no']);
        $this->assertSame(10000, $result['paid_amount']);
    }

    public function test_notify_v2_rejects_tampered_signature(): void
    {
        $plugin = $this->makePlugin('', [
            'api_version' => 'v2',
            'platform_public_key' => EpayTestKeys::PUBLIC_KEY,
        ]);
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-v2-2',
            'out_trade_no' => 'ORDER-V2-2',
            'money' => '100.00',
            'trade_status' => 'TRADE_SUCCESS',
            'timestamp' => '1721206072',
        ];
        $params['sign'] = EpayTestKeys::sign($params);
        $params['sign_type'] = 'RSA';
        $params['money'] = '0.01'; // 篡改金额使签名失效

        $this->assertFalse($plugin->notify($params));
    }

    public function test_notify_v2_rejects_when_platform_public_key_missing(): void
    {
        $plugin = $this->makePlugin('', ['api_version' => 'v2']);
        $params = [
            'pid' => '1000',
            'trade_no' => 'gw-v2-3',
            'out_trade_no' => 'ORDER-V2-3',
            'money' => '100.00',
            'trade_status' => 'TRADE_SUCCESS',
            'timestamp' => '1721206072',
        ];
        $params['sign'] = EpayTestKeys::sign($params);
        $params['sign_type'] = 'RSA';

        $this->assertFalse($plugin->notify($params));
    }
}
