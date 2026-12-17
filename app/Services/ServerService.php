<?php

namespace App\Services;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerRoute;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Utils\CacheKey;
use App\Utils\ServerCacheBag;
use App\Utils\Helper;
use App\WebSocket\NodeEventHandlers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Redis;

class ServerService
{

    /**
     * 统计当前在线节点数。
     *
     * 管理端仪表盘原先用 `Server::all()->filter(fn ($s) => $s->is_online)`，
     * 会把全部节点读进内存并为每个节点单独走一次属性访问器（每次一次缓存读）。
     * 这里改成「一次批量预热 + 逐条比对」，语义完全一致。
     */
    public static function countOnlineServers(): int
    {
        ServerCacheBag::flush();
        try {
            $servers = Server::get(['id', 'type', 'parent_id']);
            ServerCacheBag::warm($servers, ['LAST_CHECK_AT']);

            $now = time();
            $count = 0;
            foreach ($servers as $server) {
                $type = strtoupper((string) $server->getAttributes()['type']);
                $id = (int) ($server->getAttributes()['parent_id'] ?? 0) ?: (int) $server->getAttributes()['id'];
                $lastCheckAt = ServerCacheBag::getFor($type, $id, 'LAST_CHECK_AT');

                // 与 Server::isOnline 访问器同一判定：空值视为离线，窗口为 CHECK_INTERVAL
                if ($lastCheckAt && $now - Server::CHECK_INTERVAL <= $lastCheckAt) {
                    $count++;
                }
            }

            return $count;
        } finally {
            ServerCacheBag::flush();
        }
    }

    /**
     * 获取所有服务器列表
     * @return Collection
     */
    public static function getAllServers(): Collection
    {
        // 一次 Cache::many 预热全部节点的运行时缓存，避免访问器逐键打缓存
        ServerCacheBag::flush();
        try {
            $servers = Server::orderBy('sort', 'ASC')->get();
            ServerCacheBag::warm($servers);

            return $servers->append([
                'last_check_at',
                'last_push_at',
                'online',
                'is_online',
                'available_status',
                'cache_key',
                'load_status',
                'metrics',
                'online_conn'
            ]);
        } finally {
            ServerCacheBag::flush();
        }
    }

    /**
     * 获取机器下所有已启用节点
     */
    public static function getMachineNodes(ServerMachine $machine): Collection
    {
        return Server::where('machine_id', $machine->id)
            ->where('enabled', true)
            ->orderBy('sort', 'ASC')
            ->get();
    }

    /**
     * 获取指定用户可用的服务器列表
     * @param User $user
     * @return array
     */
    public static function getAvailableServers(User $user): array
    {
        // 请求级批量预热：一次 Cache::many 读完全部节点的运行时缓存，
        // 之后每个节点的 last_check_at / online 等访问器只读内存。
        ServerCacheBag::flush();

        try {
            return self::buildAvailableServers($user);
        } finally {
            ServerCacheBag::flush();
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function buildAvailableServers(User $user): array
    {
        $servers = Server::where(function ($query) use ($user) {
                $groupId = (string) $user->group_id;
                // 同时匹配字符串和整型两种存储形式，避免 JSON_CONTAINS 类型不匹配
                $query->whereJsonContains('group_ids', $groupId)
                      ->orWhereJsonContains('group_ids', (int) $groupId);
            })
            ->where('show', true)
            ->where(function ($query) {
                $query->whereNull('transfer_enable')
                    ->orWhere('transfer_enable', 0)
                    ->orWhereRaw('u + d < transfer_enable');
            })
            ->orderBy('sort', 'ASC')
            ->with('machine')
            ->get();

        // 列表只需三项运行时状态，少读两类缓存键
        ServerCacheBag::warm($servers, ServerCacheBag::SUFFIXES_LIST);

        $registry = app(ProtocolDefinitionRegistry::class);
        /** @var array<int|string, array|null> $machines 同一台机器只序列化一次 */
        $machines = [];
        $rows = [];

        foreach ($servers as $server) {
            // 虚拟节点继承父节点配置（合并后会同步 appends，避免 is_online 等字段丢失）
            if ($server->type === Server::TYPE_VIRTUAL) {
                $server = $server->getEffectiveAttribute();
            }

            // 先取属性数组，再就地修正字段：
            // 写模型属性每处都要走 setAttribute 的 mutator/cast/日期判定（约 1µs/次），
            // 直接改数组既省这些开销，又能保持键顺序与 $server->toArray() 完全一致
            // （port / rate 是已有列，改值不移动位置；ports / password / reality_mlkem
            //  是新增键，追加顺序与原来写模型的顺序相同）。
            $server->setAppends([]);
            $row = $server->attributesToArray();

            // 判断动态端口
            $rawPort = (string) $row['port'];
            if (str_contains($rawPort, '-')) {
                $row['port'] = (int) Helper::randomPort($rawPort);
                $row['ports'] = $rawPort;
            } else {
                $row['port'] = (int) $rawPort;
            }

            $definition = $registry->get((string) $server->type);
            $row['password'] = $definition
                ? $definition->generatePassword($server, $user)
                : (string) $user->uuid;
            $row['rate'] = $server->getCurrentRate();
            $row['reality_mlkem'] = self::shouldEmitRealityMlkem($server);

            // 订阅下发前将 REALITY 密钥规范为 RawURL Base64，避免客户端报 invalid REALITY public key
            if (!empty($row['protocol_settings']['reality_settings']) && is_array($row['protocol_settings']['reality_settings'])) {
                $row['protocol_settings']['reality_settings'] = Helper::normalizeRealitySettings($row['protocol_settings']['reality_settings']);
            }

            // 运行时字段由 runtimeState() 一次算出，避免 6 个访问器逐个走框架反射；
            // machine 关系按 machine_id 去重，10 台机器不再被序列化 300 次。
            $row += $server->runtimeState();
            $row['server_key'] = $definition?->resolveServerKey($server);

            if ($server->relationLoaded('machine')) {
                $machine = $server->getRelation('machine');
                if ($machine === null) {
                    $row['machine'] = null;
                } else {
                    $row['machine'] = $machines[$server->getAttributes()['machine_id']] ??= $machine->toArray();
                }
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * 判断订阅是否要为该 Reality 节点下发 support-x25519mlkem768。
     *
     * 优先级：
     *   1) 节点 reality_settings.support_x25519mlkem768 显式 true/false —— 手动开关最高；
     *   2) 未设置时按机器上报的 fboard-node 版本自动判断（>= v1.3.0 才需要）；
     *   3) 版本未知（sekai 节点端 / dev / 空）时保守返回 false，交手动开关决定。
     */
    public static function shouldEmitRealityMlkem(Server $server): bool
    {
        // 走协议访问器（内部有实例级 memo）以保证 trojan 旧字段回填与按协议定义
        // cast 的语义不变；这里只省掉 data_get 的路径解析与 machine 关系访问器。
        $settings = $server->protocol_settings ?? [];
        $reality = $settings['reality_settings'] ?? null;
        $manual = is_array($reality) ? ($reality['support_x25519mlkem768'] ?? null) : null;

        $version = '';
        if ($server->relationLoaded('machine')) {
            $machine = $server->getRelation('machine');
            if ($machine !== null) {
                $loadStatus = $machine->load_status;
                $version = (string) (is_array($loadStatus) ? ($loadStatus['version'] ?? '') : '');
            }
        }

        return self::decideRealityMlkem((int) ($settings['tls'] ?? 0), $manual, $version);
    }

    /**
     * 纯判断函数：手动开关优先，否则按 fboard-node 版本自动判断。
     * 独立出来便于单测，避免依赖 Server 模型的协议注册表副作用。
     */
    public static function decideRealityMlkem(int $tls, mixed $manual, string $version): bool
    {
        if ($manual !== null) {
            return (bool) $manual;
        }
        if ($tls !== 2) {
            return false;
        }
        $version = trim($version);
        if ($version === '' || !preg_match('/^v?\d+\.\d+/', $version)) {
            return false;
        }
        return version_compare($version, 'v1.3.0', '>=');
    }

    /**
     * 根据权限组获取可用的用户列表。
     *
     * 物理节点只按自身 group_ids 下发；子/虚拟节点权限组必须是父节点子集
     * （见 Server::assertGroupIdsWithinParent），因此不会出现「能订阅不能连」。
     *
     * @return Collection
     */
    public static function getAvailableUsers(Server $node)
    {
        $groupIds = $node->group_ids ?? [];
        if (empty($groupIds)) {
            return collect();
        }
        $users = User::toBase()
            ->whereIn('group_id', $groupIds)
            ->whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                    ->orWhere('expired_at', NULL);
            })
            ->where('banned', 0)
            ->select([
                'id',
                'uuid',
                'speed_limit',
                'device_limit'
            ])
            ->get();

        // 部分协议（如 Sudoku）要求节点用户列表的 uuid 字段为派生密钥而非原始 uuid
        $definition = app(ProtocolDefinitionRegistry::class)->get((string) ($node->type ?? ''));
        if ($definition?->transformNodeUserUuid) {
            $users = $users->map(function ($user) use ($node) {
                $userModel = new User();
                $userModel->forceFill(['uuid' => $user->uuid]);
                $user->uuid = $node->generateServerPassword($userModel);
                return $user;
            });
        }

        return HookManager::filter('server.users.get', $users, $node);
    }

    // 获取路由规则
    public static function getRoutes(array $routeIds)
    {
        $routes = ServerRoute::select(['id', 'match', 'action', 'action_value'])->whereIn('id', $routeIds)->get();
        return $routes;
    }

    /**
     * 处理节点流量数据汇报
     *
     * 防刷额度：单条 u+d 超过 100TB 视为异常直接丢弃；单次上报超过 20000 条时截断，
     * 避免恶意节点用超大值/海量条目刷爆用户额度或打满队列。
     */
    public const TRAFFIC_SINGLE_ENTRY_MAX_BYTES = 100 * 1024 * 1024 * 1024 * 1024; // 100TB
    public const TRAFFIC_REPORT_MAX_ENTRIES = 20000;

    public static function processTraffic(Server $node, array $traffic): void
    {
        // 只接受非负增量：负值会把用户 u/d 打穿，造成流量“回退”/刷重置。
        $data = array_filter($traffic, fn($item) =>
            is_array($item) && count($item) === 2
            && is_numeric($item[0]) && is_numeric($item[1])
            && (float) $item[0] >= 0
            && (float) $item[1] >= 0
            && ((float) $item[0] + (float) $item[1]) <= self::TRAFFIC_SINGLE_ENTRY_MAX_BYTES
        );

        if (empty($data)) {
            return;
        }

        // 单次上报条数上限：超出部分直接截断（保留前 N 条）。
        if (count($data) > self::TRAFFIC_REPORT_MAX_ENTRIES) {
            $data = array_slice($data, 0, self::TRAFFIC_REPORT_MAX_ENTRIES, true);
        }

        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;

        Cache::put(CacheKey::get("SERVER_{$nodeType}_ONLINE_USER", $nodeId), count($data), 3600);
        Cache::put(CacheKey::get("SERVER_{$nodeType}_LAST_PUSH_AT", $nodeId), time(), 3600);

        (new UserService())->trafficFetch($node, $node->type, $data);
    }

    /**
     * 处理节点在线设备汇报
     */
    public static function processAlive(int $nodeId, array $alive): void
    {
        $service = app(DeviceStateService::class);
        $affected = [];
        foreach ($alive as $uid => $ips) {
            // 非法 uid（<=0）直接丢弃：防止脏数据写入设备状态或污染在线统计。
            if ((int) $uid <= 0) {
                continue;
            }
            // Batched online_count write-back below instead of one UPDATE/row.
            $service->setDevices((int) $uid, $nodeId, (array) $ips, false);
            $affected[] = (int) $uid;
        }
        $service->notifyUpdates($affected);

        // Signal the WS worker to fan-out sync.devices to every online node.
        // Prefer the dedicated helper when available; fall back to the Redis
        // flag so this still works from the Octane process.
        if (class_exists(NodeEventHandlers::class)) {
            NodeEventHandlers::markAllOnlineNodesForDevicePush();
        } else {
            Redis::setex('device:push_all', 60, '1');
        }
    }

    /**
     * 处理节点在线人数 / 连接数汇报
     *
     * $online 为 uid => 设备数（distinct IP）快照；键数量即当前在线用户数。
     * 空数组表示该节点当前无在线用户，需写 0 以清掉陈旧 ONLINE_USER。
     */
    public static function processOnline(Server $node, array $online): void
    {
        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);
        $nodeType = $node->type;
        $nodeId = $node->id;
        $nodeTypeUpper = strtoupper($nodeType);

        // 管理端「在线人数」读 SERVER_*_ONLINE_USER；优先用真实在线快照，而非本周期有流量的用户数
        // 非法 uid（<=0）先过滤，不计入在线人数、不写连接数缓存。
        $online = array_filter($online, fn($conn, $uid) => (int) $uid > 0, ARRAY_FILTER_USE_BOTH);
        Cache::put(
            CacheKey::get("SERVER_{$nodeTypeUpper}_ONLINE_USER", $nodeId),
            count($online),
            $cacheTime
        );

        foreach ($online as $uid => $conn) {
            $cacheKey = CacheKey::get("USER_ONLINE_CONN_{$nodeType}_{$nodeId}", $uid);
            Cache::put($cacheKey, (int) $conn, $cacheTime);
        }
    }

    /**
     * 处理节点负载状态汇报
     */
    public static function processStatus(Server $node, array $status): void
    {
        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;

        $statusData = [
            'cpu' => (float) ($status['cpu'] ?? 0),
            'mem' => [
                'total' => (int) ($status['mem']['total'] ?? 0),
                'used' => (int) ($status['mem']['used'] ?? 0),
            ],
            'swap' => [
                'total' => (int) ($status['swap']['total'] ?? 0),
                'used' => (int) ($status['swap']['used'] ?? 0),
            ],
            'disk' => [
                'total' => (int) ($status['disk']['total'] ?? 0),
                'used' => (int) ($status['disk']['used'] ?? 0),
            ],
            'updated_at' => now()->timestamp,
            'kernel_status' => $status['kernel_status'] ?? null,
        ];

        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);
        cache([
            CacheKey::get("SERVER_{$nodeType}_LOAD_STATUS", $nodeId) => $statusData,
            CacheKey::get("SERVER_{$nodeType}_LAST_LOAD_AT", $nodeId) => now()->timestamp,
        ], $cacheTime);
    }

    /**
     * 标记节点心跳
     */
    public static function touchNode(Server $node): void
    {
        Cache::put(
            CacheKey::get('SERVER_' . strtoupper($node->type) . '_LAST_CHECK_AT', $node->id),
            time(),
            3600
        );
    }

    /**
     * Update node metrics and load status
     */
    public static function updateMetrics(Server $node, array $metrics): void
    {
        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;
        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);

        $metricsData = [
            'uptime' => (int) ($metrics['uptime'] ?? 0),
            'goroutines' => (int) ($metrics['goroutines'] ?? 0),
            'active_connections' => (int) ($metrics['active_connections'] ?? 0),
            'total_connections' => (int) ($metrics['total_connections'] ?? 0),
            'total_users' => (int) ($metrics['total_users'] ?? 0),
            'active_users' => (int) ($metrics['active_users'] ?? 0),
            'inbound_speed' => (int) ($metrics['inbound_speed'] ?? 0),
            'outbound_speed' => (int) ($metrics['outbound_speed'] ?? 0),
            'cpu_per_core' => $metrics['cpu_per_core'] ?? [],
            'load' => $metrics['load'] ?? [],
            'speed_limiter' => $metrics['speed_limiter'] ?? [],
            'gc' => $metrics['gc'] ?? [],
            'api' => $metrics['api'] ?? [],
            'ws' => $metrics['ws'] ?? [],
            'limits' => $metrics['limits'] ?? [],
            'updated_at' => now()->timestamp,
            'kernel_status' => (bool) ($metrics['kernel_status'] ?? false),
        ];

        Cache::put(
            CacheKey::get('SERVER_' . $nodeType . '_METRICS', $nodeId),
            $metricsData,
            $cacheTime
        );
    }

    /**
     * 构建节点守护进程配置。
     * 协议字段由 ProtocolDefinition.serverConfigBuilder（插件注册）生成；
     * 公共字段（路由/出站/证书）在此追加，最后经 protocols.server_config 钩子扩展。
     */
    public static function buildNodeConfig(Server $node): array
    {
        $nodeType = $node->type;
        $protocolSettings = $node->protocol_settings;

        $baseConfig = [
            'protocol' => $nodeType,
            'listen_ip' => '0.0.0.0',
            'server_port' => (int) $node->server_port,
            'network' => data_get($protocolSettings, 'network'),
            'networkSettings' => data_get($protocolSettings, 'network_settings') ?: null,
            'accept_proxy_protocol' => (bool) data_get($protocolSettings, 'accept_proxy_protocol', false),
            'maintenance_mode' => (bool) admin_setting('maintenance_mode', 0),
        ];

        // 协议专属配置：由 CoreProtocols 等插件在 registerProtocolDefinition 时注册的 builder 生成
        $definition = app(ProtocolDefinitionRegistry::class)->get($nodeType);
        $response = $definition
            ? $definition->buildServerConfig($node, $baseConfig)
            : [];

        if (!empty($node['route_ids'])) {
            $response['routes'] = self::getRoutes($node['route_ids']);
        }

        if (!empty($node['custom_outbounds'])) {
            $response['custom_outbounds'] = $node['custom_outbounds'];
        }

        if (!empty($node['custom_routes'])) {
            $response['custom_routes'] = $node['custom_routes'];
        }

        if (!empty($node['cert_config'])) {
            $certConfig = $node['cert_config'];
            // Normalize: accept both "mode" and "cert_mode" from the database
            if (isset($certConfig['mode']) && !isset($certConfig['cert_mode'])) {
                $certConfig['cert_mode'] = $certConfig['mode'];
                unset($certConfig['mode']);
            }
            if (data_get($certConfig, 'cert_mode') !== 'none') {
                $response['cert_config'] = $certConfig;
            }
        }

        // 插件可在完整配置上追加/覆盖字段（初始值为已构建的配置，与文档一致）
        return HookManager::filter('protocols.server_config', $response, $node);
    }

    /**
     * 根据协议类型和标识获取服务器
     * @param int $serverId
     * @param string $serverType
     * @return Server|null
     */
    public static function getServer($serverId, ?string $serverType = null): Server | null
    {
        return Server::query()
            ->when($serverType, function ($query) use ($serverType) {
                $query->where('type', Server::normalizeType($serverType));
            })
            ->where(function ($query) use ($serverId) {
                $query->where('code', (string) $serverId)
                    ->orWhere('id', $serverId);
            })
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [(string) $serverId])
            ->first();
    }

    /**
     * Resolve Hysteria2 listen port range for the node daemon.
     *
     * When the client-facing port is a range (e.g. "10000-20000"), the node must
     * listen on every port in that range so client UDP port hopping works.
     * Returns null for a single port (node keeps using server_port only).
     *
     * Caps range span at 1024 ports to avoid exhausting UDP sockets.
     */
    public static function hysteriaListenPorts(Server $node): ?string
    {
        $raw = trim((string) $node->port);
        if ($raw === '' || !str_contains($raw, '-')) {
            return null;
        }

        $parts = preg_split('/\s*-\s*/', $raw, 2);
        if (count($parts) !== 2) {
            return null;
        }

        $start = (int) $parts[0];
        $end = (int) $parts[1];
        if ($start < 1 || $start > 65535 || $end < 1 || $end > 65535 || $end < $start) {
            return null;
        }

        // Large ranges create one UDP socket per port; hard-cap for safety.
        if (($end - $start + 1) > 1024) {
            return null;
        }

        return $start . '-' . $end;
    }
}
