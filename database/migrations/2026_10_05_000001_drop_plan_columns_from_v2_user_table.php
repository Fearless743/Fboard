<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 删除 v2_user 的 9 个套餐旧列，唯一数据源 = v2_user.plans。
 * down() 重建 9 列并从 plans 有效套餐聚合反填（与 User::getPlanAggregate 同口径）。
 */
return new class extends Migration
{
    private const COLUMNS = [
        'plan_id', 'group_id', 'transfer_enable', 'u', 'd',
        'expired_at', 'next_reset_at', 'speed_limit', 'device_limit',
    ];

    public function up(): void
    {
        foreach (Schema::getIndexes('v2_user') as $index) {
            $indexName = $index['name'] ?? null;
            $indexCols = $index['columns'] ?? [];
            if (!$indexName || ($index['primary'] ?? false)) {
                continue;
            }
            if (!array_intersect($indexCols, self::COLUMNS)) {
                continue;
            }
            try {
                Schema::table('v2_user', function (Blueprint $table) use ($indexName) {
                    $table->dropIndex($indexName);
                });
            } catch (\Throwable) {
            }
        }

        foreach (self::COLUMNS as $column) {
            Schema::table('v2_user', function (Blueprint $table) use ($column) {
                $table->dropColumn($column);
            });
        }
    }

    public function down(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->integer('plan_id')->nullable()->after('telegram_id');
            $table->integer('group_id')->nullable()->after('plan_id');
            $table->bigInteger('transfer_enable')->default(0)->after('group_id');
            $table->bigInteger('u')->default(0)->after('transfer_enable');
            $table->bigInteger('d')->default(0)->after('u');
            $table->bigInteger('expired_at')->nullable()->default(0)->after('d');
            $table->integer('next_reset_at')->nullable()->after('expired_at');
            $table->integer('speed_limit')->nullable()->after('next_reset_at');
            $table->integer('device_limit')->nullable()->after('speed_limit');
            $table->index('next_reset_at', 'idx_next_reset_at');
            $table->index(['u', 'd', 'expired_at', 'group_id', 'banned', 'transfer_enable']);
        });

        $now = time();
        DB::table('v2_user')->orderBy('id')->chunkById(500, function ($users) use ($now) {
            foreach ($users as $user) {
                $plans = is_string($user->plans) ? json_decode($user->plans, true) : ($user->plans ?? []);
                $active = [];
                foreach ((array) $plans as $p) {
                    if (!is_array($p) || empty($p['plan_id'])) {
                        continue;
                    }
                    $expired = $p['expired_at'] ?? null;
                    if ($expired === null || (int) $expired > $now) {
                        $active[] = $p;
                    }
                }
                $planIds = array_values(array_unique(array_map(fn ($p) => (int) $p['plan_id'], $active)));
                $groupIds = array_values(array_unique(array_map(fn ($p) => (int) $p['group_id'], $active)));
                $hasPermanent = false;
                $maxExpired = null;
                $maxSpeed = null;
                $maxDevice = null;
                foreach ($active as $p) {
                    if (($p['expired_at'] ?? null) === null) {
                        $hasPermanent = true;
                    } elseif ($maxExpired === null || (int) $p['expired_at'] > $maxExpired) {
                        $maxExpired = (int) $p['expired_at'];
                    }
                    if (($p['speed_limit'] ?? null) !== null && ($maxSpeed === null || (int) $p['speed_limit'] > $maxSpeed)) {
                        $maxSpeed = (int) $p['speed_limit'];
                    }
                    if (($p['device_limit'] ?? null) !== null && ($maxDevice === null || (int) $p['device_limit'] > $maxDevice)) {
                        $maxDevice = (int) $p['device_limit'];
                    }
                }
                DB::table('v2_user')->where('id', $user->id)->update([
                    'plan_id' => count($planIds) === 1 ? $planIds[0] : null,
                    'group_id' => count($groupIds) === 1 ? $groupIds[0] : null,
                    'transfer_enable' => (int) array_sum(array_map(fn ($p) => (int) $p['transfer_enable'], $active)),
                    'u' => (int) array_sum(array_map(fn ($p) => (int) $p['u'], $active)),
                    'd' => (int) array_sum(array_map(fn ($p) => (int) $p['d'], $active)),
                    'expired_at' => empty($active) ? 0 : ($hasPermanent ? null : $maxExpired),
                    'next_reset_at' => null,
                    'speed_limit' => $maxSpeed,
                    'device_limit' => $maxDevice,
                ]);
            }
        });
    }
};
