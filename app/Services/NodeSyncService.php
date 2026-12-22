<?php

namespace App\Services;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class NodeSyncService
{
    /**
     * Check if node has active WS connection
     */
    public static function isNodeOnline(int $nodeId): bool
    {
        return (bool) Cache::get("node_ws_alive:{$nodeId}");
    }

    /**
     * 获取维护期间可安全下发的用户快照。
     */
    private static function getUsersForSync(Server $server): array
    {
        if ((bool) admin_setting('maintenance_mode', 0)) {
            return [];
        }

        return ServerService::getAvailableUsers($server)->toArray();
    }

    /**
     * Push node config update
     */
    public static function notifyConfigUpdated(int $nodeId): void
    {
        if (!self::isNodeOnline($nodeId))
            return;

        $node = Server::find($nodeId);
        if (!$node)
            return;

        self::push($nodeId, 'sync.config', ['config' => ServerService::buildNodeConfig($node)]);
    }

    /**
     * Push all users to all nodes in the group
     */
    public static function notifyUsersUpdatedByGroup(int $groupId): void
    {
        $servers = self::serversForGroup($groupId);

        foreach ($servers as $server) {
            if (!self::isNodeOnline($server->id))
                continue;

            $users = self::getUsersForSync($server);
            self::push($server->id, 'sync.users', ['users' => $users]);
        }
    }

    /**
     * 按权限组查找节点。
     *
     * group_ids 的 setter 只保证新写入的是字符串数组，历史整型数据只查字符串
     * 形态会匹配不到，因此同时匹配 string/int 两种 JSON 值。
     */
    private static function serversForGroup(int $groupId)
    {
        return Server::where(function ($query) use ($groupId) {
            $query->whereJsonContains('group_ids', (string) $groupId)
                ->orWhereJsonContains('group_ids', (int) $groupId);
        })->get();
    }

    /**
     * 批量向权限组内在线节点推送用户移除 delta。
     *
     * remove payload 顺带携带用户当前 UUID，供新节点端按凭证/连接映射断开活跃连接；
     * 旧节点端只读取 id，忽略 uuid 字段，保持兼容。
     *
     * @param  array<int, array{id?:int|string, uuid?:string|null}|int>  $users
     * @return int 实际推送的在线节点数
     */
    public static function notifyUsersRemovedFromGroup(int $groupId, array $users): int
    {
        if ($groupId <= 0 || empty($users)) {
            return 0;
        }

        $payload = [];
        foreach ($users as $user) {
            $id = is_array($user) ? (int) ($user['id'] ?? 0) : (int) $user;
            if ($id <= 0) {
                continue;
            }
            $row = ['id' => $id];
            $uuid = is_array($user) ? trim((string) ($user['uuid'] ?? '')) : '';
            if ($uuid !== '') {
                $row['uuid'] = $uuid;
            }
            $payload[] = $row;
        }
        if (empty($payload)) {
            return 0;
        }

        $servers = self::serversForGroup($groupId);
        $delivered = 0;
        foreach ($servers as $server) {
            if (!self::isNodeOnline($server->id)) {
                continue;
            }
            // 避免单次 WS 消息过大：每批最多 1000 个用户。
            foreach (array_chunk($payload, 1000) as $chunk) {
                self::push($server->id, 'sync.user.delta', [
                    'action' => 'remove',
                    'users' => $chunk,
                ]);
            }
            $delivered++;
        }

        return $delivered;
    }

    /**
     * Push user changes (add/remove) to affected nodes
     */
    public static function notifyUserChanged(User $user): void
    {
        if (!$user->group_id)
            return;

        $servers = self::serversForGroup((int) $user->group_id);
        foreach ($servers as $server) {
            if (!self::isNodeOnline($server->id))
                continue;

            if ((bool) admin_setting('maintenance_mode', 0)) {
                self::push($server->id, 'sync.users', ['users' => []]);
                continue;
            }

            if ($user->isAvailable()) {
                self::push($server->id, 'sync.user.delta', [
                    'action' => 'add',
                    'users' => [
                        [
                            'id' => $user->id,
                            'uuid' => $user->uuid,
                            'speed_limit' => $user->speed_limit,
                            'device_limit' => $user->device_limit,
                        ]
                    ],
                ]);
            } else {
                self::push($server->id, 'sync.user.delta', [
                    'action' => 'remove',
                    'users' => [[
                        'id' => $user->id,
                        'uuid' => (string) $user->uuid,
                    ]],
                ]);
            }
        }
    }

    /**
     * Push user removal from a specific group's nodes
     */
    public static function notifyUserRemovedFromGroup(int $userId, int $groupId, ?string $uuid = null): void
    {
        if ($userId <= 0 || $groupId <= 0) {
            return;
        }

        $user = ['id' => $userId];
        if ($uuid !== null && trim($uuid) !== '') {
            $user['uuid'] = trim($uuid);
        }
        self::notifyUsersRemovedFromGroup($groupId, [$user]);
    }

    /**
     * Full sync: push config + users to a node
     */
    public static function notifyFullSync(int $nodeId): void
    {
        if (!self::isNodeOnline($nodeId))
            return;

        $node = Server::find($nodeId);
        if (!$node)
            return;

        self::push($nodeId, 'sync.config', ['config' => ServerService::buildNodeConfig($node)]);

        $users = self::getUsersForSync($node);
        self::push($nodeId, 'sync.users', ['users' => $users]);
    }

    /**
     * 向所有启用节点下发维护状态和兼容的用户快照。
     */
    public static function notifyMaintenanceModeChanged(): void
    {
        try {
            Server::query()
                ->where('enabled', true)
                ->pluck('id')
                ->each(fn($nodeId) => self::notifyFullSync((int) $nodeId));
        } catch (\Throwable $e) {
            Log::warning('[NodePush] maintenance mode sync failed: ' . $e->getMessage());
        }
    }

    /**
     * Notify machine that its node set has changed.
     * Always publishes via Redis so the WS process can update its in-memory registry.
     */
    public static function notifyMachineNodesChanged(int $machineId): void
    {
        $machine = ServerMachine::find($machineId);

        $nodeList = [];
        if ($machine) {
            $nodes = ServerService::getMachineNodes($machine);
            $nodeList = $nodes->map(fn($n) => [
                'id' => $n->id,
                'type' => $n->type,
                'name' => $n->name,
            ])->values()->toArray();
        }

        // Always publish via Redis so the WS process can update its in-memory registry
        self::pushMachine($machineId, 'sync.nodes', ['nodes' => $nodeList]);
    }

    /**
     * Push upgrade command to a machine.
     */
    public static function notifyMachineUpgrade(int $machineId, string $version = 'latest'): void
    {
        self::pushMachine($machineId, 'sync.upgrade', ['version' => $version]);
    }

    /**
     * Push kernel lifecycle command to a machine (stop/start/reload/restart).
     *
     * Replaces process-level restart for day-to-day ops. Process restart is
     * reserved for upgrade after binary replace.
     *
     * NOTE: payload must remain a JSON object (Go side unmarshals into
     * map[string]interface{}; an empty PHP array would encode to `[]`
     * and trigger "cannot unmarshal array into Go value of type map").
     */
    public static function notifyMachineKernel(int $machineId, string $action): void
    {
        $action = strtolower(trim($action));
        if (!in_array($action, ['stop', 'start', 'reload', 'restart'], true)) {
            Log::warning("[NodePush] invalid kernel action: {$action}", [
                'machine_id' => $machineId,
            ]);
            return;
        }
        self::pushMachine($machineId, 'sync.kernel', [
            'action' => $action,
            'reason' => 'manual',
        ]);
    }

    /**
     * Push kernel restart command to a machine.
     *
     * Semantic: restart embedded xray kernel (NOT fboard-node process).
     * Kept for callers that still use the Restart name.
     */
    public static function notifyMachineRestart(int $machineId): void
    {
        self::notifyMachineKernel($machineId, 'restart');
    }

    /**
     * Push upgrade command to a node.
     *
     * This is retained for standalone nodes and legacy callers. Machine-bound
     * nodes are routed through the machine-scoped job before reaching here.
     */
    public static function notifyNodeUpgrade(int $nodeId, string $version = 'latest'): void
    {
        self::push($nodeId, 'sync.upgrade', ['version' => $version]);
    }

    /**
     * Push restart command to a node or its machine.
     */
    public static function notifyNodeRestart(Server $server): void
    {
        if ($server->machine_id !== null) {
            self::notifyMachineRestart($server->machine_id);
            return;
        }

        self::push($server->id, 'sync.restart', ['requested_node_id' => $server->id]);
    }


    /**
     * Publish a push command to Redis — picked up by the Workerman WS server
     */
    public static function push(int $nodeId, string $event, array $data): void
    {
        try {
            Redis::publish('node:push', json_encode([
                'node_id' => $nodeId,
                'event' => $event,
                'data' => $data,
            ]));
        } catch (\Throwable $e) {
            Log::warning("[NodePush] Redis publish failed: {$e->getMessage()}", [
                'node_id' => $nodeId,
                'event' => $event,
            ]);
        }
    }

    /**
     * Publish a machine-level push command to Redis — picked up by the Workerman WS server
     */
    public static function pushMachine(int $machineId, string $event, array $data): void
    {
        try {
            Redis::publish('node:push', json_encode([
                'machine_id' => $machineId,
                'event' => $event,
                'data' => $data,
            ]));
        } catch (\Throwable $e) {
            Log::warning("[NodePush] Redis machine publish failed: {$e->getMessage()}", [
                'machine_id' => $machineId,
                'event' => $event,
            ]);
        }
    }
}
