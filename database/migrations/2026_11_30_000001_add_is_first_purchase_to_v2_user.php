<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 用户是否仍处于「首次购买」状态。
     *
     * 返佣的「仅首次发放」过去靠查 v2_order 判断，订单一旦被清理就会
     * 误判为首单并重复发佣。改为在用户表持久化标记 + 佣金日志兜底：
     * 非充值订单创建时把标记置 0；佣金日志不随订单删除，因此即使
     * 历史订单被清、标记被人工改回，也不会再次产生佣金。
     */
    public function up(): void
    {
        if (!Schema::hasTable('v2_user')) {
            return;
        }

        // 幂等：容器启动时 fboard:update 可能因中断重跑。
        if (!Schema::hasColumn('v2_user', 'is_first_purchase')) {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->tinyInteger('is_first_purchase')->default(1)
                    ->after('commission_type')
                    ->comment('是否首次购买 1是 0否');
            });
        }

        // 回填历史数据：已有非充值订单的用户不再算首购。
        // type=5 / period=deposit 为余额充值，不算购买。
        DB::table('v2_user')->whereIn('id', function ($query) {
            $query->select('user_id')
                ->from('v2_order')
                ->where('type', '!=', 5)
                ->where('period', '!=', 'deposit');
        })->update(['is_first_purchase' => 0]);

        // 已产生过佣金的用户同样不再算首购（订单可能已被删除，日志仍在）。
        DB::table('v2_user')->whereIn('id', function ($query) {
            $query->select('user_id')->from('v2_commission_log');
        })->update(['is_first_purchase' => 0]);
    }

    public function down(): void
    {
        if (Schema::hasTable('v2_user') && Schema::hasColumn('v2_user', 'is_first_purchase')) {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->dropColumn('is_first_purchase');
            });
        }
    }
};
