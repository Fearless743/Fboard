<?php

namespace Tests\Unit\Plugins;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Http;
use Plugin\Epay\Plugin;
use Tests\TestCase;

/**
 * 易支付发起支付：统一调用 mapi.php 下单（文档约定 payurl/qrcode/urlscheme 只回其一），
 * 默认跳转模式优先取 payurl（其次兜底 urlscheme/qrcode），qrcode 模式优先取 qrcode。
 */
class EpayPayTest extends TestCase
{
    private function makePlugin(array $config = []): Plugin
    {
        $plugin = new Plugin('Epay');
        $plugin->setConfig(array_merge([
            'url' => 'https://pay.example.com/',
            'pid' => '1000',
            'key' => 'test-secret',
            'type' => 'alipay',
            'enabled' => true,
        ], $config));

        return $plugin;
    }

    private function makeOrder(array $extra = []): array
    {
        return array_merge([
            'trade_no' => 'ORDER-100',
            'total_amount' => 1234,
            'notify_url' => 'https://panel.test/api/v1/guest/payment/notify/abc',
            'return_url' => 'https://panel.test/#/order/ORDER-100',
            'user_id' => 1,
            'stripe_token' => null,
        ], $extra);
    }

    private function fakeMapi(array $resp): void
    {
        Http::fake(['pay.example.com/mapi.php' => Http::response($resp)]);
    }

    private function assertSentToMapi(array $expect = []): void
    {
        Http::assertSent(function ($request) use ($expect) {
            if ($request->url() !== 'https://pay.example.com/mapi.php'
                || $request['pid'] !== '1000'
                || $request['out_trade_no'] !== 'ORDER-100'
                || $request['money'] != '12.34'
                || empty($request['sign'])
                || $request['sign_type'] !== 'MD5') {
                return false;
            }
            foreach ($expect as $key => $value) {
                if (($request[$key] ?? null) !== $value) {
                    return false;
                }
            }
            return true;
        });
    }

    public function test_pay_defaults_to_mapi_payurl_redirect(): void
    {
        $this->fakeMapi(['code' => 1, 'trade_no' => 'GW-1', 'payurl' => 'https://pay.example.com/pay/GW-1']);

        $result = $this->makePlugin()->pay($this->makeOrder());

        $this->assertSame(1, $result['type']);
        $this->assertSame('https://pay.example.com/pay/GW-1', $result['data']);
        $this->assertSentToMapi();
    }

    public function test_pay_treats_unknown_and_legacy_modes_as_redirect(): void
    {
        foreach ([['pay_mode' => 'weird'], ['submit_method' => 'post']] as $config) {
            $this->fakeMapi(['code' => 1, 'payurl' => 'https://pay.example.com/pay/GW-1']);
            $result = $this->makePlugin($config)->pay($this->makeOrder());
            $this->assertSame(1, $result['type']);
            $this->assertSame('https://pay.example.com/pay/GW-1', $result['data']);
        }
    }

    public function test_pay_redirect_falls_back_to_urlscheme(): void
    {
        $this->fakeMapi(['code' => 1, 'urlscheme' => 'weixin://dl/business/?ticket=x']);

        $result = $this->makePlugin()->pay($this->makeOrder());

        $this->assertSame(1, $result['type']);
        $this->assertSame('weixin://dl/business/?ticket=x', $result['data']);
    }

    public function test_pay_redirect_falls_back_to_qrcode(): void
    {
        // 网关只回 qrcode 时跳转模式降级为二维码返回，保证可支付
        $this->fakeMapi(['code' => 1, 'qrcode' => 'weixin://wxpay/bizpayurl?pr=abc']);

        $result = $this->makePlugin()->pay($this->makeOrder());

        $this->assertSame(0, $result['type']);
        $this->assertSame('weixin://wxpay/bizpayurl?pr=abc', $result['data']);
    }

    public function test_pay_qrcode_mode_prefers_qrcode(): void
    {
        $this->fakeMapi([
            'code' => 1,
            'qrcode' => 'https://pay.example.com/qrcode/GW-1',
            'payurl' => 'https://pay.example.com/pay/GW-1',
        ]);

        $result = $this->makePlugin(['pay_mode' => 'qrcode'])->pay($this->makeOrder());

        $this->assertSame(0, $result['type']);
        $this->assertSame('https://pay.example.com/qrcode/GW-1', $result['data']);
        $this->assertSentToMapi();
    }

    public function test_pay_qrcode_mode_falls_back_to_payurl(): void
    {
        $this->fakeMapi(['code' => 1, 'payurl' => 'https://pay.example.com/pay/GW-2']);

        $result = $this->makePlugin(['pay_mode' => 'qrcode'])->pay($this->makeOrder());

        $this->assertSame(1, $result['type']);
        $this->assertSame('https://pay.example.com/pay/GW-2', $result['data']);
    }

    public function test_pay_sends_clientip_and_signs_it(): void
    {
        $this->fakeMapi(['code' => 1, 'payurl' => 'https://pay.example.com/pay/GW-1']);

        $this->makePlugin()->pay($this->makeOrder(['client_ip' => '203.0.113.7']));

        $signed = [
            'clientip' => '203.0.113.7',
            'money' => 12.34,
            'name' => 'ORDER-100',
            'notify_url' => 'https://panel.test/api/v1/guest/payment/notify/abc',
            'out_trade_no' => 'ORDER-100',
            'pid' => '1000',
            'return_url' => 'https://panel.test/#/order/ORDER-100',
            'type' => 'alipay',
        ];
        ksort($signed);
        $expectedSign = md5(stripslashes(urldecode(http_build_query($signed))) . 'test-secret');
        $this->assertSentToMapi(['clientip' => '203.0.113.7', 'sign' => $expectedSign]);
    }

    public function test_pay_throws_on_gateway_error(): void
    {
        $this->fakeMapi(['code' => 0, 'msg' => '商户不存在']);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('商户不存在');
        $this->makePlugin()->pay($this->makeOrder());
    }

    public function test_pay_throws_when_gateway_returns_no_pay_target(): void
    {
        $this->fakeMapi(['code' => 1, 'trade_no' => 'GW-1']);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('网关未返回支付链接或二维码');
        $this->makePlugin()->pay($this->makeOrder());
    }

    public function test_form_exposes_pay_mode_select(): void
    {
        $form = $this->makePlugin()->form();

        $this->assertArrayNotHasKey('submit_method', $form);
        $this->assertSame('select', $form['pay_mode']['type']);
        $this->assertSame('redirect', $form['pay_mode']['default']);
        $this->assertSame(['redirect', 'qrcode'], array_column($form['pay_mode']['options'], 'value'));
    }
}
