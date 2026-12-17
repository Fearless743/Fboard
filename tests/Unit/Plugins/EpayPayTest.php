<?php

namespace Tests\Unit\Plugins;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Http;
use Plugin\Epay\Plugin;
use Tests\TestCase;

/**
 * 易支付发起支付：统一调用 mapi.php 下单（文档约定 payurl/qrcode/urlscheme 只回其一），
 * 所选支付方式只决定优先级：跳转优先 payurl/urlscheme、qrcode 模式优先 qrcode，
 * 所选类型缺失时用同一次下单响应兜底另一种（不重复开单）。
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

    public function test_pay_redirect_accepts_urlscheme(): void
    {
        $this->fakeMapi(['code' => 1, 'urlscheme' => 'weixin://dl/business/?ticket=x']);

        $result = $this->makePlugin()->pay($this->makeOrder());

        $this->assertSame(1, $result['type']);
        $this->assertSame('weixin://dl/business/?ticket=x', $result['data']);
    }

    public function test_pay_redirect_falls_back_to_qrcode_without_reopening_order(): void
    {
        // 跳转模式优先取跳转链接；网关只回 qrcode 时用同一次下单响应兜底为二维码，不重复下单
        $this->fakeMapi(['code' => 1, 'qrcode' => 'weixin://wxpay/bizpayurl?pr=abc']);

        $result = $this->makePlugin()->pay($this->makeOrder());

        $this->assertSame(0, $result['type']);
        $this->assertSame('weixin://wxpay/bizpayurl?pr=abc', $result['data']);
        Http::assertSentCount(1);
    }

    public function test_pay_qrcode_mode_falls_back_to_jump_link_without_reopening_order(): void
    {
        // 二维码模式优先取 qrcode；网关只回 payurl 时兜底为跳转，不重复下单
        $this->fakeMapi(['code' => 1, 'payurl' => 'https://pay.example.com/pay/GW-1']);

        $result = $this->makePlugin(['pay_mode' => 'qrcode'])->pay($this->makeOrder());

        $this->assertSame(1, $result['type']);
        $this->assertSame('https://pay.example.com/pay/GW-1', $result['data']);
        Http::assertSentCount(1);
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

    public function test_pay_sends_return_url_by_default(): void
    {
        $this->fakeMapi(['code' => 1, 'payurl' => 'https://pay.example.com/pay/GW-1']);

        $this->makePlugin()->pay($this->makeOrder());

        $this->assertSentToMapi(['return_url' => 'https://panel.test/#/order/ORDER-100']);
    }

    public function test_pay_omits_return_url_and_skips_its_signature_when_disabled(): void
    {
        $this->fakeMapi(['code' => 1, 'payurl' => 'https://pay.example.com/pay/GW-1']);

        $this->makePlugin(['return_url_enabled' => '0'])->pay($this->makeOrder());

        Http::assertSent(function ($request) {
            return !array_key_exists('return_url', $request->data());
        });

        $signed = [
            'money' => 12.34,
            'name' => 'ORDER-100',
            'notify_url' => 'https://panel.test/api/v1/guest/payment/notify/abc',
            'out_trade_no' => 'ORDER-100',
            'pid' => '1000',
            'type' => 'alipay',
        ];
        ksort($signed);
        $expectedSign = md5(stripslashes(urldecode(http_build_query($signed))) . 'test-secret');
        Http::assertSent(function ($request) use ($expectedSign) {
            return $request['sign'] === $expectedSign;
        });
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
        $this->expectExceptionMessage('网关未返回支付内容');
        $this->makePlugin()->pay($this->makeOrder());
    }

    private function makeV2Plugin(array $config = []): Plugin
    {
        return $this->makePlugin(array_merge([
            'api_version' => 'v2',
            'private_key' => EpayTestKeys::PRIVATE_KEY,
            'platform_public_key' => EpayTestKeys::PUBLIC_KEY,
        ], $config));
    }

    public function test_pay_v2_posts_to_create_with_rsa_sign_and_returns_jump(): void
    {
        $resp = ['code' => 0, 'trade_no' => 'GW-1', 'pay_type' => 'jump', 'pay_info' => 'https://pay.example.com/pay/GW-1', 'timestamp' => '1721206072'];
        $resp['sign'] = EpayTestKeys::sign($resp);
        $resp['sign_type'] = 'RSA';
        Http::fake(['pay.example.com/api/pay/create' => Http::response($resp)]);

        $result = $this->makeV2Plugin()->pay($this->makeOrder(['client_ip' => '203.0.113.7']));

        $this->assertSame(1, $result['type']);
        $this->assertSame('https://pay.example.com/pay/GW-1', $result['data']);
        Http::assertSent(function ($request) {
            $data = $request->data();
            if ($request->url() !== 'https://pay.example.com/api/pay/create'
                || ($data['method'] ?? null) !== 'jump'
                || ($data['sign_type'] ?? null) !== 'RSA'
                || ($data['money'] ?? null) !== '12.34'
                || ($data['clientip'] ?? null) !== '203.0.113.7'
                || !isset($data['timestamp']) || !is_numeric($data['timestamp'])) {
                return false;
            }
            return openssl_verify(
                EpayTestKeys::signable($data),
                base64_decode($data['sign']),
                EpayTestKeys::PUBLIC_KEY,
                OPENSSL_ALGO_SHA256
            ) === 1;
        });
    }

    public function test_pay_v2_qrcode_mode_uses_web_and_returns_qrcode(): void
    {
        Http::fake([
            'pay.example.com/api/pay/create' => Http::response([
                'code' => 0,
                'trade_no' => 'GW-2',
                'pay_type' => 'qrcode',
                'pay_info' => 'weixin://wxpay/bizpayurl?pr=abc',
            ]),
        ]);

        $result = $this->makeV2Plugin(['pay_mode' => 'qrcode'])->pay($this->makeOrder());

        $this->assertSame(0, $result['type']);
        $this->assertSame('weixin://wxpay/bizpayurl?pr=abc', $result['data']);
        Http::assertSent(fn ($request) => $request->url() === 'https://pay.example.com/api/pay/create'
            && $request->data()['method'] === 'web');
    }

    public function test_pay_v2_redirect_falls_back_to_qrcode_without_reopening_order(): void
    {
        Http::fake([
            'pay.example.com/api/pay/create' => Http::response([
                'code' => 0,
                'trade_no' => 'GW-3',
                'pay_type' => 'qrcode',
                'pay_info' => 'weixin://wxpay/bizpayurl?pr=abc',
            ]),
        ]);

        $result = $this->makeV2Plugin()->pay($this->makeOrder());

        $this->assertSame(0, $result['type']);
        $this->assertSame('weixin://wxpay/bizpayurl?pr=abc', $result['data']);
        Http::assertSentCount(1);
    }

    public function test_pay_v2_qrcode_mode_falls_back_to_jump_without_reopening_order(): void
    {
        Http::fake([
            'pay.example.com/api/pay/create' => Http::response([
                'code' => 0,
                'trade_no' => 'GW-4',
                'pay_type' => 'jump',
                'pay_info' => 'https://pay.example.com/pay/GW-4',
            ]),
        ]);

        $result = $this->makeV2Plugin(['pay_mode' => 'qrcode'])->pay($this->makeOrder());

        $this->assertSame(1, $result['type']);
        $this->assertSame('https://pay.example.com/pay/GW-4', $result['data']);
        Http::assertSentCount(1);
    }

    public function test_pay_v2_rejects_unsupported_pay_type(): void
    {
        Http::fake([
            'pay.example.com/api/pay/create' => Http::response([
                'code' => 0,
                'trade_no' => 'GW-5',
                'pay_type' => 'jsapi',
                'pay_info' => '{}',
            ]),
        ]);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('网关返回不支持的支付方式：jsapi');
        $this->makeV2Plugin()->pay($this->makeOrder());
    }

    public function test_pay_v2_throws_when_private_key_missing(): void
    {
        Http::fake();

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('EPay V2 商户私钥未配置');
        $this->makePlugin(['api_version' => 'v2'])->pay($this->makeOrder());
    }

    public function test_pay_v2_throws_on_gateway_error_code(): void
    {
        Http::fake([
            'pay.example.com/api/pay/create' => Http::response(['code' => 1, 'msg' => '签名错误']),
        ]);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('签名错误');
        $this->makeV2Plugin()->pay($this->makeOrder());
    }

    public function test_pay_v2_rejects_tampered_response_signature(): void
    {
        $resp = ['code' => 0, 'trade_no' => 'GW-1', 'pay_type' => 'jump', 'pay_info' => 'https://pay.example.com/pay/GW-1'];
        $resp['sign'] = EpayTestKeys::sign($resp);
        $resp['pay_info'] = 'https://evil.test/pay'; // 签名后篡改 pay_info，验签必须失败
        Http::fake(['pay.example.com/api/pay/create' => Http::response($resp)]);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('网关响应验签失败');
        $this->makeV2Plugin()->pay($this->makeOrder());
    }

    public function test_form_exposes_pay_mode_select(): void
    {
        $form = $this->makePlugin()->form();

        $this->assertArrayNotHasKey('submit_method', $form);
        $this->assertSame('select', $form['pay_mode']['type']);
        $this->assertSame('redirect', $form['pay_mode']['default']);
        $this->assertSame(['redirect', 'qrcode'], array_column($form['pay_mode']['options'], 'value'));
        $this->assertSame('select', $form['return_url_enabled']['type']);
        $this->assertSame('1', $form['return_url_enabled']['default']);
        $this->assertSame(['1', '0'], array_column($form['return_url_enabled']['options'], 'value'));
        $this->assertSame('select', $form['api_version']['type']);
        $this->assertSame('v1', $form['api_version']['default']);
        $this->assertSame(['v1', 'v2'], array_column($form['api_version']['options'], 'value'));
        $this->assertArrayHasKey('private_key', $form);
        $this->assertArrayHasKey('platform_public_key', $form);
    }
}
