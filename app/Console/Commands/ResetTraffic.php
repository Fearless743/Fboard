<?php

namespace App\Console\Commands;

use App\Services\TrafficResetService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ResetTraffic extends Command
{
    protected $signature = 'reset:traffic {--fix-null : 兼容旧参数（已废弃，重置时间实时计算）} {--force : 兼容旧参数（已废弃）}';

    protected $description = '流量重置 - 按套餐规则实时判断并重置到期套餐';

    public function __construct(
        private readonly TrafficResetService $trafficResetService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('🚀 开始执行流量重置任务...');
        if (!\Illuminate\Support\Facades\Schema::hasColumn('v2_user', 'plans')) {
            $this->info('plans 列尚未建立，跳过流量重置');
            return self::SUCCESS;
        }
        try {
            $result = $this->trafficResetService->batchCheckReset();
            $this->info('📊 执行结果统计:');
            $this->info("👥 处理用户总数: {$result['total_processed']}");
            $this->info("🔄 重置用户数量: {$result['total_reset']}");
            $this->info("⏱️  总执行时间: {$result['duration']} 秒");
            if ($result['error_count'] > 0) {
                $this->warn("⚠️  错误数量: {$result['error_count']}");
            } else {
                $this->info('✨ 无错误发生');
            }
            return self::SUCCESS;
        } catch (\Exception $e) {
            $this->error("❌ 任务执行失败: {$e->getMessage()}");
            Log::error('流量重置命令执行失败', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return self::FAILURE;
        }
    }
}
