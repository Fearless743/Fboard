<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 扫描自然到期的用户并主动通知节点摘除。
 *
 * 到期只是时间流逝，不会触发 Eloquent 更新事件；没有该任务时过期用户会一直
 * 留在节点内核里继续跑流量。任务按游标只扫描上次执行之后新过期的用户，
 * 首次执行回看 30 天，用于清理升级前已经残留的过期账号。
 */
class CheckExpiredUsers extends Command
{
    protected $signature = 'check:expired-users';
    protected $description = '检查刚过期用户并通知节点断开/摘除';

    private const CURSOR_CACHE_KEY = 'node_expired_sweep_cursor';
    private const INITIAL_LOOKBACK_SECONDS = 30 * 86400;
    private const CURSOR_TTL_SECONDS = 90 * 86400;

    public function handle(): int
    {
        $now = time();
        $cursor = Cache::get(self::CURSOR_CACHE_KEY);
        $from = (is_numeric($cursor) && (int) $cursor < $now)
            ? (int) $cursor
            : $now - self::INITIAL_LOOKBACK_SECONDS;

        $total = 0;
        $deliveries = 0;

        try {
            User::toBase()
                ->whereNotNull('expired_at')
                ->whereNotNull('group_id')
                ->where('expired_at', '>', $from)
                ->where('expired_at', '<=', $now)
                ->select(['id', 'uuid', 'group_id'])
                ->orderBy('id')
                ->chunkById(500, function ($rows) use (&$total, &$deliveries) {
                    foreach ($rows as $row) {
                        $total++;
                    }
                    foreach ($rows->groupBy('group_id') as $groupId => $groupUsers) {
                        $payload = $groupUsers->map(fn ($u) => [
                            'id' => (int) $u->id,
                            'uuid' => (string) ($u->uuid ?? ''),
                        ])->all();
                        $deliveries += NodeSyncService::notifyUsersRemovedFromGroup((int) $groupId, $payload);
                    }
                });
        } catch (\Throwable $e) {
            Log::error('[NodePush] expired user sweep failed: ' . $e->getMessage());
            $this->error('过期用户扫描失败: ' . $e->getMessage());
            return self::FAILURE;
        }

        Cache::put(self::CURSOR_CACHE_KEY, $now, self::CURSOR_TTL_SECONDS);
        $this->info("Expired users: {$total}, node deliveries: {$deliveries}");
        return self::SUCCESS;
    }
}
