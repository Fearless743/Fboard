<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * 套餐一致性检查（只报不改）：扫描 v2_user.plans 中重复 plan_id、负配额、负用量等脏数据。
 */
class CheckUserPlans extends Command
{
    protected $signature = 'fboard:check-user-plans {--show=20 : 最多展示差异数}';
    protected $description = '套餐数据（v2_user.plans）一致性检查';

    public function handle(): int
    {
        $show = max(1, (int) $this->option('show'));
        $issues = 0;
        $now = time();
        $dupes = [];
        $badQuota = [];
        $badUsage = [];

        User::query()->whereNotNull('plans')->orderBy('id')->chunkById(500, function ($users) use (&$issues, &$dupes, &$badQuota, &$badUsage) {
            foreach ($users as $user) {
                $seen = [];
                foreach ($user->getPlanEntries() as $entry) {
                    if (isset($seen[$entry->plan_id])) {
                        $dupes[] = ["user={$user->id} plan={$entry->plan_id}"];
                        $issues++;
                    }
                    $seen[$entry->plan_id] = true;
                    if ($entry->transfer_enable < 0) {
                        $badQuota[] = "user={$user->id} plan={$entry->plan_id}";
                        $issues++;
                    }
                    if ($entry->u < 0 || $entry->d < 0) {
                        $badUsage[] = "user={$user->id} plan={$entry->plan_id}";
                        $issues++;
                    }
                }
            }
        });

        if (!empty($dupes)) {
            $this->error('重复 plan_id：' . count($dupes) . ' 组');
            foreach (array_slice($dupes, 0, $show) as $line) {
                $this->line('  ' . $line);
            }
        } else {
            $this->info('重复 plan_id：无');
        }
        if (!empty($badQuota)) {
            $this->error('负配额：' . count($badQuota) . ' 条');
            foreach (array_slice($badQuota, 0, $show) as $line) {
                $this->line('  ' . $line);
            }
        } else {
            $this->info('配额：无非负异常');
        }
        if (!empty($badUsage)) {
            $this->error('负用量：' . count($badUsage) . ' 条');
            foreach (array_slice($badUsage, 0, $show) as $line) {
                $this->line('  ' . $line);
            }
        } else {
            $this->info('用量：无非负异常');
        }

        if ($issues > 0) {
            $this->error("发现 {$issues} 个问题（只报不改，请人工处理）");
            return self::FAILURE;
        }
        $this->info('套餐数据一致性检查通过');
        return self::SUCCESS;
    }
}
