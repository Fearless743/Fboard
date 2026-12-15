<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 多套餐：v2_user 新增 plans JSON 列，并把存量单套餐用户回填进 plans。
 * 之后由 2026_10_05 迁移删除旧的 9 个套餐列。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->json('plans')->nullable()->after('telegram_id');
        });

        \App\Services\UserPlanMigrator::run();
    }

    public function down(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->dropColumn('plans');
        });
    }
};
