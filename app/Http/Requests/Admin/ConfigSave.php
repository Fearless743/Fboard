<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ConfigSave extends FormRequest
{
    const RULES = [
        // invite & commission
        'invite_force' => '',
        'invite_commission' => 'integer|nullable',
        'invite_gen_limit' => 'integer|nullable',
        'invite_never_expire' => '',
        'commission_first_time_enable' => '',
        'commission_auto_check_enable' => '',
        'commission_withdraw_limit' => 'nullable|numeric',
        'commission_withdraw_method' => 'nullable|array',
        'withdraw_close_enable' => '',
        'commission_distribution_enable' => '',
        'commission_distribution_l1' => 'nullable|numeric',
        'commission_distribution_l2' => 'nullable|numeric',
        'commission_distribution_l3' => 'nullable|numeric',
        // site
        'logo' => 'nullable|url',
        'force_https' => '',
        'stop_register' => '',
        'app_name' => '',
        'app_description' => '',
        'app_url' => 'nullable|url',
        'subscribe_url' => 'nullable',
        'try_out_enable' => '',
        'try_out_plan_id' => 'integer',
        'try_out_hour' => 'numeric',
        'tos_url' => 'nullable|url',
        'currency' => '',
        'currency_symbol' => '',
        'ticket_must_wait_reply' => '',
        'maintenance_mode' => 'boolean',
        // subscribe
        'plan_change_enable' => '',
        'reset_traffic_method' => 'in:0,1,2,3,4',
        'surplus_enable' => '',
        'new_order_event_id' => '',
        'renew_order_event_id' => '',
        'change_order_event_id' => '',
        'show_info_to_server_enable' => '',
        'show_protocol_to_server_enable' => '',
        'subscribe_path' => '',
        'deposit_enable' => 'boolean',
        // 上限为 INT32 最大值：订单 total_amount / 用户 balance 均为 int 列，超过必然落库溢出
        'deposit_min_amount' => 'integer|min:1|max:2147483647',
        'deposit_max_amount' => 'integer|min:1|max:2147483647',
        'deposit_commission_enable' => 'boolean',
        'deposit_bonus' => 'nullable|array|max:20',
        // 门槛/赠送：最多 7 位整数 + 2 位小数（即分），禁止前导零；\z 防结尾换行绕过 $ 锚点
        // 数组语法：正则里的 | 若写成字符串规则会被 Laravel 按规则分隔符拆开
        'deposit_bonus.*' => ['required', 'string', 'regex:/^(0|[1-9]\d{0,6})(\.\d{1,2})?:(0|[1-9]\d{0,6})(\.\d{1,2})?\z/'],
        // server
        'server_token' => 'nullable|min:16',
        'server_pull_interval' => 'integer',
        'server_push_interval' => 'integer',
        'device_limit_mode' => 'integer',
        'server_ws_enable' => 'boolean',
        'server_ws_url' => 'nullable|url',
        'server_ws_log_enable' => 'boolean',
        'node_install_script_url' => 'nullable|string',
        // uTLS 指纹列表：小写字母数字下划线中划线，每项最长 64
        'utls_fingerprints' => 'nullable|array',
        'utls_fingerprints.*' => 'required|string|max:64|regex:/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/',
        // email
        'email_host' => '',
        'email_port' => '',
        'email_username' => '',
        'email_password' => '',
        'email_encryption' => '',
        'email_from_address' => '',
        'remind_mail_enable' => '',
        // telegram
        'telegram_bot_enable' => '',
        'telegram_bot_token' => '',
        'telegram_webhook_url' => 'nullable|url',
        'telegram_discuss_id' => '',
        'telegram_channel_id' => '',
        'telegram_discuss_link' => 'nullable|url',
        // app
        'windows_version' => '',
        'windows_download_url' => '',
        'macos_version' => '',
        'macos_download_url' => '',
        'android_version' => '',
        'android_download_url' => '',
        // safe
        'email_whitelist_enable' => 'boolean',
        'email_whitelist_suffix' => 'nullable|array',
        'email_gmail_limit_enable' => 'boolean',
        'captcha_enable' => 'boolean',
        'captcha_type' => 'in:recaptcha,turnstile,recaptcha-v3',
        'recaptcha_enable' => 'boolean',
        'recaptcha_key' => '',
        'recaptcha_site_key' => '',
        'recaptcha_v3_secret_key' => '',
        'recaptcha_v3_site_key' => '',
        'recaptcha_v3_score_threshold' => 'numeric|min:0|max:1',
        'turnstile_secret_key' => '',
        'turnstile_site_key' => '',
        'email_verify' => 'bool',
        'safe_mode_enable' => 'boolean',
        'register_limit_by_ip_enable' => 'boolean',
        'register_limit_count' => 'integer',
        'register_limit_expire' => 'integer',
        'secure_path' => 'min:8|regex:/^[\w-]*$/',
        'password_limit_enable' => 'boolean',
        'password_limit_count' => 'integer',
        'password_limit_expire' => 'integer',
        'email_verify_cooldown' => 'integer|min:10',
        'default_remind_expire' => 'boolean',
        'default_remind_traffic' => 'boolean',
        'subscribe_template_singbox' => 'nullable',
        'subscribe_template_clash' => 'nullable',
        'subscribe_template_clashmeta' => 'nullable',
        'subscribe_template_stash' => 'nullable',
        'subscribe_template_surge' => 'nullable',
        'subscribe_template_surfboard' => 'nullable'
    ];
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return self::RULES;
    }

    public function withValidator(\Illuminate\Validation\Validator $validator)
    {
        $validator->after(function (\Illuminate\Validation\Validator $validator) {
            // 充值上下限成对校验（gte 规则在对方缺席时也会失败，无法用于部分保存）：
            // 请求未带的一侧回退已存配置，未保存过时回退到控制器默认的 100 / 999999900
            $hasMin = $this->exists('deposit_min_amount');
            $hasMax = $this->exists('deposit_max_amount');
            if (($hasMin || $hasMax)
                && (!$hasMin || is_numeric($this->input('deposit_min_amount')))
                && (!$hasMax || is_numeric($this->input('deposit_max_amount')))) {
                $min = $hasMin ? (int) $this->input('deposit_min_amount') : (int) admin_setting('deposit_min_amount', 100);
                $max = $hasMax ? (int) $this->input('deposit_max_amount') : (int) admin_setting('deposit_max_amount', 999999900);
                if ($max < $min) {
                    $validator->errors()->add('deposit_max_amount', '充值最高金额不能小于最低金额');
                }
            }

            // 赠送档位：门槛不得重复，赠送不得大于门槛（否则充值 1 分可拿超额赠送）
            $tiers = $this->input('deposit_bonus');
            if (is_array($tiers)) {
                $pattern = '/^(0|[1-9]\d{0,6})(\.\d{1,2})?:(0|[1-9]\d{0,6})(\.\d{1,2})?\z/';
                $seen = [];
                foreach ($tiers as $index => $tier) {
                    if (!is_string($tier) || !preg_match($pattern, $tier)) {
                        continue;
                    }
                    [$thresholdYuan, $bonusYuan] = explode(':', $tier);
                    $thresholdCents = (int) round((float) $thresholdYuan * 100);
                    $bonusCents = (int) round((float) $bonusYuan * 100);
                    $key = is_int($index) ? 'deposit_bonus.' . $index : 'deposit_bonus';
                    if (isset($seen[$thresholdCents])) {
                        $validator->errors()->add($key, '充值赠送门槛不能重复');
                    }
                    $seen[$thresholdCents] = true;
                    if ($bonusCents > $thresholdCents) {
                        $validator->errors()->add($key, '充值赠送金额不能大于赠送门槛');
                    }
                }
            }
        });
    }

    public function messages()
    {
        // illiteracy prompt
        return [
            'app_url.url' => '站点URL格式不正确，必须携带http(s)://',
            'subscribe_url.url' => '订阅URL格式不正确，必须携带http(s)://',
            'server_token.min' => '通讯密钥长度必须大于16位',
            'tos_url.url' => '服务条款URL格式不正确，必须携带http(s)://',
            'telegram_webhook_url.url' => 'Telegram Webhook地址格式不正确，必须携带http(s)://',
            'telegram_discuss_link.url' => 'Telegram群组地址必须为URL格式，必须携带http(s)://',
            'logo.url' => 'LOGO URL格式不正确，必须携带https(s)://',
            'secure_path.min' => '后台路径长度最小为8位',
            'secure_path.regex' => '后台路径只能为字母或数字',
            'captcha_type.in' => '人机验证类型只能选择 recaptcha、turnstile 或 recaptcha-v3',
            'recaptcha_v3_score_threshold.numeric' => 'reCAPTCHA v3 分数阈值必须为数字',
            'recaptcha_v3_score_threshold.min' => 'reCAPTCHA v3 分数阈值不能小于0',
            'recaptcha_v3_score_threshold.max' => 'reCAPTCHA v3 分数阈值不能大于1',
            'deposit_min_amount.max' => '充值最低金额不能大于2147483647分',
            'deposit_max_amount.max' => '充值最高金额不能大于2147483647分',
            'deposit_bonus.max' => '充值赠送档位不能超过20个',
            'deposit_bonus.*.regex' => '充值赠送格式不正确，应为“门槛:赠送”（如 100:10），数字最多7位整数、2位小数'
        ];
    }
}
