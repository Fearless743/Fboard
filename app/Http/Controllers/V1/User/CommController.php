<?php

namespace App\Http\Controllers\V1\User;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Utils\Dict;
use Illuminate\Http\Request;

class CommController extends Controller
{
    public function config()
    {
        // 充值上下限单位为分；配置无效（min<1 或 max<min）时与 create 同样 fail-closed，下发 deposit_enable=0 隐藏入口
        $depositMinAmount = (int) admin_setting('deposit_min_amount', 100);
        $depositMaxAmount = (int) admin_setting('deposit_max_amount', 999999900);
        $depositEnable = ($depositMinAmount < 1 || $depositMaxAmount < $depositMinAmount)
            ? 0
            : (int) admin_setting('deposit_enable', 1);
        // 赠送阶梯为「门槛元:赠送元」字符串数组（元口径），空/非数组时回退历史拼写 key，与 OrderService::calculateDepositBonus 一致
        $depositBonus = admin_setting('deposit_bonus', []);
        if (!is_array($depositBonus) || empty($depositBonus)) {
            $depositBonus = admin_setting('deposit_bounus', []);
        }
        if (!is_array($depositBonus)) {
            $depositBonus = [];
        }

        $data = [
            'is_telegram' => (int)admin_setting('telegram_bot_enable', 0),
            'telegram_discuss_link' => admin_setting('telegram_discuss_link'),
            'stripe_pk' => admin_setting('stripe_pk_live'),
            'withdraw_methods' => admin_setting('commission_withdraw_method', Dict::WITHDRAW_METHOD_WHITELIST_DEFAULT),
            'withdraw_close' => (int)admin_setting('withdraw_close_enable', 0),
            'currency' => admin_setting('currency', 'CNY'),
            'currency_symbol' => admin_setting('currency_symbol', '¥'),
            'commission_distribution_enable' => (int)admin_setting('commission_distribution_enable', 0),
            'commission_distribution_l1' => admin_setting('commission_distribution_l1'),
            'commission_distribution_l2' => admin_setting('commission_distribution_l2'),
            'commission_distribution_l3' => admin_setting('commission_distribution_l3'),
            'deposit_enable' => $depositEnable,
            'deposit_min_amount' => $depositMinAmount,
            'deposit_max_amount' => $depositMaxAmount,
            'deposit_bonus' => $depositBonus,
        ];
        return $this->success($data);
    }

    public function getStripePublicKey(Request $request)
    {
        $request->validate(['id' => 'required|integer']);
        $payment = Payment::where('id', $request->input('id'))
            ->where('payment', 'StripeCredit')
            ->where('enable', 1)
            ->first();
        if (!$payment) throw new ApiException('payment is not found');
        return $this->success($payment->config['stripe_pk_live'] ?? null);
    }
}
