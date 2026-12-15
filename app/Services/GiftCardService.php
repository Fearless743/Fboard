<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Http\Resources\PlanResource;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\GiftCardUsage;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Models\UserPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GiftCardService
{
    // redeem 事务内需 lockForUpdate 后替换为锁定行，不能用 readonly
    protected GiftCardCode $code;
    protected readonly GiftCardTemplate $template;
    protected ?User $user = null;

    public function __construct(string $code)
    {
        $this->code = GiftCardCode::where('code', $code)->first()
            ?? throw new ApiException('兑换码不存在');

        $this->template = $this->code->template;
    }

    /**
     * 设置使用用户
     */
    public function setUser(User $user): self
    {
        $this->user = $user;
        return $this;
    }

    /**
     * 验证兑换码
     */
    public function validate(): self
    {
        $this->validateIsActive();

        $eligibility = $this->checkUserEligibility();
        if (!$eligibility['can_redeem']) {
            throw new ApiException($eligibility['reason']);
        }

        return $this;
    }

    /**
     * 验证礼品卡本身是否可用 (不检查用户条件)
     * @throws ApiException
     */
    public function validateIsActive(): self
    {
        if (!$this->template->isAvailable()) {
            throw new ApiException('该礼品卡类型已停用');
        }

        if (!$this->code->isAvailable()) {
            throw new ApiException('兑换码不可用：' . $this->code->status_name);
        }
        return $this;
    }

    /**
     * 检查用户是否满足兑换条件 (不抛出异常)
     */
    public function checkUserEligibility(): array
    {
        if (!$this->user) {
            return [
                'can_redeem' => false,
                'reason' => '用户信息未提供'
            ];
        }

        if (!$this->template->checkUserConditions($this->user)) {
            return [
                'can_redeem' => false,
                'reason' => '您不满足此礼品卡的使用条件'
            ];
        }

        if (!$this->template->checkUsageLimit($this->user)) {
            return [
                'can_redeem' => false,
                'reason' => '您已达到此礼品卡的使用限制'
            ];
        }

        return ['can_redeem' => true, 'reason' => null];
    }

    /**
     * 使用礼品卡
     */
    public function redeem(array $options = []): array
    {
        if (!$this->user) {
            throw new ApiException('未设置使用用户');
        }

        return DB::transaction(function () use ($options) {
            // 行锁 + 事务内二次校验：构造时已加载的 code 可能过期/被并发兑掉。
            $locked = GiftCardCode::query()
                ->whereKey($this->code->id)
                ->lockForUpdate()
                ->first();
            if (!$locked) {
                throw new ApiException('兑换码不存在');
            }
            $this->code = $locked;

            if (!$this->template->isAvailable()) {
                throw new ApiException('该礼品卡类型已停用');
            }
            if (!$this->code->isAvailable()) {
                throw new ApiException('兑换码不可用：' . $this->code->status_name);
            }

            $eligibility = $this->checkUserEligibility();
            if (!$eligibility['can_redeem']) {
                throw new ApiException($eligibility['reason']);
            }

            $actualRewards = $this->template->calculateActualRewards($this->user);

            if ($this->template->type === GiftCardTemplate::TYPE_MYSTERY) {
                $this->code->setActualRewards($actualRewards);
            }

            $this->giveRewards($actualRewards);

            $inviteRewards = null;
            if ($this->user->invite_user_id && isset($actualRewards['invite_reward_rate'])) {
                $inviteRewards = $this->giveInviteRewards($actualRewards);
            }

            // markAsUsed 内再按 usage_count/max_usage 原子推进，防 max_usage>1 的竞态
            if (!$this->code->markAsUsed($this->user)) {
                throw new ApiException('兑换码使用失败');
            }

            GiftCardUsage::createRecord(
                $this->code,
                $this->user,
                $actualRewards,
                array_merge($options, [
                    'invite_rewards' => $inviteRewards,
                    'multiplier' => $this->calculateMultiplier(),
                ])
            );

            $redeemedUserId = $this->user->id;

            return [
                'rewards' => $actualRewards,
                'invite_rewards' => $inviteRewards,
                'code' => $this->code->code,
                'template_name' => $this->template->name,
                'sync_user_id' => $redeemedUserId,
            ];
        }, 3);
    }

    /**
     * 发放奖励
     */
    protected function giveRewards(array $rewards): void
    {
        $userService = app(UserService::class);

        // 用户行锁：并发兑两张不同码时 transfer_enable/device_limit 读改写不得丢失更新
        $lockedUser = User::query()->lockForUpdate()->find($this->user->id);
        if (!$lockedUser) {
            throw new ApiException('用户不存在');
        }
        $this->user = $lockedUser;

        if (isset($rewards['balance']) && $rewards['balance'] > 0) {
            if (!$userService->addBalance($this->user->id, $rewards['balance'])) {
                throw new ApiException('余额发放失败');
            }
            $this->user->refresh();
        }

        // 套餐卡的流量/设备数由 grantPlan 统一落到该 plan 行（只加一次）；
        // 非套餐卡才走独立奖励行（首个有效 cycle 行，无行回退主表）。
        $giftPlan = isset($rewards['plan_id']) ? Plan::find($rewards['plan_id']) : null;

        if (isset($rewards['transfer_enable']) && $rewards['transfer_enable'] > 0 && !$giftPlan) {
            $this->grantTransfer($rewards['transfer_enable']);
        }

        if (isset($rewards['device_limit']) && $rewards['device_limit'] > 0 && !$giftPlan) {
            $this->grantDeviceLimit($rewards['device_limit']);
        }

        if (isset($rewards['reset_package']) && $rewards['reset_package']) {
            $this->grantResetPackage($rewards);
        }

        if ($giftPlan) {
            $this->grantPlan($giftPlan, $rewards);
        } else {
            // 只有在不是套餐卡的情况下，才处理独立的有效期奖励
            if (isset($rewards['expire_days']) && $rewards['expire_days'] > 0) {
                $this->grantExpireDays($rewards['expire_days']);
            }
        }

        // 保存用户更改
        if (!$this->user->save()) {
            throw new ApiException('用户信息更新失败');
        }
    }

    /**
     * 取目标套餐：指定 plan 则找或建该 plan 一条；否则取扣减顺序首个有效套餐。
     */
    private function resolveGiftRow(?Plan $plan): ?UserPlan
    {
        $entries = $this->user->getPlanEntries();
        $now = time();
        if ($plan) {
            foreach ($entries as $entry) {
                if ($entry->plan_id === (int) $plan->id) {
                    return $entry;
                }
            }
            $entry = new UserPlan();
            $entry->plan_id = (int) $plan->id;
            $entry->group_id = (int) $plan->group_id;
            $entry->order_ids = [];
            $entry->transfer_enable = (int) $plan->transfer_enable * 1073741824;
            $entry->u = 0;
            $entry->d = 0;
            $entry->expired_at = null;
            $entry->last_reset_at = null;
            $entry->speed_limit = $plan->speed_limit;
            $entry->device_limit = $plan->device_limit;
            $entry->sort_order = 0;
            $entry->created_at = $now;
            $entry->updated_at = $now;
            $entries[] = $entry;
            $this->user->putPlanEntries($entries);
            $this->user->save();
            return $entry;
        }

        $active = array_values(array_filter($entries, fn (UserPlan $e) => $e->isActive($now)));
        $ordered = UserPlan::sortForDeduction($active);
        return $ordered[0] ?? null;
    }

    private function updateGiftEntry(int $planId, callable $mutator): void
    {
        $entries = $this->user->getPlanEntries();
        foreach ($entries as $i => $entry) {
            if ($entry->plan_id === $planId) {
                $mutator($entry);
                $entry->updated_at = time();
                $entries[$i] = $entry;
                $this->user->putPlanEntries($entries);
                $this->user->save();
                return;
            }
        }
    }

    private function grantTransfer(int $bytes): void
    {
        $row = $this->resolveGiftRow(null);
        if ($row) {
            $this->updateGiftEntry($row->plan_id, function (UserPlan $entry) use ($bytes) {
                $entry->transfer_enable += $bytes;
            });
        }
    }

    private function grantDeviceLimit(int $count): void
    {
        $row = $this->resolveGiftRow(null);
        if ($row) {
            $this->updateGiftEntry($row->plan_id, function (UserPlan $entry) use ($count) {
                $entry->device_limit = ((int) $entry->device_limit) + $count;
            });
        }
    }

    private function grantResetPackage(array $rewards): void
    {
        $plan = isset($rewards['plan_id']) ? Plan::find($rewards['plan_id']) : null;
        $row = $this->resolveGiftRow($plan);
        if (!$row) {
            return;
        }
        $now = time();
        $oldU = $row->u;
        $oldD = $row->d;
        $this->updateGiftEntry($row->plan_id, function (UserPlan $entry) use ($now) {
            $entry->u = 0;
            $entry->d = 0;
            $entry->last_reset_at = $now;
        });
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
            'trigger_source' => TrafficResetLog::SOURCE_GIFT_CARD,
            'metadata' => ['plan_id' => $row->plan_id],
        ]);
    }

    private function grantPlan(Plan $plan, array $rewards): void
    {
        $row = $this->resolveGiftRow($plan);
        if (!$row) {
            return;
        }
        $now = time();
        $validityDays = (int) ($rewards['plan_validity_days'] ?? 0);
        $extraTransfer = (int) ($rewards['transfer_enable'] ?? 0);
        $this->updateGiftEntry($row->plan_id, function (UserPlan $entry) use ($plan, $validityDays, $extraTransfer, $now) {
            $entry->group_id = (int) $plan->group_id;
            $entry->speed_limit = $plan->speed_limit;
            $entry->device_limit = $plan->device_limit;
            if ($validityDays > 0) {
                $base = $entry->expired_at ? max((int) $entry->expired_at, $now) : $now;
                $entry->expired_at = $base + $validityDays * 86400;
            }
            if ($extraTransfer > 0) {
                $entry->transfer_enable += $extraTransfer;
            }
        });
    }

    private function grantExpireDays(int $days): void
    {
        $row = $this->resolveGiftRow(null);
        if (!$row) {
            return;
        }
        $now = time();
        $this->updateGiftEntry($row->plan_id, function (UserPlan $entry) use ($days, $now) {
            $base = $entry->expired_at ? max((int) $entry->expired_at, $now) : $now;
            $entry->expired_at = $base + $days * 86400;
        });
    }

    /**
     * 发放邀请人奖励
     */
    protected function giveInviteRewards(array $rewards): ?array
    {
        if (!$this->user->invite_user_id) {
            return null;
        }

        // 行锁：并发兑换/下单/流量上报时，邀请人的 plans 读改写不得丢失更新。
        $inviteUser = User::query()->lockForUpdate()->find($this->user->invite_user_id);
        if (!$inviteUser) {
            return null;
        }

        $rate = $rewards['invite_reward_rate'] ?? 0.2;
        $inviteRewards = [];

        $userService = app(UserService::class);

        // 邀请人余额奖励
        if (isset($rewards['balance']) && $rewards['balance'] > 0) {
            $inviteBalance = intval($rewards['balance'] * $rate);
            if ($inviteBalance > 0) {
                $userService->addBalance($inviteUser->id, $inviteBalance);
                $inviteRewards['balance'] = $inviteBalance;
            }
        }

        // 邀请人流量奖励
        if (isset($rewards['transfer_enable']) && $rewards['transfer_enable'] > 0) {
            $inviteTransfer = intval($rewards['transfer_enable'] * $rate);
            if ($inviteTransfer > 0) {
                $entries = $inviteUser->getPlanEntries();
                $active = array_values(array_filter($entries, fn (UserPlan $e) => $e->isActive()));
                $ordered = UserPlan::sortForDeduction($active);
                if (!empty($ordered)) {
                    $target = $ordered[0]->plan_id;
                    foreach ($entries as $i => $entry) {
                        if ($entry->plan_id === $target) {
                            $entry->transfer_enable += $inviteTransfer;
                            $entry->updated_at = time();
                            $entries[$i] = $entry;
                            break;
                        }
                    }
                    $inviteUser->putPlanEntries($entries);
                    $inviteUser->save();
                }
                $inviteRewards['transfer_enable'] = $inviteTransfer;
            }
        }

        return $inviteRewards;
    }

    /**
     * 计算倍率
     */
    protected function calculateMultiplier(): float
    {
        return $this->getFestivalBonus();
    }

    /**
     * 获取节日加成倍率
     */
    private function getFestivalBonus(): float
    {
        $festivalConfig = $this->template->special_config ?? [];
        $now = time();

        if (
            isset($festivalConfig['start_time'], $festivalConfig['end_time']) &&
            $now >= $festivalConfig['start_time'] &&
            $now <= $festivalConfig['end_time']
        ) {
            return $festivalConfig['festival_bonus'] ?? 1.0;
        }

        return 1.0;
    }

    /**
     * 获取兑换码信息（不包含敏感信息）
     */
    public function getCodeInfo(): array
    {
        $info = [
            'code' => $this->code->code,
            'template' => [
                'name' => $this->template->name,
                'description' => $this->template->description,
                'type' => $this->template->type,
                'type_name' => $this->template->type_name,
                'icon' => $this->template->icon,
                'background_image' => $this->template->background_image,
                'theme_color' => $this->template->theme_color,
            ],
            'status' => $this->code->status,
            'status_name' => $this->code->status_name,
            'expires_at' => $this->code->expires_at,
            'usage_count' => $this->code->usage_count,
            'max_usage' => $this->code->max_usage,
        ];
        if ($this->template->type === GiftCardTemplate::TYPE_PLAN) {
            $plan = Plan::find($this->code->template->rewards['plan_id']);
            if ($plan) {
                $info['plan_info'] = PlanResource::make($plan)->toArray(request());
            }
        }
        return $info;
    }

    /**
     * 预览奖励（不实际发放）
     */
    public function previewRewards(): array
    {
        if (!$this->user) {
            throw new ApiException('未设置使用用户');
        }

        return $this->template->calculateActualRewards($this->user);
    }

    /**
     * 获取兑换码
     */
    public function getCode(): GiftCardCode
    {
        return $this->code;
    }

    /**
     * 获取模板
     */
    public function getTemplate(): GiftCardTemplate
    {
        return $this->template;
    }

    /**
     * 记录日志
     */
    protected function logUsage(string $action, array $data = []): void
    {
        Log::info('礼品卡使用记录', [
            'action' => $action,
            'code' => $this->code->code,
            'template_id' => $this->template->id,
            'user_id' => $this->user?->id,
            'data' => $data,
            'ip' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
