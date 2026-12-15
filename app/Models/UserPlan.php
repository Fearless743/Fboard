<?php

namespace App\Models;

/**
 * 用户持有的单个套餐（v2_user.plans JSON 数组中的一项，值对象）。
 *
 * 同一用户同一 plan_id 只有一条记录；套餐数据唯一来源是 v2_user.plans。
 */
class UserPlan
{
    public int $plan_id = 0;
    public int $group_id = 0;
    /** @var array<int> */
    public array $order_ids = [];
    public int $transfer_enable = 0;
    public int $u = 0;
    public int $d = 0;
    public ?int $expired_at = null;
    public ?int $last_reset_at = null;
    public ?int $speed_limit = null;
    public ?int $device_limit = null;
    public int $sort_order = 0;
    public int $created_at = 0;
    public int $updated_at = 0;

    /**
     * 多套餐业务开关（admin_setting multi_plan_enable，默认关闭）。
     */
    public static function isEnabled(): bool
    {
        return (int) admin_setting('multi_plan_enable', 0) === 1;
    }

    /**
     * 是否允许用户手动调整扣减顺序。
     */
    public static function isUserSortEnabled(): bool
    {
        return self::isEnabled()
            && (int) admin_setting('multi_plan_user_sort_enable', 0) === 1;
    }

    /**
     * 扣减顺序：手动排序生效时 sort_order 非 0 优先（小在前），
     * 再按 expired_at 升序（永久最后）、created_at 升序、plan_id 升序。
     * @param array<int, UserPlan> $entries
     * @return array<int, UserPlan>
     */
    public static function sortForDeduction(array $entries): array
    {
        $sortEnabled = self::isUserSortEnabled();
        usort($entries, function (UserPlan $a, UserPlan $b) use ($sortEnabled) {
            if ($sortEnabled) {
                $aRank = $a->sort_order === 0 ? 1 : 0;
                $bRank = $b->sort_order === 0 ? 1 : 0;
                if ($aRank !== $bRank) {
                    return $aRank <=> $bRank;
                }
                if ($a->sort_order !== $b->sort_order) {
                    return $a->sort_order <=> $b->sort_order;
                }
            }
            $aExp = $a->expired_at === null ? 1 : 0;
            $bExp = $b->expired_at === null ? 1 : 0;
            if ($aExp !== $bExp) {
                return $aExp <=> $bExp;
            }
            if ($a->expired_at !== $b->expired_at) {
                return $a->expired_at <=> $b->expired_at;
            }
            if ($a->created_at !== $b->created_at) {
                return $a->created_at <=> $b->created_at;
            }
            return $a->plan_id <=> $b->plan_id;
        });
        return $entries;
    }

    public static function fromArray(array $data): self
    {
        $item = new self();
        $item->plan_id = (int) ($data['plan_id'] ?? 0);
        $item->group_id = (int) ($data['group_id'] ?? 0);
        $orderIds = $data['order_ids'] ?? [];
        $item->order_ids = is_array($orderIds)
            ? array_values(array_unique(array_map('intval', $orderIds)))
            : [];
        $item->transfer_enable = (int) ($data['transfer_enable'] ?? 0);
        $item->u = (int) ($data['u'] ?? 0);
        $item->d = (int) ($data['d'] ?? 0);
        $item->expired_at = array_key_exists('expired_at', $data) && $data['expired_at'] !== null
            ? (int) $data['expired_at'] : null;
        $item->last_reset_at = array_key_exists('last_reset_at', $data) && $data['last_reset_at'] !== null
            ? (int) $data['last_reset_at'] : null;
        $item->speed_limit = array_key_exists('speed_limit', $data) && $data['speed_limit'] !== null
            ? (int) $data['speed_limit'] : null;
        $item->device_limit = array_key_exists('device_limit', $data) && $data['device_limit'] !== null
            ? (int) $data['device_limit'] : null;
        $item->sort_order = (int) ($data['sort_order'] ?? 0);
        $item->created_at = (int) ($data['created_at'] ?? 0);
        $item->updated_at = (int) ($data['updated_at'] ?? 0);

        return $item;
    }

    public function toArray(): array
    {
        return [
            'plan_id' => $this->plan_id,
            'group_id' => $this->group_id,
            'order_ids' => array_values(array_unique(array_map('intval', $this->order_ids))),
            'transfer_enable' => $this->transfer_enable,
            'u' => $this->u,
            'd' => $this->d,
            'expired_at' => $this->expired_at,
            'last_reset_at' => $this->last_reset_at,
            'speed_limit' => $this->speed_limit,
            'device_limit' => $this->device_limit,
            'sort_order' => $this->sort_order,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    public function isActive(?int $now = null): bool
    {
        return $this->expired_at === null || $this->expired_at > ($now ?? time());
    }

    public function isExhausted(): bool
    {
        return $this->u + $this->d >= $this->transfer_enable;
    }

    public function getRemainingTraffic(): int
    {
        return max(0, $this->transfer_enable - $this->u - $this->d);
    }

    public function getUsedTraffic(): int
    {
        return $this->u + $this->d;
    }

    public function appendOrderId(int $orderId): void
    {
        if (!in_array($orderId, $this->order_ids, true)) {
            $this->order_ids[] = $orderId;
        }
    }
}
