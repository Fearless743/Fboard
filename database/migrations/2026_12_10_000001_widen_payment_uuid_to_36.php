<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 支付回调 uuid 改用标准 UUIDv4（36 位带连字符），原 char(32) 放不下，
     * 扩为 char(36)。存量值保持原样，仅新生成/重置的值使用 v4 格式。
     */
    public function up(): void
    {
        if (!Schema::hasTable('v2_payment') || !Schema::hasColumn('v2_payment', 'uuid')) {
            return;
        }
        Schema::table('v2_payment', function (Blueprint $table) {
            $table->char('uuid', 36)->change();
        });
    }

    public function down(): void
    {
        // 缩回 char(32) 会截断已写入的 36 位 UUIDv4，破坏回调地址，故不回滚。
    }
};
