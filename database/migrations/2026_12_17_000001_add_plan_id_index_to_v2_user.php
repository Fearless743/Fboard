<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * v2_user.plan_id 索引。
 *
 * 管理端订阅列表（Admin\PlanController::fetch）用 withCount 统计每个套餐的
 * 用户数与有效用户数，SQL 形如：
 *   (select count(*) from v2_user where v2_plan.id = v2_user.plan_id)
 * 没有 plan_id 索引时每次都要全表扫描 v2_user，用户量大时单请求可达数十毫秒。
 *
 * 只增索引、不改列语义，向后兼容旧库。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            if (!Schema::hasIndex('v2_user', 'v2_user_plan_id_index')) {
                $table->index('plan_id', 'v2_user_plan_id_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            if (Schema::hasIndex('v2_user', 'v2_user_plan_id_index')) {
                $table->dropIndex('v2_user_plan_id_index');
            }
        });
    }
};
