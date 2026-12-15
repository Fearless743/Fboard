<?php

namespace App\Observers;

use App\Models\Plan;

/**
 * 重置时间按规则实时计算，套餐修改重置方式不再需要回写用户数据。
 */
class PlanObserver
{
    public function updated(Plan $plan): void
    {
        // no-op: next_reset_at 已移除，重置时间实时计算。
    }
}
