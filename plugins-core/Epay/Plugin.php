<?php

namespace Plugin\Epay;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['EPay'] = [
                    'name' => $this->getConfig('display_name', '易支付'),
                    'icon' => $this->getConfig('icon', '💳'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin'
                ];
            }
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'url' => [
                'label' => '支付网关地址',
                'type' => 'string',
                'required' => true,
                'description' => '请填写完整的支付网关地址，包括协议（http或https）'
            ],
            'pid' => [
                'label' => '商户ID',
                'type' => 'string',
                'description' => '请填写商户ID',
                'required' => true
            ],
            'key' => [
                'label' => '通信密钥',
                'type' => 'string',
                'required' => true,
                'description' => '请填写通信密钥'
            ],
            'type' => [
                'label' => '支付类型',
                'type' => 'string',
                'description' => '支付类型，如: alipay, wxpay, qqpay 等，可自定义'
            ],
            'submit_method' => [
                'label' => '提交方式',
                'type' => 'select',
                'default' => 'get',
                'options' => [
                    ['value' => 'get', 'label' => 'GET（默认，参数显示在 URL）'],
                    ['value' => 'post', 'label' => 'POST（参数不暴露在 URL）'],
                ],
                'description' => '提交到易支付网关的方式；默认 GET，网关要求 POST 时可切换。'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'money' => $order['total_amount'] / 100,
            'name' => $order['trade_no'],
            'notify_url' => $order['notify_url'],
            'return_url' => $order['return_url'],
            'out_trade_no' => $order['trade_no'],
            'pid' => $this->getConfig('pid')
        ];

        if ($paymentType = $this->getConfig('type')) {
            $params['type'] = $paymentType;
        }

        ksort($params);
        $str = stripslashes(urldecode(http_build_query($params))) . $this->getConfig('key');
        $params['sign'] = md5($str);
        $params['sign_type'] = 'MD5';

        // submit.php 同时兼容 GET/POST，默认 GET；
        // 需要避免订单参数与签名暴露在 URL 中时可在支付设置中切换为 POST。
        $action = rtrim($this->getConfig('url'), '/') . '/submit.php';
        $submitMethod = strtolower((string) $this->getConfig('submit_method', 'get'));

        if ($submitMethod !== 'post') {
            return [
                'type' => 1,
                'data' => $action . '?' . http_build_query($params)
            ];
        }

        $form = sprintf('<form action="%s" method="post">', e($action));
        foreach ($params as $key => $value) {
            $form .= sprintf('<input type="hidden" name="%s" value="%s">', e($key), e($value));
        }
        $form .= '<script>document.forms[0].submit()</script></form>';

        return [
            'type' => 2,
            'data' => $form
        ];
    }

    public function notify($params): array|bool
    {
        $sign = $params['sign'] ?? '';
        unset($params['sign'], $params['sign_type']);

        // 密钥未配置时签名后缀为空串，任何人可自行伪造 md5 后缀，必须 fail-closed
        $key = $this->getConfig('key');
        if (!is_scalar($key) || (string) $key === '') {
            return false;
        }

        // 网关回调参数全部为标量；数组/对象注入（参数类型混淆）一律拒绝
        foreach ($params as $value) {
            if (!is_scalar($value)) {
                return false;
            }
        }

        // 回调带 pid 时须与配置一致，防止同密钥其他商户回调串单
        $expectedPid = $this->getConfig('pid');
        if (is_scalar($expectedPid) && (string) $expectedPid !== '' && isset($params['pid'])
            && (string) $params['pid'] !== (string) $expectedPid) {
            return false;
        }

        ksort($params);
        $str = stripslashes(urldecode(http_build_query($params))) . (string) $key;
        $generateSignature = md5($str);

        if (!is_string($sign) || !hash_equals($generateSignature, $sign)) {
            return false;
        }

        // 强制要求交易状态为成功，避免未支付/处理中状态被误入账
        $tradeStatus = $params['trade_status'] ?? '';
        if ($tradeStatus !== 'TRADE_SUCCESS') {
            return false;
        }

        // 交易号缺失/为空时上层无法定位订单，拒绝并保持 fail-closed
        $outTradeNo = $params['out_trade_no'] ?? null;
        $callbackNo = $params['trade_no'] ?? null;
        if (!is_scalar($outTradeNo) || !is_scalar($callbackNo)
            || (string) $outTradeNo === '' || (string) $callbackNo === '') {
            return false;
        }

        // money 为元且在签名覆盖范围内；缺失/非数值/负数时 fail-closed，
        // 合法时换算为分（整数）返回 paid_amount，供控制器与订单应付比对
        $money = $params['money'] ?? null;
        if (!is_numeric($money) || (float) $money < 0 || !is_finite((float) $money)) {
            return false;
        }

        return [
            'trade_no' => (string) $outTradeNo,
            'callback_no' => (string) $callbackNo,
            'paid_amount' => (int) round(((float) $money) * 100),
        ];
    }
}