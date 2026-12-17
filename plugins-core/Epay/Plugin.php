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
                'description' => 'V1 通信密钥（MD5 签名）；V2 模式不使用，可留空'
            ],
            'api_version' => [
                'label' => '接口版本',
                'type' => 'select',
                'default' => 'v1',
                'options' => [
                    ['value' => 'v1', 'label' => 'V1（mapi.php + MD5，默认）'],
                    ['value' => 'v2', 'label' => 'V2（/api/pay/create + RSA）'],
                ],
                'description' => 'V2 改用新接口地址与 RSA 签名，须同时填写下方商户私钥与平台公钥。'
            ],
            'private_key' => [
                'label' => '商户私钥（V2）',
                'type' => 'text',
                'description' => 'V2 必填：商户后台生成的 RSA 商户私钥（PEM），用于请求签名'
            ],
            'platform_public_key' => [
                'label' => '平台公钥（V2）',
                'type' => 'text',
                'description' => 'V2 必填：平台公钥（PEM），用于响应与异步回调验签'
            ],
            'type' => [
                'label' => '支付类型',
                'type' => 'string',
                'description' => '下单必填，如: alipay, wxpay, qqpay 等；留空可能被网关拒绝'
            ],
            'pay_mode' => [
                'label' => '支付方式',
                'type' => 'select',
                'default' => 'redirect',
                'options' => [
                    ['value' => 'redirect', 'label' => '跳转（默认，取 payurl 跳转）'],
                    ['value' => 'qrcode', 'label' => '二维码（取 qrcode 扫码）'],
                ],
                'description' => '统一调用网关 mapi.php 下单：跳转优先取响应 payurl/urlscheme，二维码优先取 qrcode；一种取不到时自动兜底另一种（复用同一次下单结果，不重复开单）。'
            ],
            'return_url_enabled' => [
                'label' => '跳转通知地址（return_url）',
                'type' => 'select',
                'default' => '1',
                'options' => [
                    ['value' => '1', 'label' => '启用（默认，支付后跳回订单页）'],
                    ['value' => '0', 'label' => '禁用（下单不发送 return_url）'],
                ],
                'description' => 'mapi.php 中 return_url 为可选参数；禁用后下单请求不再携带该参数（不参与签名）。'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'money' => $order['total_amount'] / 100,
            'name' => $order['trade_no'],
            'notify_url' => $order['notify_url'],
            'out_trade_no' => $order['trade_no'],
            'pid' => $this->getConfig('pid')
        ];

        // return_url 开关（默认启用）：禁用时不发送该参数，避免部分网关对该字段的校验/跳转干扰
        if (filter_var($this->getConfig('return_url_enabled', '1'), FILTER_VALIDATE_BOOLEAN)) {
            $params['return_url'] = $order['return_url'];
        }

        if ($paymentType = $this->getConfig('type')) {
            $params['type'] = $paymentType;
        }

        // mapi.php 文档要求 clientip 必填（下单用户 IP），有值才带入并参与签名
        $clientIp = $order['client_ip'] ?? null;
        if (is_string($clientIp) && $clientIp !== '') {
            $params['clientip'] = $clientIp;
        }

        $base = rtrim((string) $this->getConfig('url'), '/');

        if ($this->isV2()) {
            return $this->payV2($order, $params, $base);
        }

        ksort($params);
        $str = stripslashes(urldecode(http_build_query($params))) . $this->getConfig('key');
        $params['sign'] = md5($str);
        $params['sign_type'] = 'MD5';

        // 统一走 mapi.php 下单（每次 pay 只发一次下单请求）：文档约定 payurl/qrcode/urlscheme
        // 只返回其一。用户选择的支付方式只决定优先级——跳转优先 payurl/urlscheme，
        // 二维码优先 qrcode；所选类型缺失时用同一次响应里的另一种兜底，避免用户无法支付。
        // 旧 submit_method/未知 pay_mode 回落跳转。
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

        $target = $this->resolvePayTarget($resp['qrcode'] ?? null, $this->firstPayLink($resp), $isQrcode);
        if ($target === null) {
            throw new ApiException('网关未返回支付内容');
        }
        return $target;
    }

    /** 响应里第一个非空跳转字段（payurl 优先，其次 urlscheme）。 */
    private function firstPayLink(array $resp): ?string
    {
        foreach (['payurl', 'urlscheme'] as $field) {
            if (isset($resp[$field]) && is_string($resp[$field]) && $resp[$field] !== '') {
                return $resp[$field];
            }
        }
        return null;
    }

    /**
     * 按用户选择的模式给出支付目标：所选类型优先，缺失时用同一次响应里的另一种兜底
     * （不重新下单）。无任何可用字段时返回 null。
     * type：0 二维码、1 跳转链接。
     */
    private function resolvePayTarget(mixed $qrcode, mixed $link, bool $isQrcode): ?array
    {
        $qrcode = is_string($qrcode) && $qrcode !== '' ? $qrcode : null;
        $link = is_string($link) && $link !== '' ? $link : null;

        $candidates = $isQrcode ? [[$qrcode, 0], [$link, 1]] : [[$link, 1], [$qrcode, 0]];

        foreach ($candidates as [$data, $type]) {
            if ($data !== null) {
                return ['type' => $type, 'data' => $data];
            }
        }

        return null;
    }

    private function isV2(): bool
    {
        return strtolower((string) $this->getConfig('api_version', 'v1')) === 'v2';
    }

    /** V2 待签名串：非空参数（剔除 sign/sign_type）按 key ASCII 升序拼 `k=v&...` 原值。 */
    private function signableString(array $params): string
    {
        unset($params['sign'], $params['sign_type']);
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        ksort($params);
        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        return implode('&', $pairs);
    }

    private function wrapPem(string $key, string $label): string
    {
        $body = preg_replace('/\s+/', '', trim($key));
        return "-----BEGIN {$label}-----\n" . chunk_split($body, 64, "\n") . "-----END {$label}-----";
    }

    private function loadPrivateKey(string $key): mixed
    {
        $key = trim($key);
        $candidates = [$key];
        if (!str_contains($key, 'BEGIN')) {
            $candidates[] = $this->wrapPem($key, 'PRIVATE KEY');
            $candidates[] = $this->wrapPem($key, 'RSA PRIVATE KEY');
        }
        foreach ($candidates as $candidate) {
            $pkey = openssl_pkey_get_private($candidate);
            if ($pkey !== false) {
                return $pkey;
            }
        }
        return false;
    }

    private function loadPublicKey(string $key): mixed
    {
        $key = trim($key);
        $candidates = [$key];
        if (!str_contains($key, 'BEGIN')) {
            $candidates[] = $this->wrapPem($key, 'PUBLIC KEY');
            $candidates[] = $this->wrapPem($key, 'RSA PUBLIC KEY');
        }
        foreach ($candidates as $candidate) {
            $pkey = openssl_pkey_get_public($candidate);
            if ($pkey !== false) {
                return $pkey;
            }
        }
        return false;
    }

    private function rsaSign(string $data, string $key): ?string
    {
        $pkey = $this->loadPrivateKey($key);
        if ($pkey === false || !openssl_sign($data, $signature, $pkey, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        return base64_encode($signature);
    }

    private function rsaVerify(string $data, string $sign, string $key): bool
    {
        $pkey = $this->loadPublicKey($key);
        $signature = base64_decode($sign, true);
        if ($pkey === false || $signature === false) {
            return false;
        }
        return openssl_verify($data, $signature, $pkey, OPENSSL_ALGO_SHA256) === 1;
    }

    /** V2 统一下单：POST /api/pay/create，RSA 签名；按响应 pay_type 映射前端 type。 */
    private function payV2($order, array $params, string $base): array
    {
        $privateKey = $this->getConfig('private_key');
        if (!is_string($privateKey) || trim($privateKey) === '') {
            throw new ApiException('EPay V2 商户私钥未配置');
        }

        $params['money'] = sprintf('%.2f', $order['total_amount'] / 100);
        // 跳转模式用 method=jump 只回跳转 url；二维码模式用 web 由网关按设备返回，响应以 pay_type 为准
        $isQrcode = strtolower((string) $this->getConfig('pay_mode', 'redirect')) === 'qrcode';
        $params['method'] = $isQrcode ? 'web' : 'jump';
        $params['timestamp'] = (string) time();

        $sign = $this->rsaSign($this->signableString($params), $privateKey);
        if ($sign === null) {
            throw new ApiException('EPay V2 签名失败，请检查商户私钥配置');
        }
        $params['sign'] = $sign;
        $params['sign_type'] = 'RSA';

        try {
            $resp = Http::asForm()->timeout(15)->post($base . '/api/pay/create', $params)->json();
        } catch (\Throwable) {
            throw new ApiException('创建支付订单失败，请稍后再试');
        }
        if (!is_array($resp) || !isset($resp['code']) || (int) $resp['code'] !== 0) {
            $msg = is_array($resp) && isset($resp['msg']) && is_string($resp['msg']) && $resp['msg'] !== ''
                ? $resp['msg'] : '创建支付订单失败';
            throw new ApiException($msg);
        }

        // 响应验签：已配置平台公钥且响应带 sign 时必须验签通过
        $publicKey = $this->getConfig('platform_public_key');
        if (is_string($publicKey) && trim($publicKey) !== '' && isset($resp['sign'])
            && !$this->rsaVerify($this->signableString($resp), (string) $resp['sign'], $publicKey)) {
            throw new ApiException('网关响应验签失败');
        }

        // 所选模式只决定优先级：pay_type/pay_info 能识别就用它，识别不了再用同一次响应里
        // 的 payurl/qrcode 字段兜底（不重新下单）。jsapi 等前端无法消费的类型仍报错。
        $payType = strtolower((string) ($resp['pay_type'] ?? ''));
        $payInfo = $resp['pay_info'] ?? null;
        $payInfo = is_string($payInfo) && $payInfo !== '' ? $payInfo : null;
        $type = match ($payType) {
            'qrcode' => 0,
            'jump', 'urlscheme' => 1,
            'html' => 2,
            default => null,
        };
        if ($type !== null && $payInfo !== null) {
            return ['type' => $type, 'data' => $payInfo];
        }

        $target = $this->resolvePayTarget($resp['qrcode'] ?? null, $this->firstPayLink($resp), $isQrcode);
        if ($target === null) {
            throw new ApiException($payType !== '' && $type === null
                ? '网关返回不支持的支付方式：' . $payType
                : '网关未返回支付内容');
        }
        return $target;
    }

    public function notify($params): array|bool
    {
        $sign = $params['sign'] ?? '';
        unset($params['sign'], $params['sign_type']);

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

        if ($this->isV2()) {
            // V2 回调以平台公钥 RSA 验签；公钥未配置或验签失败一律 fail-closed
            $publicKey = $this->getConfig('platform_public_key');
            if (!is_string($publicKey) || trim($publicKey) === '' || !is_string($sign)
                || !$this->rsaVerify($this->signableString($params), $sign, $publicKey)) {
                return false;
            }
        } else {
            // 密钥未配置时签名后缀为空串，任何人可自行伪造 md5 后缀，必须 fail-closed
            $key = $this->getConfig('key');
            if (!is_scalar($key) || (string) $key === '') {
                return false;
            }
            ksort($params);
            $str = stripslashes(urldecode(http_build_query($params))) . (string) $key;
            $generateSignature = md5($str);

            if (!is_string($sign) || !hash_equals($generateSignature, $sign)) {
                return false;
            }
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