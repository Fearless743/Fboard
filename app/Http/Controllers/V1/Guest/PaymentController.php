<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\Plugin\HookManager;

class PaymentController extends Controller
{
    public function notify($method, $uuid, Request $request)
    {
        HookManager::call('payment.notify.before', [$method, $uuid, $request]);
        try {
            // method 必须与 uuid 所属支付行的 payment 字段一致：PaymentService 按 uuid
            // 载入配置、按 method 选插件，两者未绑定时异种行配置会让目标插件以空密钥
            // 验签，攻击者可自算签名伪造回调入账。
            $paymentBinding = Payment::where('uuid', $uuid)->first();
            if (!$paymentBinding || (string) $paymentBinding->payment !== (string) $method) {
                Log::warning('payment notify: method/uuid mismatch', ['method' => $method]);
                HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                return $this->fail([422, 'verify error']);
            }
            $paymentService = new PaymentService($method, null, $uuid);
            $verify = $paymentService->notify($request->input());
            if (!is_array($verify) || !isset($verify['trade_no'], $verify['callback_no'])) {
                // 插件 notify() 可能只返回 true；缺少交易号/回调号时不能继续 handle，
                // 否则会触发 undefined index 并让回调处理失败、订单不开通。
                Log::warning('payment notify: invalid verification result', ['method' => $method]);
                HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                return $this->fail([422, 'verify error']);
            }
            // 部分插件在验签后返回 paid_amount（分）；此处再与订单应付比对，防少付入账
            if (is_array($verify) && array_key_exists('trade_no', $verify)) {
                $orderPreview = Order::where('trade_no', $verify['trade_no'])->first();
                if ($orderPreview && array_key_exists('paid_amount', $verify)) {
                    $expected = (int) $orderPreview->total_amount + (int) ($orderPreview->handling_amount ?? 0);
                    $paid = (int) $verify['paid_amount'];
                    if ($paid < $expected) {
                        Log::warning('payment notify: underpayment', [
                            'trade_no' => $verify['trade_no'],
                            'paid' => $paid,
                            'expected' => $expected,
                            'method' => $method,
                        ]);
                        HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                        return $this->fail([422, 'amount mismatch']);
                    }
                }
            }
            HookManager::call('payment.notify.verified', $verify);
            if (!$this->handle($verify['trade_no'], $verify['callback_no'], $paymentBinding->id)) {
                return $this->fail([400, 'handle error']);
            }
            return (isset($verify['custom_result']) ? $verify['custom_result'] : 'success');
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, 'fail']);
        }
    }

    private function handle($tradeNo, $callbackNo, $paymentId = null): bool
    {
        $order = Order::where('trade_no', $tradeNo)->first();
        if (!$order) {
            // 必须返回 false：JsonResponse 在布尔上下文为 truthy，会导致外层
            // notify() 仍输出 success，网关停止重试且运维无法发现丢单。
            Log::warning('payment notify: order not found', ['trade_no' => $tradeNo]);
            return false;
        }
        if ($paymentId !== null && (int) ($order->payment_id ?? 0) !== (int) $paymentId) {
            // 仅告警不拒绝：checkout 在 PENDING 期间可反复调用并覆盖 payment_id
            // （V1/User/OrderController::checkout），换渠道后付旧渠道链接是合法
            // 迟到支付，且回调已通过 method/uuid 绑定与网关验签。
            Log::warning('payment notify: payment_id mismatch', [
                'trade_no' => $tradeNo,
                'order_payment_id' => $order->payment_id !== null ? (int) $order->payment_id : null,
                'callback_payment_id' => (int) $paymentId,
                'callback_no' => $callbackNo,
            ]);
        }
        $status = (int) $order->status;
        if ($status !== Order::STATUS_PENDING) {
            // 与 OrderService::paid() 语义对齐：仅 PROCESSING/COMPLETED 算重复回调幂等成功；
            // 已取消/已折抵订单收到迟到回调须告警并失败，让网关可见、运维可追。
            if (in_array($status, [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED], true)) {
                return true;
            }
            Log::warning('payment notify: late callback on non-payable order', [
                'trade_no' => $tradeNo,
                'status' => $status,
                'callback_no' => $callbackNo,
            ]);
            return false;
        }
        $orderService = new OrderService($order);
        if (!$orderService->paid($callbackNo)) {
            return false;
        }

        HookManager::call('payment.notify.success', $order);
        return true;
    }
}
