<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const INDEX_NAME = 'v2_order_callback_no_unique';

    /**
     * 给 v2_order.callback_no 加唯一索引。
     *
     * 加索引前先去重：同值多行保留 id 最小的一行，其余行改写为「原值:{id}」
     * （含历史值 manual_operation 等非空重复值）；NULL 不动，唯一索引允许多 NULL。
     * 去重在 PHP 层逐行更新，不拼 CONCAT()/|| 等方言拼接语法，sqlite 与 mysql 通用。
     */
    public function up(): void
    {
        if (!Schema::hasTable('v2_order') || !Schema::hasColumn('v2_order', 'callback_no')) {
            return;
        }

        $duplicates = DB::table('v2_order')
            ->whereNotNull('callback_no')
            ->groupBy('callback_no')
            ->havingRaw('COUNT(*) > ?', [1])
            ->pluck('callback_no');

        foreach ($duplicates as $value) {
            $ids = DB::table('v2_order')
                ->whereNotNull('callback_no')
                ->where('callback_no', $value)
                ->orderBy('id')
                ->pluck('id')
                ->all();

            // 首行 (id 最小) 保持原值, 其余行重写
            array_shift($ids);

            foreach ($ids as $id) {
                // 改写后的值可能与存量行既有值相撞(如另有行 callback_no 恰为「原值:{id}」):
                // 始终从原值重新生成、递增 attempt 改变尾缀, 避免超长截断后反复生成同一候选死循环
                $attempt = 0;
                $candidate = $this->suffixed($value, $id, $attempt);

                while (DB::table('v2_order')
                    ->where('callback_no', $candidate)
                    ->where('id', '!=', $id)
                    ->exists()) {
                    $candidate = $this->suffixed($value, $id, ++$attempt);
                }

                DB::table('v2_order')
                    ->where('id', $id)
                    ->update(['callback_no' => $candidate]);
            }
        }

        if (!Schema::hasIndex('v2_order', self::INDEX_NAME)) {
            Schema::table('v2_order', function (Blueprint $table) {
                $table->unique('callback_no', self::INDEX_NAME);
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * 只删除唯一索引; 去重已改写过的行不可逆, 不还原 callback_no 原值。
     */
    public function down(): void
    {
        if (Schema::hasTable('v2_order') && Schema::hasIndex('v2_order', self::INDEX_NAME)) {
            Schema::table('v2_order', function (Blueprint $table) {
                $table->dropUnique(self::INDEX_NAME);
            });
        }
    }

    private function suffixed(string $value, int|string $id, int $attempt = 0): string
    {
        $suffix = ':'.$id.($attempt > 0 ? ':'.$attempt : '');

        // mysql 的 callback_no 为 varchar(255), 超长时截去原值头部保住完整后缀(含 attempt); sqlite 不限长故不截
        if (DB::getDriverName() === 'mysql' && mb_strlen($value) + mb_strlen($suffix) > 255) {
            $value = mb_substr($value, 0, 255 - mb_strlen($suffix));
        }

        return $value.$suffix;
    }
};
