<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\NodeUserSyncJob;
use App\Jobs\OrderHandleJob;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Models\UserPlan;
use App\Services\Plugin\HookManager;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\PlanService;

class OrderService
{
    /**
     * 周期 → 相对月数（用于折抵估算；时/天为分数月）
     * 实际到期时间见 getTime()，时/天走 addHours/addDays。
     */
    const STR_TO_TIME = [
        Plan::PERIOD_HOURLY => 1 / 720,
        Plan::PERIOD_DAILY => 1 / 30,
        Plan::PERIOD_MONTHLY => 1,
        Plan::PERIOD_QUARTERLY => 3,
        Plan::PERIOD_HALF_YEARLY => 6,
        Plan::PERIOD_YEARLY => 12,
        Plan::PERIOD_TWO_YEARLY => 24,
        Plan::PERIOD_THREE_YEARLY => 36,
    ];
    public $order;
    public $user;

    public function __construct(Order $order)
    {
        $this->order = $order;
    }

    /**
     * Create an order from a request.
     *
     * @param User $user
     * @param Plan $plan
     * @param string $period
     * @param string|null $couponCode
     * @return Order
     * @throws ApiException
     */
    public static function createFromRequest(
        User $user,
        Plan $plan,
        string $period,
        ?string $couponCode = null,
    ): Order {
        $userService = app(UserService::class);
        $planService = new PlanService($plan);

        $planService->validatePurchase($user, $period);
        HookManager::call('order.create.before', [$user, $plan, $period, $couponCode]);

        return DB::transaction(function () use ($user, $plan, $period, $couponCode, $userService) {
            // 锁用户行后再查未完成订单，避免并发 save 穿过控制器检查产生多笔 PENDING
            $lockedUser = User::query()->lockForUpdate()->find($user->id);
            if (!$lockedUser) {
                throw new ApiException(__('The user does not exist'));
            }
            $user = $lockedUser;

            if ($userService->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
            }

            $newPeriod = PlanService::getPeriodKey($period);

            $order = new Order([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'period' => $newPeriod,
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => Helper::yuanToCents(optional($plan->prices)[$newPeriod] ?? 0),
                // 必须显式写入：仅靠 DB default 时，save 后内存模型 status 仍为 null，
                // 后续若直接对返回实例调 paid() 会因 status !== PENDING 被当成已处理而跳过入账。
                'status' => Order::STATUS_PENDING,
            ]);

            $orderService = new self($order);

            if ($couponCode) {
                $orderService->applyCoupon($couponCode);
            }

            $orderService->setVipDiscount($user);
            $orderService->setOrderType($user);

            // 余额抵扣会改写 total_amount / balance_amount，佣金必须按抵扣后实际应付金额计算，
            // 避免全额使用余额（实付 0）仍按原价返利导致余额重复计佣。
            if ($user->balance && $order->total_amount > 0) {
                $orderService->handleUserBalance($user, $userService);
            }

            $orderService->setInvite(user: $user);

            if (!$order->save()) {
                throw new ApiException(__('Failed to create order'));
            }

            HookManager::call('order.create.after', $order);
            // 兼容旧钩子
            HookManager::call('order.after_create', $order);

            return $order;
        });
    }

    public function open(): void
    {
        $order = $this->order;

        HookManager::call('order.open.before', $order);

        $opened = false;
        DB::transaction(function () use ($order, &$opened) {
            // 锁订单行并抢占 PROCESSING：Job 重试 / 并发 open 不得二次加 surplus_credit / 延订阅
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->first();
            if (!$locked) {
                throw new \RuntimeException('订单不存在');
            }
            $this->order = $locked;
            $order = $locked;

            if ((int) $order->status === Order::STATUS_COMPLETED) {
                return; // 已开通，幂等退出
            }
            if ((int) $order->status !== Order::STATUS_PROCESSING) {
                throw new \RuntimeException('订单状态不允许开通: ' . $order->status);
            }

            $this->user = User::lockForUpdate()->find($order->user_id);
            if (!$this->user) {
                throw new \RuntimeException('用户不存在');
            }

            // 以锁后行数据判定，避免锁前快照与落库不一致
            if (self::isDepositOrder($order)) {
                // surplus_amount 在创建时冻结赠送金额；缺失时回退现算（兼容历史单）
                $bonus = $order->surplus_amount !== null
                    ? max(0, (int) $order->surplus_amount)
                    : self::calculateDepositBonus((int) $order->total_amount);
                $credit = max(0, (int) $order->total_amount) + $bonus;
                if ($credit <= 0) {
                    throw new \RuntimeException('充值金额无效');
                }
                $this->user->balance = (int) $this->user->balance + $credit;
            } else {
                $plan = Plan::find($order->plan_id);
                if (!$plan) {
                    throw new \RuntimeException('订阅计划不存在');
                }

                if ($order->surplus_credit) {
                    $this->user->balance += $order->surplus_credit;
                }

                if ($order->surplus_order_ids) {
                    Order::whereIn('id', $order->surplus_order_ids)
                        ->where('period', '!=', Order::PERIOD_DEPOSIT)
                        ->where('type', '!=', Order::TYPE_DEPOSIT)
                        ->update(['status' => Order::STATUS_DISCOUNTED]);
                }

                $this->openMultiPlan($order, $plan);
            }

            if (!$this->user->save()) {
                throw new \RuntimeException('用户信息保存失败');
            }

            $order->status = Order::STATUS_COMPLETED;
            if (!$order->save()) {
                throw new \RuntimeException('订单信息保存失败');
            }
            $opened = true;
        }, 3);

        if (!$opened) {
            // 幂等：已是 COMPLETED 时不重复触发事件/钩子副作用
            return;
        }

        // 主表已无套餐列：observer 不会触发；开通后显式通知节点
        // （按分组并集拆多份下发，见 NodeSyncService）。
        NodeUserSyncJob::dispatch((int) $this->order->user_id, 'updated');

        HookManager::call('order.open.after', $this->order);
    }

    public static function isDepositOrder(Order $order): bool
    {
        return (string) $order->period === Order::PERIOD_DEPOSIT
            || (int) $order->type === Order::TYPE_DEPOSIT;
    }

    /**
     * 按阶梯计算充值赠送金额（单位：分）
     * 配置 deposit_bonus：数组项为 "门槛元:赠送元"，取满足门槛的最大赠送
     */
    public static function calculateDepositBonus(int $totalAmountCents): int
    {
        if ($totalAmountCents <= 0) {
            return 0;
        }

        $tiers = admin_setting('deposit_bonus', []);
        if (!is_array($tiers) || empty($tiers)) {
            $tiers = admin_setting('deposit_bounus', []);
        }
        if (!is_array($tiers) || empty($tiers)) {
            return 0;
        }

        $bonus = 0;
        foreach ($tiers as $tier) {
            if (!is_string($tier) || !str_contains($tier, ':')) {
                continue;
            }
            [$thresholdYuan, $bonusYuan] = array_pad(explode(':', $tier, 2), 2, 0);
            if (!is_numeric($thresholdYuan) || !is_numeric($bonusYuan)) {
                continue;
            }
            $thresholdCents = (int) round((float) $thresholdYuan * 100);
            $bonusCents = (int) round((float) $bonusYuan * 100);
            if ($thresholdCents < 0 || $bonusCents < 0) {
                continue;
            }
            if ($totalAmountCents >= $thresholdCents) {
                $bonus = max($bonus, $bonusCents);
            }
        }

        return $bonus;
    }


    public function setOrderType(User $user)
    {
        $order = $this->order;
        if ($order->period === Plan::PERIOD_RESET_TRAFFIC) {
            $order->type = Order::TYPE_RESET_TRAFFIC;
            return;
        }
        $this->setOrderTypeMulti($user);
    }

    /**
     * 多套餐下单类型判定（按实例，不读主表快照）。
     * - onetime 永远新购；同 plan 持有 cycle 行（不管过没过期）即续费，否则一律新购。
     * - 升级分支不可达：换套餐直接按新购下单；getSurplusValue 保持单套餐专用。
     */
    private function setOrderTypeMulti(User $user): void
    {
        $order = $this->order;
        $hasPlan = $user->getPlanEntry((int) $order->plan_id) !== null;
        $order->type = $hasPlan ? Order::TYPE_RENEWAL : Order::TYPE_NEW_PURCHASE;
    }

    public function setVipDiscount(User $user)
    {
        $order = $this->order;
        $originalTotal = (int) $order->total_amount;
        $existingDiscount = (int) $order->discount_amount;

        // 优惠券已写入 discount_amount，但尚未扣减 total。
        // VIP 折扣必须按「扣券后的剩余应付」计算，避免券+VIP 叠加超过原价导致 total 为负。
        $baseAfterCoupon = $originalTotal - $existingDiscount;
        if ($baseAfterCoupon < 0) {
            $order->discount_amount = $originalTotal;
            $order->total_amount = 0;
            return;
        }

        $vipExtra = 0;
        if ($user->discount) {
            $vipExtra = Helper::percentOfCents($baseAfterCoupon, $user->discount);
        }

        $order->discount_amount = $existingDiscount + $vipExtra;
        if ($order->discount_amount > $originalTotal) {
            $order->discount_amount = $originalTotal;
        }
        $order->total_amount = max(0, $originalTotal - (int) $order->discount_amount);
    }

    public function setInvite(User $user): void
    {
        $order = $this->order;
        if ($user->invite_user_id && ($order->total_amount <= 0))
            return;
        $order->invite_user_id = $user->invite_user_id;
        $inviter = User::find($user->invite_user_id);
        if (!$inviter)
            return;
        $commissionType = (int) $inviter->commission_type;
        if ($commissionType === User::COMMISSION_TYPE_SYSTEM) {
            $commissionType = (bool) admin_setting('commission_first_time_enable', true) ? User::COMMISSION_TYPE_ONETIME : User::COMMISSION_TYPE_PERIOD;
        }
        $isCommission = false;
        switch ($commissionType) {
            case User::COMMISSION_TYPE_PERIOD:
                $isCommission = true;
                break;
            case User::COMMISSION_TYPE_ONETIME:
                $isCommission = !$this->haveValidOrder($user);
                break;
        }

        if (!$isCommission)
            return;
        // total_amount 此时应为余额/优惠抵扣后的实际应付金额（整数分）
        // 必须用整数运算：699 * 20% = 139.8，float 写入 MySQL INTEGER 在严格模式下会失败
        $rate = $inviter->commission_rate
            ? $inviter->commission_rate
            : admin_setting('invite_commission', 10);
        $order->commission_balance = Helper::percentOfCents((int) $order->total_amount, $rate);
    }

    private function haveValidOrder(User $user): Order|null
    {
        // 余额充值不算「有效套餐订单」，避免阻断首单返佣
        return Order::where('user_id', $user->id)
            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
            ->where('period', '!=', Order::PERIOD_DEPOSIT)
            ->where('type', '!=', Order::TYPE_DEPOSIT)
            ->first();
    }

    public function paid(string $callbackNo)
    {
        // 行锁 + 事务内二次确认 status，避免并发回调/手动入账双开订阅。
        // open/Job 放在事务外，避免与 OrderHandleJob 的 lockForUpdate 嵌套死锁。
        try {
            $claimed = DB::transaction(function () use ($callbackNo) {
                $order = Order::query()
                    ->whereKey($this->order->id)
                    ->lockForUpdate()
                    ->first();
                if (!$order) {
                    return false;
                }
                $this->order = $order;

                if ((int) $order->status !== Order::STATUS_PENDING) {
                    return 'already';
                }

                HookManager::call('order.paid.before', $order);

                $order->status = Order::STATUS_PROCESSING;
                $order->paid_at = time();
                $order->callback_no = $callbackNo;
                if (!$order->save()) {
                    return false;
                }

                return true;
            });
        } catch (\Exception $e) {
            Log::error($e);
            return false;
        }

        if ($claimed === 'already') {
            return true;
        }
        if ($claimed !== true) {
            return false;
        }

        try {
            OrderHandleJob::dispatchSync($this->order->trade_no);
        } catch (\Exception $e) {
            Log::error($e);
            return false;
        }

        HookManager::call('order.paid.after', $this->order);
        return true;
    }

    public function cancel(): bool
    {
        $order = $this->order;
        // 仅待支付可取消；避免重复 cancel 把 limit_use / 余额回滚多次
        if ((int) $order->status !== Order::STATUS_PENDING) {
            return (int) $order->status === Order::STATUS_CANCELLED;
        }

        HookManager::call('order.cancel.before', $order);
        try {
            return DB::transaction(function () {
                // 行锁 + 二次 status：paid 已抢 PROCESSING 后，旧模型 cancel 不得覆盖并退余额
                $order = Order::query()->whereKey($this->order->id)->lockForUpdate()->first();
                if (!$order) {
                    return false;
                }
                $this->order = $order;

                if ((int) $order->status !== Order::STATUS_PENDING) {
                    return (int) $order->status === Order::STATUS_CANCELLED;
                }

                $order->status = Order::STATUS_CANCELLED;
                if (!$order->save()) {
                    throw new \Exception('Failed to save order status.');
                }
                if ($order->balance_amount) {
                    $userService = new UserService();
                    if (!$userService->addBalance($order->user_id, $order->balance_amount)) {
                        throw new \Exception('Failed to add balance.');
                    }
                }
                // 下单时 CouponService::use 已扣减 limit_use；取消待支付订单须回滚，
                // 否则限量券会被空耗（用户未实际完成支付）。
                if ($order->coupon_id) {
                    $coupon = Coupon::query()->lockForUpdate()->find($order->coupon_id);
                    if ($coupon && $coupon->limit_use !== null) {
                        $coupon->limit_use = (int) $coupon->limit_use + 1;
                        if (!$coupon->save()) {
                            throw new \Exception('Failed to restore coupon limit_use.');
                        }
                    }
                }
                HookManager::call('order.cancel.after', $order);
                return true;
            });
        } catch (\Exception $e) {
            Log::error($e);
            return false;
        }
    }

    /**
     * 多套餐开通：直接读写 v2_user.plans（调用时用户行已加锁）。
     */
    private function openMultiPlan(Order $order, Plan $plan): void
    {
        if ((int) $order->type === Order::TYPE_UPGRADE) {
            throw new \RuntimeException('多套餐模式下不支持升级折抵，请按新购下单');
        }

        $now = time();
        $entries = $this->user->getPlanEntries();
        $orderPlanId = (int) $plan->id;

        if ((string) $order->period === Plan::PERIOD_RESET_TRAFFIC) {
            $this->resetPlanByOrder($order, $plan, $entries, $now);
            return;
        }

        $quota = (int) $plan->transfer_enable * 1073741824;
        $period = (string) $order->period;
        $existingIndex = null;
        foreach ($entries as $i => $entry) {
            if ($entry->plan_id === $orderPlanId) {
                $existingIndex = $i;
                break;
            }
        }

        // 购买其他套餐时清理：已过期套餐、已耗尽的永久套餐（当前订单 plan 除外）。
        $entries = array_values(array_filter($entries, function (UserPlan $entry) use ($orderPlanId, $now) {
            if ($entry->plan_id === $orderPlanId) {
                return true;
            }
            $expired = $entry->expired_at !== null && $entry->expired_at <= $now;
            $permanentExhausted = $entry->expired_at === null && $entry->isExhausted();
            return !$expired && !$permanentExhausted;
        }));

        if ($existingIndex === null) {
            $entry = new UserPlan();
            $entry->plan_id = $orderPlanId;
            $entry->group_id = (int) $plan->group_id;
            $entry->order_ids = [(int) $order->id];
            $entry->transfer_enable = $quota;
            $entry->u = 0;
            $entry->d = 0;
            $entry->expired_at = $period === Plan::PERIOD_ONETIME ? null : $this->getTime($period, $now);
            $entry->last_reset_at = null;
            $entry->speed_limit = $plan->speed_limit;
            $entry->device_limit = $plan->device_limit;
            $entry->sort_order = 0;
            $entry->created_at = $now;
            $entry->updated_at = $now;
            $entries[] = $entry;
        } else {
            $entry = $entries[$existingIndex];
            if ($entry->isActive($now)) {
                $entry->transfer_enable += $quota;
                if ($period === Plan::PERIOD_ONETIME) {
                    $entry->expired_at = null;
                } else {
                    $base = $entry->expired_at ?? $now;
                    $entry->expired_at = $this->getTime($period, $base);
                }
            } else {
                $entry->transfer_enable = $quota;
                $entry->u = 0;
                $entry->d = 0;
                $entry->last_reset_at = null;
                $entry->expired_at = $period === Plan::PERIOD_ONETIME ? null : $this->getTime($period, $now);
            }
            $entry->group_id = (int) $plan->group_id;
            $entry->speed_limit = $plan->speed_limit;
            $entry->device_limit = $plan->device_limit;
            $entry->appendOrderId((int) $order->id);
            $entry->updated_at = $now;
            $entries[$existingIndex] = $entry;
        }

        if (!UserPlan::isEnabled()) {
            // 单套餐模式：替换其它有效套餐（标记为立即过期，随后按清理规则移除）。
            foreach ($entries as $entry) {
                if ($entry->plan_id !== $orderPlanId && $entry->isActive($now)) {
                    $entry->expired_at = $now;
                    $entry->updated_at = $now;
                }
            }
            $entries = array_values(array_filter($entries, fn (UserPlan $e) => $e->plan_id === $orderPlanId));
        }

        $this->user->putPlanEntries($entries);
    }

    /**
     * 重置包：只清零订单 plan 对应且未过期的套餐，追加 order_ids。
     */
    private function resetPlanByOrder(Order $order, Plan $plan, array $entries, int $now): void
    {
        $index = null;
        foreach ($entries as $i => $entry) {
            if ($entry->plan_id === (int) $plan->id) {
                $index = $i;
                break;
            }
        }
        if ($index === null || !$entries[$index]->isActive($now)) {
            throw new \RuntimeException('该套餐不存在或已过期，无法重置');
        }
        $entry = $entries[$index];
        $oldU = $entry->u;
        $oldD = $entry->d;
        $entry->u = 0;
        $entry->d = 0;
        $entry->last_reset_at = $now;
        $entry->appendOrderId((int) $order->id);
        $entry->updated_at = $now;
        $entries[$index] = $entry;
        $this->user->putPlanEntries($entries);

        TrafficResetLog::create([
            'user_id' => $this->user->id,
            'reset_type' => TrafficResetLog::TYPE_PURCHASE,
            'reset_time' => now(),
            'old_upload' => $oldU,
            'old_download' => $oldD,
            'old_total' => $oldU + $oldD,
            'new_upload' => 0,
            'new_download' => 0,
            'new_total' => 0,
            'trigger_source' => TrafficResetLog::SOURCE_ORDER,
            'metadata' => ['plan_id' => $entry->plan_id],
        ]);
    }

    /**
     * 计算套餐到期时间
     * @param string $periodKey
     * @param int $timestamp
     * @return int
     * @throws ApiException
     */
    private function getTime(string $periodKey, ?int $timestamp = null): int
    {
        $timestamp = $timestamp < time() ? time() : $timestamp;
        $periodKey = PlanService::getPeriodKey($periodKey);
        $base = Carbon::createFromTimestamp($timestamp);

        // 时/天用精确加减，避免分数月带来的日历误差
        return match ($periodKey) {
            Plan::PERIOD_HOURLY => $base->addHours(1)->timestamp,
            Plan::PERIOD_DAILY => $base->addDays(1)->timestamp,
            Plan::PERIOD_MONTHLY,
            Plan::PERIOD_QUARTERLY,
            Plan::PERIOD_HALF_YEARLY,
            Plan::PERIOD_YEARLY,
            Plan::PERIOD_TWO_YEARLY,
            Plan::PERIOD_THREE_YEARLY => $base->addMonths((int) self::STR_TO_TIME[$periodKey])->timestamp,
            default => throw new ApiException('无效的套餐周期'),
        };
    }

    protected function applyCoupon(string $couponCode): void
    {
        $couponService = new CouponService($couponCode);
        if (!$couponService->use($this->order)) {
            throw new ApiException(__('Coupon failed'));
        }
        $this->order->coupon_id = $couponService->getId();
    }

    /**
     * Summary of handleUserBalance
     * @param User $user
     * @param UserService $userService
     * @return void
     */
    protected function handleUserBalance(User $user, UserService $userService): void
    {
        // 事务内重新锁行读取余额，避免并发下单用内存中的旧 balance 重复抵扣。
        $fresh = User::query()->lockForUpdate()->find($this->order->user_id);
        if (!$fresh) {
            throw new ApiException(__('The user does not exist'));
        }
        $available = (int) $fresh->balance;
        $payable = (int) $this->order->total_amount;

        if ($available <= 0) {
            return;
        }

        if ($available >= $payable) {
            if (!$userService->addBalance($this->order->user_id, -$payable)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $payable;
            $this->order->total_amount = 0;
        } else {
            if (!$userService->addBalance($this->order->user_id, -$available)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $available;
            $this->order->total_amount = $payable - $available;
        }
        // 同步调用方持有的 user 模型，避免后续逻辑读到旧余额
        $user->balance = $available - (int) $this->order->balance_amount;
    }
}
