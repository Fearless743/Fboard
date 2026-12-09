<?php

namespace Plugin\Epay;

use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Services\Plugin\AbstractPlugin;
use Illuminate\Support\Facades\Http;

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
                'description' => 'mapi.php 下单必填，如: alipay, wxpay, qqpay 等；留空可能被网关拒绝'
            ],
            'pay_mode' => [
                'label' => '支付方式',
                'type' => 'select',
                'default' => 'redirect',
                'options' => [
                    ['value' => 'redirect', 'label' => '跳转（默认，取 payurl 跳转）'],
                    ['value' => 'qrcode', 'label' => '二维码（取 qrcode 扫码）'],
                ],
                'description' => '统一调用网关 mapi.php 下单：跳转取响应 payurl，二维码取响应 qrcode（字段缺失时互为兜底）。'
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

        // mapi.php 文档要求 clientip 必填（下单用户 IP），有值才带入并参与签名
        $clientIp = $order['client_ip'] ?? null;
        if (is_string($clientIp) && $clientIp !== '') {
            $params['clientip'] = $clientIp;
        }

        ksort($params);
        $str = stripslashes(urldecode(http_build_query($params))) . $this->getConfig('key');
        $params['sign'] = md5($str);
        $params['sign_type'] = 'MD5';

        $base = rtrim((string) $this->getConfig('url'), '/');

        // 统一走 mapi.php 下单：文档约定 payurl/qrcode/urlscheme 只返回其一，
        // 跳转模式优先 payurl，二维码模式优先 qrcode，缺失时按其余字段兜底并匹配返回 type，
        // 保证网关只回一种字段时也能完成支付。旧 submit_method/未知 pay_mode 回落跳转。
        try {
            $resp = Http::asForm()->timeout(15)->post($base . '/mapi.php', $params)->json();
        } catch (\Throwable) {
            throw new ApiException('创建支付订单失败，请稍后再试');
        }
        if (!is_array($resp) || (isset($resp['code']) && (int) $resp['code'] !== 1)) {
            $msg = is_array($resp) && isset($resp['msg']) && is_string($resp['msg']) && $resp['msg'] !== ''
                ? $resp['msg'] : '创建支付订单失败';
            throw new ApiException($msg);
        }

        $isQrcode = strtolower((string) $this->getConfig('pay_mode', 'redirect')) === 'qrcode';
        $fields = $isQrcode
            ? [['qrcode', 0], ['payurl', 1], ['urlscheme', 1]]
            : [['payurl', 1], ['urlscheme', 1], ['qrcode', 0]];
        foreach ($fields as [$field, $type]) {
            if (isset($resp[$field]) && is_string($resp[$field]) && $resp[$field] !== '') {
                return ['type' => $type, 'data' => $resp[$field]];
            }
        }

        throw new ApiException('网关未返回支付链接或二维码');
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