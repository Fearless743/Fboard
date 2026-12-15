<?php

namespace App\Services;

use App\Jobs\NodeUserSyncJob;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Models\UserPlan;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\Plugin\HookManager;

/**
 * 流量重置（多套餐：每个套餐独立按规则实时计算是否到重置时间，不再存储 next_reset_at）。
 */
class TrafficResetService
{
    public function checkAndReset(User $user, string $triggerSource = TrafficResetLog::SOURCE_AUTO, ?array $planMap = null): bool
    {
        $now = time();
        $active = $user->getActivePlanEntries($now);
        if (empty($active)) {
            return false;
        }
        if ($planMap === null) {
            $planMap = Plan::query()->whereIn('id', array_map(fn (UserPlan $e) => $e->plan_id, $active))->get()->keyBy('id')->all();
        }
        $reset = false;
        foreach ($active as $entry) {
            $plan = $planMap[$entry->plan_id] ?? null;
            // 快判：未到期直接跳过，避免每条套餐都进入事务加锁。
            if (!$plan || !$entry->isActive($now) || !$this->shouldResetInstance($entry, $now, $plan)) {
                continue;
            }
            if ($this->resetEntry($user->id, $entry->plan_id, $triggerSource, false)) {
                $reset = true;
            }
        }
        if ($reset) {
            $user->refresh();
        }
        return $reset;
    }

    /**
     * 重置单个套餐用量（统一入口：自动/手动/订单/礼品卡）。
     * force=false 时按动态规则二次确认是否到期。
     */
    public function resetEntry(int $userId, int $planId, string $triggerSource = TrafficResetLog::SOURCE_MANUAL, bool $force = true): bool
    {
        $now = time();
        $resetDone = false;

        try {
            $resetDone = DB::transaction(function () use ($userId, $planId, $triggerSource, $force, $now) {
                $user = User::query()->whereKey($userId)->lockForUpdate()->first();
                if (!$user) {
                    return false;
                }
                $entries = $user->getPlanEntries();
                $index = null;
                foreach ($entries as $i => $entry) {
                    if ($entry->plan_id === $planId) {
                        $index = $i;
                        break;
                    }
                }
                if ($index === null) {
                    return false;
                }
                $entry = $entries[$index];
                if (!$entry->isActive($now)) {
                    return false;
                }
                if (!$force && !$this->shouldResetInstance($entry, $now)) {
                    return false;
                }

                $oldUpload = $entry->u;
                $oldDownload = $entry->d;
                $entry->u = 0;
                $entry->d = 0;
                $entry->last_reset_at = $now;
                $entry->updated_at = $now;
                $entries[$index] = $entry;
                $user->putPlanEntries($entries);
                $user->last_reset_at = $now;
                $user->save();

                $plan = Plan::query()->find($entry->plan_id);
                TrafficResetLog::create([
                    'user_id' => $user->id,
                    'reset_type' => $this->getResetTypeFromPlan($plan),
                    'reset_time' => now(),
                    'old_upload' => $oldUpload,
                    'old_download' => $oldDownload,
                    'old_total' => $oldUpload + $oldDownload,
                    'new_upload' => 0,
                    'new_download' => 0,
                    'new_total' => 0,
                    'trigger_source' => $triggerSource,
                    'metadata' => [
                        'plan_id' => $entry->plan_id,
                    ],
                ]);

                return true;
            }, 3);
        } catch (\Exception $e) {
            Log::error(__('traffic_reset.reset_failed'), [
                'user_id' => $userId,
                'plan_id' => $planId,
                'error' => $e->getMessage(),
                'trigger_source' => $triggerSource,
            ]);
            return false;
        }

        if ($resetDone) {
            // 节点同步由 UserObserver 在 plans 变更提交后统一派发，避免重复 Job。
            $user = User::query()->whereKey($userId)->first(['id', 'token']);
            if ($user) {
                $this->clearUserCache($user);
                HookManager::call('traffic.reset.after', $user);
            }
        }

        return $resetDone;
    }

    /**
     * 兼容旧签名（旧调用点逐步改为 resetEntry）。
     */
    public function resetInstance(UserPlan $instance, string $triggerSource = TrafficResetLog::SOURCE_MANUAL, bool $force = true, ?int $userId = null): bool
    {
        if ($userId === null) {
            return false;
        }
        return $this->resetEntry($userId, $instance->plan_id, $triggerSource, $force);
    }

    /**
     * 套餐是否到自动重置点：有效且按规则算出的下一个重置时间已到。
     */
    public function shouldResetInstance(UserPlan $instance, ?int $now = null, ?Plan $plan = null): bool
    {
        $now ??= time();
        if (!$instance->isActive($now)) {
            return false;
        }
        $plan ??= Plan::find($instance->plan_id);
        if (!$plan) {
            return false;
        }
        $marker = $instance->last_reset_at ?? $instance->created_at ?? $now;
        $next = $this->calculateNextResetTimeForPlan($plan, $instance->expired_at, $marker);
        return $next !== null && $next->timestamp <= $now;
    }

    /**
     * 用户全部有效套餐中最早的下一次重置时间。
     */
    public function calculateNextResetTime(User $user): ?Carbon
    {
        $earliest = null;
        $active = $user->getActivePlanEntries();
        $planMap = Plan::query()->whereIn('id', array_map(fn (UserPlan $e) => $e->plan_id, $active))->get()->keyBy('id')->all();
        foreach ($active as $entry) {
            $plan = $planMap[$entry->plan_id] ?? null;
            if (!$plan) {
                continue;
            }
            $next = $this->calculateNextResetTimeForPlan($plan, $entry->expired_at, time());
            if ($next !== null && ($earliest === null || $next->timestamp < $earliest->timestamp)) {
                $earliest = $next;
            }
        }
        return $earliest;
    }

    /**
     * 按套餐规则计算 afterTs 之后的下一次重置时间。
     */
    public function calculateNextResetTimeForPlan(?Plan $plan, ?int $expiredAt, ?int $afterTs = null): ?Carbon
    {
        if (
            !$plan
            || $plan->reset_traffic_method === Plan::RESET_TRAFFIC_NEVER
            || ($plan->reset_traffic_method === Plan::RESET_TRAFFIC_FOLLOW_SYSTEM
                && (int) admin_setting('reset_traffic_method', Plan::RESET_TRAFFIC_MONTHLY) === Plan::RESET_TRAFFIC_NEVER)
            || $expiredAt === null
        ) {
            return null;
        }

        $resetMethod = $plan->reset_traffic_method;
        if ($resetMethod === Plan::RESET_TRAFFIC_FOLLOW_SYSTEM) {
            $resetMethod = (int) admin_setting('reset_traffic_method', Plan::RESET_TRAFFIC_MONTHLY);
            if ($resetMethod === Plan::RESET_TRAFFIC_NEVER) {
                $resetMethod = Plan::RESET_TRAFFIC_MONTHLY;
            }
        }

        $from = $afterTs !== null
            ? Carbon::createFromTimestamp($afterTs, config('app.timezone'))
            : Carbon::now(config('app.timezone'));

        return match ($resetMethod) {
            Plan::RESET_TRAFFIC_FIRST_DAY_MONTH => $this->getNextMonthFirstDay($from),
            Plan::RESET_TRAFFIC_MONTHLY => $this->getNextMonthlyResetAt($expiredAt, $from),
            Plan::RESET_TRAFFIC_FIRST_DAY_YEAR => $this->getNextYearFirstDay($from),
            Plan::RESET_TRAFFIC_YEARLY => $this->getNextYearlyResetAt($expiredAt, $from),
            default => null,
        };
    }

    private function getNextMonthFirstDay(Carbon $from): Carbon
    {
        return $from->copy()->startOfMonth()->addMonth();
    }

    private function getNextMonthlyResetAt(int $expiredAt, Carbon $from): Carbon
    {
        $expired = Carbon::createFromTimestamp($expiredAt, config('app.timezone'));
        $resetDay = $expired->day;
        $resetTime = [$expired->hour, $expired->minute, $expired->second];

        $target = $from->copy()->day(1)->setTime(...$resetTime);
        $lastDay = $target->daysInMonth;
        $target = $from->copy()->startOfMonth()->day(min($resetDay, $lastDay))->setTime(...$resetTime);
        if ($target->timestamp > $from->timestamp) {
            return $target;
        }
        $nextMonth = $from->copy()->startOfMonth()->addMonth();
        $lastDay = $nextMonth->daysInMonth;
        return $nextMonth->day(min($resetDay, $lastDay))->setTime(...$resetTime);
    }

    private function getNextYearFirstDay(Carbon $from): Carbon
    {
        return $from->copy()->startOfYear()->addYear();
    }

    private function getNextYearlyResetAt(int $expiredAt, Carbon $from): Carbon
    {
        $expired = Carbon::createFromTimestamp($expiredAt, config('app.timezone'));
        $resetMonth = $expired->month;
        $resetDay = $expired->day;
        $resetTime = [$expired->hour, $expired->minute, $expired->second];

        $base = $from->copy()->startOfYear()->month($resetMonth);
        $lastDay = $base->daysInMonth;
        $target = $base->day(min($resetDay, $lastDay))->setTime(...$resetTime);
        if ($target->timestamp > $from->timestamp) {
            return $target;
        }
        $nextYear = $from->copy()->startOfYear()->addYear()->month($resetMonth);
        $lastDay = $nextYear->daysInMonth;
        return $nextYear->day(min($resetDay, $lastDay))->setTime(...$resetTime);
    }

    private function getResetTypeFromPlan(?Plan $plan): string
    {
        if (!$plan) {
            return TrafficResetLog::TYPE_MANUAL;
        }
        $resetMethod = $plan->reset_traffic_method;
        if ($resetMethod === Plan::RESET_TRAFFIC_FOLLOW_SYSTEM) {
            $resetMethod = (int) admin_setting('reset_traffic_method', Plan::RESET_TRAFFIC_MONTHLY);
        }
        return match ($resetMethod) {
            Plan::RESET_TRAFFIC_FIRST_DAY_MONTH => TrafficResetLog::TYPE_FIRST_DAY_MONTH,
            Plan::RESET_TRAFFIC_MONTHLY => TrafficResetLog::TYPE_MONTHLY,
            Plan::RESET_TRAFFIC_FIRST_DAY_YEAR => TrafficResetLog::TYPE_FIRST_DAY_YEAR,
            Plan::RESET_TRAFFIC_YEARLY => TrafficResetLog::TYPE_YEARLY,
            default => TrafficResetLog::TYPE_MANUAL,
        };
    }

    private function clearUserCache(User $user): void
    {
        foreach ([
            "user_traffic_{$user->id}",
            "user_reset_status_{$user->id}",
            "user_subscription_{$user->token}",
        ] as $key) {
            Cache::forget($key);
        }
    }

    /**
     * 定时批量检查：动态判断所有持有套餐的用户（不再按 next_reset_at 列筛选）。
     */
    public function batchCheckReset(int $batchSize = 100, ?callable $progressCallback = null): array
    {
        $startTime = microtime(true);
        $totalResetCount = 0;
        $totalProcessedCount = 0;
        $batchNumber = 1;
        $errors = [];
        $lastProcessedId = 0;

        HookManager::call('traffic.batch_reset.before', [
            'batch_size' => $batchSize,
        ]);

        try {
            // 套餐重置规则变更少，整批任务复用同一份 Plan 映射，避免每用户重复查询。
            $planMap = Plan::query()->get()->keyBy('id')->all();
            do {
                $users = User::query()
                    ->where('id', '>', $lastProcessedId)
                    ->where('banned', 0)
                    ->whereNotNull('plans')
                    ->orderBy('id')
                    ->limit($batchSize)
                    ->get();

                if ($users->isEmpty()) {
                    break;
                }

                if ($progressCallback) {
                    $progressCallback([
                        'batch_number' => $batchNumber,
                        'batch_size' => $users->count(),
                        'total_processed' => $totalProcessedCount,
                    ]);
                }

                foreach ($users as $user) {
                    try {
                        if ($this->checkAndReset($user, TrafficResetLog::SOURCE_CRON, $planMap)) {
                            $totalResetCount++;
                        }
                        $totalProcessedCount++;
                        $lastProcessedId = $user->id;
                    } catch (\Exception $e) {
                        $error = [
                            'user_id' => $user->id,
                            'email' => $user->email,
                            'error' => $e->getMessage(),
                            'batch' => $batchNumber,
                            'timestamp' => now()->toDateTimeString(),
                        ];
                        $errors[] = $error;
                        Log::error('User traffic reset failed', $error);
                        $totalProcessedCount++;
                        $lastProcessedId = $user->id;
                    }
                }

                $batchNumber++;
                if ($batchNumber % 10 === 0) {
                    gc_collect_cycles();
                }
                if ($batchNumber % 5 === 0) {
                    usleep(100000);
                }
            } while (true);
        } catch (\Exception $e) {
            Log::error('Batch traffic reset task failed with an exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'total_processed' => $totalProcessedCount,
                'total_reset' => $totalResetCount,
                'last_processed_id' => $lastProcessedId,
            ]);
            $errors[] = [
                'type' => 'system_error',
                'error' => $e->getMessage(),
                'batch' => $batchNumber,
                'last_processed_id' => $lastProcessedId,
                'timestamp' => now()->toDateTimeString(),
            ];
        }

        $result = [
            'total_processed' => $totalProcessedCount,
            'total_reset' => $totalResetCount,
            'total_batches' => max(0, $batchNumber - 1),
            'error_count' => count($errors),
            'errors' => $errors,
            'duration' => round(microtime(true) - $startTime, 2),
            'batch_size' => $batchSize,
            'last_processed_id' => $lastProcessedId,
            'completed_at' => now()->toDateTimeString(),
        ];

        HookManager::call('traffic.batch_reset.after', $result);
        return $result;
    }

    /**
     * 重置时间实时计算，无需写入初始值。
     */
    public function setInitialResetTime(User $user): void
    {
    }

    public function getUserResetHistory(User $user, int $limit = 10): \Illuminate\Database\Eloquent\Collection
    {
        return $user->trafficResetLogs()
            ->orderBy('reset_time', 'desc')
            ->limit($limit)
            ->get();
    }

    public function canReset(User $user): bool
    {
        if ($user->banned) {
            return false;
        }
        return !empty($user->getActivePlanEntries());
    }

    public function manualReset(User $user, array $metadata = []): bool
    {
        if ($user->banned) {
            return false;
        }
        $reset = false;
        foreach ($user->getActivePlanEntries() as $entry) {
            if ($this->resetEntry($user->id, $entry->plan_id, TrafficResetLog::SOURCE_MANUAL, true)) {
                $reset = true;
            }
        }
        return $reset;
    }
}
