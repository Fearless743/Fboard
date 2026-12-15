<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

class CheckTrafficExceeded extends Command
{
    protected $signature = 'check:traffic-exceeded';
    protected $description = '检查流量超标用户并通知节点';

    public function handle()
    {
        $count = Redis::scard('traffic:pending_check');
        if ($count <= 0) {
            return;
        }

        $pendingUserIds = array_map('intval', $this->pendingMembers());

        // 实例表是唯一数据源：无条件走实例聚合判定。
        $this->handleMulti($pendingUserIds);
        return;
    }

    /**
     * 多套餐超额检查：判定走实例聚合子查询（SUM(u+d) >= SUM(transfer_enable)），
     * 推送目标为用户有效分组并集覆盖的在线节点，按组批量 push。
     * 可靠性语义与单套餐一致：有节点但全离线则留队列下轮重试。
     */
    private function handleMulti(array $pendingUserIds): void
    {
        $now = time();
        $users = User::query()->whereIn('id', $pendingUserIds)->where('banned', 0)->select(['id', 'plans'])->get();
        $exhaustedIds = [];
        $userGroups = [];
        foreach ($users as $user) {
            $agg = $user->getPlanAggregate($now, false);
            if ($agg['is_active'] && $agg['remaining'] <= 0) {
                $exhaustedIds[] = (int) $user->id;
                $userGroups[(int) $user->id] = $agg['group_ids'];
            }
        }
        $exhaustedIds = array_values(array_unique($exhaustedIds));

        // 已确定无事可做的（未超额）先标记完成。
        $done = array_values(array_diff($pendingUserIds, $exhaustedIds));

        if (empty($exhaustedIds)) {
            $this->forgetPending($done);
            return;
        }

        $groupUsers = [];
        foreach ($exhaustedIds as $userId) {
            foreach ($userGroups[$userId] ?? [] as $gid) {
                $groupUsers[(int) $gid][] = $userId;
            }
        }

        $groupServers = [];
        $deliveredServers = [];
        $notifiedCount = 0;

        try {
            foreach ($groupUsers as $groupId => $userIdsInGroup) {
                $userIdsInGroup = array_map('intval', $userIdsInGroup);
                $servers = Server::where(function ($query) use ($groupId) {
                    $query->whereJsonContains('group_ids', (string) $groupId)
                        ->orWhereJsonContains('group_ids', (int) $groupId);
                })->get();
                $groupServers[$groupId] = $servers->pluck('id')->map(fn ($id) => (int) $id)->all();

                foreach ($servers as $server) {
                    if (!NodeSyncService::isNodeOnline($server->id)) {
                        continue;
                    }
                    NodeSyncService::push($server->id, 'sync.user.delta', [
                        'action' => 'remove',
                        'users' => array_map(fn ($id) => ['id' => $id], $userIdsInGroup),
                    ]);
                    $deliveredServers[(int) $server->id] = true;
                    $notifiedCount++;
                }
            }

            foreach ($exhaustedIds as $userId) {
                $covering = [];
                foreach ($userGroups[$userId] ?? [] as $gid) {
                    $covering = array_merge($covering, $groupServers[$gid] ?? []);
                }
                if (empty($covering) || !empty(array_intersect(array_keys($deliveredServers), $covering))) {
                    $done[] = $userId;
                }
            }
        } finally {
            $this->forgetPending(array_values(array_unique(array_map('intval', $done))));
        }

        $this->info('Checked ' . count($pendingUserIds) . ' users, notified ' . $notifiedCount . ' nodes for ' . count($exhaustedIds) . ' exhausted users.');
    }

    /**
     * 读取待检查用户快照（不消费）。
     *
     * @return array<int>
     */
    private function pendingMembers(): array
    {
        return array_map('intval', (array) Redis::smembers('traffic:pending_check'));
    }

    /**
     * 把已处理完的用户从待检查集合中移除。
     *
     * @param  array<int>  $userIds
     */
    private function forgetPending(array $userIds): void
    {
        if (empty($userIds)) {
            return;
        }
        foreach (array_chunk($userIds, 500) as $batch) {
            Redis::srem('traffic:pending_check', ...$batch);
        }
    }
}
