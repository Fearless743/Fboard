<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 存量单套餐用户回填到 v2_user.plans（幂等，可中断重跑）。
 * 在新增 plans 列与删除旧 9 列之间执行，直接读取旧列。
 */
class UserPlanMigrator
{
    public static function run(): int
    {
        if (!Schema::hasColumn('v2_user', 'plans') || !Schema::hasColumn('v2_user', 'plan_id')) {
            return 0;
        }

        $migrated = 0;
        $now = time();
        DB::table('v2_user')->whereNotNull('plan_id')->orderBy('id')->chunkById(500, function ($users) use (&$migrated, $now) {
            foreach ($users as $user) {
                $existing = $user->plans;
                if (is_string($existing)) {
                    $decoded = json_decode($existing, true);
                } else {
                    $decoded = $existing;
                }
                if (is_array($decoded) && !empty($decoded)) {
                    continue;
                }

                $expiredAt = $user->expired_at !== null && (int) $user->expired_at > 0
                    ? (int) $user->expired_at : null;
                $entry = [
                    'plan_id' => (int) $user->plan_id,
                    'group_id' => (int) $user->group_id,
                    'order_ids' => [],
                    'transfer_enable' => (int) ($user->transfer_enable ?? 0),
                    'u' => (int) ($user->u ?? 0),
                    'd' => (int) ($user->d ?? 0),
                    'expired_at' => $expiredAt,
                    'last_reset_at' => $user->last_reset_at !== null && (int) $user->last_reset_at > 0
                        ? (int) $user->last_reset_at : $now,
                    'speed_limit' => $user->speed_limit !== null ? (int) $user->speed_limit : null,
                    'device_limit' => $user->device_limit !== null ? (int) $user->device_limit : null,
                    'sort_order' => 0,
                    'created_at' => (int) ($user->created_at ?? $now),
                    'updated_at' => (int) ($user->updated_at ?? $now),
                ];

                DB::table('v2_user')->where('id', $user->id)->update([
                    'plans' => json_encode([$entry], JSON_UNESCAPED_UNICODE),
                ]);
                $migrated++;
            }
        });

        return $migrated;
    }
}
