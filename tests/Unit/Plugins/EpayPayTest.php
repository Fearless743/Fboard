<?php

namespace Tests\Unit\Plugins;

use Plugin\Epay\Plugin;
use Tests\TestCase;

/**
 * 易支付发起支付：默认 GET 跳转，配置 submit_method=post 时返回自动提交表单。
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

    private function makeOrder(): array
    {
        return [
            'trade_no' => 'ORDER-100',
            'total_amount' => 1234,
            'notify_url' => 'https://panel.test/api/v1/guest/payment/notify/abc',
            'return_url' => 'https://panel.test/#/order/ORDER-100',
            'user_id' => 1,
            'stripe_token' => null,
        ];
    }

    public function test_pay_defaults_to_get_redirect(): void
    {
        $result = $this->makePlugin()->pay($this->makeOrder());

        $this->assertSame(1, $result['type']);
        $this->assertStringStartsWith('https://pay.example.com/submit.php?', $result['data']);
        $this->assertStringContainsString('money=12.34', $result['data']);
        $this->assertStringContainsString('out_trade_no=ORDER-100', $result['data']);
        $this->assertStringContainsString('sign_type=MD5', $result['data']);
    }

    public function test_pay_uses_post_form_when_configured(): void
    {
        $result = $this->makePlugin(['submit_method' => 'post'])->pay($this->makeOrder());

        $this->assertSame(2, $result['type']);
        $this->assertStringStartsWith(
            '<form action="https://pay.example.com/submit.php" method="post">',
            $result['data']
        );
        $this->assertStringContainsString('name="money" value="12.34"', $result['data']);
        $this->assertStringContainsString('value="ORDER-100"', $result['data']);
        $this->assertStringContainsString('document.forms[0].submit()', $result['data']);
    }

    public function test_pay_treats_unknown_submit_method_as_get(): void
    {
        $result = $this->makePlugin(['submit_method' => 'weird'])->pay($this->makeOrder());

        $this->assertSame(1, $result['type']);
    }

    public function test_form_exposes_submit_method_select(): void
    {
        $form = $this->makePlugin()->form();

        $this->assertSame('select', $form['submit_method']['type']);
        $this->assertSame('get', $form['submit_method']['default']);
        $this->assertSame(['get', 'post'], array_column($form['submit_method']['options'], 'value'));
    }
}
