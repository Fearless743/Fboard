<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\App;
use App\Traits\HasPinyinSearch;
use App\Utils\Helper;
use App\Utils\ServerCacheBag;
use App\Models\User;
use App\Services\ProtocolDefinitionRegistry;
use Illuminate\Database\Eloquent\Casts\Attribute;
use App\Models\Concerns\SerializesAttributesFast;

/**
 * App\Models\Server
 *
 * @property int $id
 * @property string $name 节点名称
 * @property string $type 服务类型
 * @property string $host 主机地址
 * @property string|int $port 端口
 * @property int|null $server_port 服务器端口
 * @property array|null $group_ids 分组IDs
 * @property array|null $route_ids 路由IDs
 * @property array|null $tags 标签
 * @property boolean $show 是否显示
 * @property string|null $allow_insecure 是否允许不安全
 * @property string|null $network 网络类型
 * @property int|null $parent_id 父节点ID
 * @property float|null $rate 倍率
 * @property boolean $rate_time_enable 是否启用时间范围功能
 * @property array|null $rate_time_ranges 倍率时间范围
 * @property int|null $sort 排序
 * @property array|null $protocol_settings 协议设置
 * @property int $created_at
 * @property int $updated_at
 *
 * @property-read Server|null $parent 父节点
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Server> $virtualChildren 虚拟子节点
 * @property-read \Illuminate\Database\Eloquent\Collection<int, StatServer> $stats 节点统计
 *
 * @property-read int|null $last_check_at 最后检查时间（Unix时间戳）
 * @property-read int|null $last_push_at 最后推送时间（Unix时间戳）
 * @property-read int $online 在线用户数
 * @property-read int $online_conn 在线连接数
 * @property-read array|null $metrics 节点指标指标
 * @property-read int $is_online 是否在线（1在线 0离线）
 * @property-read string $available_status 可用状态描述
 * @property-read string $cache_key 缓存键
 * @property string|null $ports 端口范围
 * @property string|null $password 密码
 * @property int|null $u 上行流量
 * @property int|null $d 下行流量
 * @property int|null $total 总流量
 * @property-read array|null $load_status 负载状态（包含CPU、内存、交换区、磁盘信息）
 *
 * @property int $transfer_enable 流量上限，0或者null表示不限制
 * @property int $u 当前上传流量
 * @property int $d 当前下载流量
 */
class Server extends Model
{
    use SerializesAttributesFast;
    use HasPinyinSearch;

    /**
    /**
     * 虚拟节点（非协议类型；展示用，继承父节点配置）。
     * 协议 type 字符串常量见 Plugin\CoreProtocols\ProtocolTypes。
     */
    public const TYPE_VIRTUAL = "virtual";

    public const STATUS_OFFLINE = 0;
    public const STATUS_ONLINE_NO_PUSH = 1;
    public const STATUS_ONLINE = 2;

    public const CHECK_INTERVAL = 300; // 5 minutes in seconds

    public static function getValidTypes(): array
    {
        return app(ProtocolDefinitionRegistry::class)->getValidTypes();
    }

    protected static function booted(): void
    {
        // 任意写入路径都强制：子/虚拟节点 group_ids ⊆ 父节点
        static::saving(function (Server $server) {
            if (!$server->parent_id) {
                return;
            }
            // 仅约束虚拟子节点；普通节点不应挂 parent_id（历史数据除外）
            if ($server->type !== self::TYPE_VIRTUAL && $server->getOriginal('type') !== self::TYPE_VIRTUAL) {
                return;
            }

            $parent = $server->relationLoaded('parent')
                ? $server->parent
                : static::query()->find($server->parent_id);
            if (!$parent) {
                throw new \InvalidArgumentException('父节点不存在');
            }
            if ($parent->type === self::TYPE_VIRTUAL) {
                throw new \InvalidArgumentException('不能在虚拟节点下再创建子节点');
            }

            $server->group_ids = self::assertGroupIdsWithinParent(
                $server->group_ids,
                $parent->group_ids,
            );
        });

        // 父节点删除时级联删除其虚拟子节点（含单删与逐模型批量删除）
        static::deleting(function (Server $server) {
            if ($server->type === self::TYPE_VIRTUAL) {
                return;
            }

            static::query()
                ->where("parent_id", $server->id)
                ->where("type", self::TYPE_VIRTUAL)
                ->get()
                ->each(static fn (Server $child) => $child->delete());
        });
    }

    protected $table = "v2_server";

    protected $guarded = ["id"];

    /**
     * 需要生成拼音索引的字段
     */
    protected array $pinyinSearchable = ["name"];

    protected $casts = [
        "group_ids" => "array",
        "route_ids" => "array",
        "tags" => "array",
        "protocol_settings" => "array",
        "custom_outbounds" => "array",
        "custom_routes" => "array",
        "cert_config" => "array",
        "last_check_at" => "integer",
        "last_push_at" => "integer",
        "show" => "boolean",
        "enabled" => "boolean",
        "created_at" => "timestamp",
        "updated_at" => "timestamp",
        "rate_time_ranges" => "array",
        "rate_time_enable" => "boolean",
        "transfer_enable" => "integer",
        "u" => "integer",
        "d" => "integer",
        "machine_id" => "integer",
    ];

    public static function getProtocolConfigurations(): array
    {
        // 由注册表按定义版本缓存：节点列表里 protocol_settings 访问器每个节点都要用
        return app(ProtocolDefinitionRegistry::class)->getCastConfigurations();
    }

    private function castValueWithConfig($value, array $config)
    {
        if ($value === null && $config["type"] !== "object") {
            return $config["default"] ?? null;
        }

        return match ($config["type"]) {
            "integer" => (int) $value,
            "boolean" => (bool) $value,
            // 兼容历史 array 存法（如 anytls padding_scheme）：按行拼成字符串
            "string" => is_array($value)
                ? implode("\n", array_map(static fn($v) => (string) $v, $value))
                : (string) $value,
            "array" => (array) $value,
            "object" => is_array($value)
                ? $this->castSettingsWithConfig($value, $config["fields"])
                : $config["default"] ?? null,
            default => $value,
        };
    }

    private function castSettingsWithConfig(
        array $settings,
        array $configs,
    ): array {
        $result = [];
        foreach ($configs as $key => $config) {
            $value = $settings[$key] ?? null;
            $result[$key] = $this->castValueWithConfig($value, $config);
        }
        return $result;
    }

    /**
     * Trojan 早期版本把 server_name / allow_insecure 放在 protocol_settings 根级，
     * 现统一为 tls_settings.*。此处回填旧数据，防止历史节点订阅丢失 SNI。
     */
    private static function normalizeTrojanTlsSettings(array $settings): array
    {
        $tlsSettings = $settings['tls_settings'] ?? null;
        if (!is_array($tlsSettings)) {
            $tlsSettings = [];
        }

        $tlsServerName = $tlsSettings['server_name'] ?? null;
        if ($tlsServerName === null || $tlsServerName === '') {
            $legacyServerName = $settings['server_name'] ?? null;
            if ($legacyServerName !== null && $legacyServerName !== '') {
                $tlsSettings['server_name'] = $legacyServerName;
            }
        }

        if (!array_key_exists('allow_insecure', $tlsSettings) || $tlsSettings['allow_insecure'] === null) {
            if (array_key_exists('allow_insecure', $settings)) {
                $tlsSettings['allow_insecure'] = (bool) $settings['allow_insecure'];
            }
        }

        if ($tlsSettings !== []) {
            $settings['tls_settings'] = $tlsSettings;
        }

        return $settings;
    }

    /**
     * 上次 protocol_settings 访问器的入参与结果（实例级 memo）。
     *
     * 节点列表 / 订阅路径会在同一节点上多次读 protocol_settings（REALITY 判断、
     * 密钥规范化、toArray 序列化各一次），而 json_decode + 按协议定义 cast 的
     * 结果只取决于原始 JSON 与节点类型，重复计算纯属浪费。
     *
     * @var array{type: string|null, raw: string, value: array}|null
     */
    private ?array $protocolSettingsMemo = null;

    public function getProtocolSettingsAttribute($value)
    {
        $raw = is_string($value) ? $value : null;
        $type = $this->type;
        $canonicalType = self::normalizeType($type) ?? (string) $type;

        if ($raw !== null
            && $this->protocolSettingsMemo !== null
            && $this->protocolSettingsMemo['raw'] === $raw
            && $this->protocolSettingsMemo['type'] === $type) {
            return $this->protocolSettingsMemo['value'];
        }

        $settings = json_decode((string) $value, true) ?? [];
        if ($canonicalType === 'trojan') {
            $settings = self::normalizeTrojanTlsSettings($settings);
        }
        // 历史节点可能仍保存别名类型（如 v2ray / hysteria2），按规范协议类型取配置，
        // 否则配置表命中为空会把已保存的 protocol_settings 整段丢弃。
        $configs = self::getProtocolConfigurations()[$canonicalType] ?? [];
        $settings = $this->castSettingsWithConfig($settings, $configs);

        if ($raw !== null) {
            $this->protocolSettingsMemo = ['type' => $type, 'raw' => $raw, 'value' => $settings];
        }

        return $settings;
    }

    public function setProtocolSettingsAttribute($value)
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        $value ??= [];
        $type = (string) $this->type;
        $canonicalType = self::normalizeType($type) ?? $type;
        if ($canonicalType === 'trojan') {
            // 兼容旧版根级 server_name/allow_insecure，保存时一并迁移进 tls_settings
            $value = self::normalizeTrojanTlsSettings($value);
        }

        $configs = self::getProtocolConfigurations()[$canonicalType] ?? [];
        $castedSettings = $this->castSettingsWithConfig($value, $configs);

        // 保存时规范化 REALITY 密钥为 RawURL Base64，与 Xray/mihomo 一致
        if (!empty($castedSettings['reality_settings']) && is_array($castedSettings['reality_settings'])) {
            $castedSettings['reality_settings'] = Helper::normalizeRealitySettings($castedSettings['reality_settings']);
        }

        $this->attributes["protocol_settings"] = json_encode($castedSettings);
    }

    /**
     * 规范化权限组 ID 列表为去重字符串数组。
     *
     * @param  mixed  $value
     * @return list<string>
     */
    public static function normalizeGroupIdList($value): array
    {
        if (is_null($value)) {
            return [];
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [$value];
        }
        if (!is_array($value)) {
            $value = [$value];
        }

        $normalized = [];
        foreach ($value as $id) {
            if ($id === null || $id === '') {
                continue;
            }
            $key = (string) $id;
            if (!in_array($key, $normalized, true)) {
                $normalized[] = $key;
            }
        }

        return $normalized;
    }

    /**
     * 校验子/虚拟节点权限组必须是父节点权限组的子集。
     *
     * 连接由父节点进程承载，父节点只按自身 group_ids 下发用户；
     * 若子节点多出父节点没有的组，会出现「能订阅、不能连接」。
     *
     * @param  array<int|string>|null  $childGroupIds
     * @param  array<int|string>|null  $parentGroupIds
     * @return list<string> 规范化后的子节点 group_ids
     *
     * @throws \InvalidArgumentException
     */
    public static function assertGroupIdsWithinParent(
        $childGroupIds,
        $parentGroupIds,
    ): array {
        $child = self::normalizeGroupIdList($childGroupIds);
        $parent = self::normalizeGroupIdList($parentGroupIds);
        $extra = array_values(array_diff($child, $parent));
        if ($extra !== []) {
            throw new \InvalidArgumentException(
                '子节点权限组不能超出父节点：' . implode(', ', $extra),
            );
        }

        return $child;
    }

    /**
     * 父节点权限组缩减后，裁剪虚拟子节点中超出的组，保持「子 ⊆ 父」。
     */
    public function syncVirtualChildrenGroupIds(): void
    {
        if ($this->type === self::TYPE_VIRTUAL || !$this->id) {
            return;
        }

        $parentGroups = self::normalizeGroupIdList($this->group_ids);
        $children = static::query()
            ->where('parent_id', $this->id)
            ->where('type', self::TYPE_VIRTUAL)
            ->get();

        foreach ($children as $child) {
            $current = self::normalizeGroupIdList($child->group_ids);
            $clipped = array_values(array_intersect($current, $parentGroups));
            // 比较集合（与顺序无关）
            $same =
                count($current) === count($clipped)
                && array_diff($current, $clipped) === [];
            if ($same) {
                continue;
            }
            // 静默更新，避免子节点 group_ids 变更再触发无意义的 fullSync
            $child->group_ids = $clipped;
            $child->saveQuietly();
        }
    }

    /**
     * 统一将 group_ids 序列化为字符串数组，避免 JSON_CONTAINS 因类型不匹配导致查询失败。
     *
     * MySQL JSON_CONTAINS 对类型严格敏感：
     *   - 数据库存为 [16,15,14,12] (整型) 时，传 "(string) 14" 不会命中
     *   - 数据库存为 ["16","15","14","12"] (字符串) 时，传 "(int) 14" 不会命中
     * 通过在 setter 中统一转为字符串，确保后续 whereJsonContains((string) $id) 能稳定命中。
     */
    public function setGroupIdsAttribute($value)
    {
        if (is_null($value)) {
            $this->attributes["group_ids"] = null;
            return;
        }
        $normalized = self::normalizeGroupIdList($value);
        $this->attributes["group_ids"] = json_encode($normalized);
    }

    /**
     * 生成订阅/节点侧用户密码。逻辑由协议插件 passwordGenerator 提供。
     */
    public function generateServerPassword(User $user): string
    {
        $definition = app(ProtocolDefinitionRegistry::class)->get((string) $this->type);
        if ($definition) {
            return $definition->generatePassword($this, $user);
        }

        return (string) $user->uuid;
    }

    public static function normalizeType(?string $type): string|null
    {
        return app(ProtocolDefinitionRegistry::class)->normalizeType($type);
    }

    public static function isValidType(?string $type): bool
    {
        return $type
            ? in_array(self::normalizeType($type), self::getValidTypes(), true)
            : true;
    }

    public function getAvailableStatusAttribute(): int
    {
        return $this->computeAvailableStatus();
    }

    /**
     * 一次算出列表需要的运行时字段（与逐个访问器输出完全一致）。
     *
     * 节点列表 / 订阅一次要序列化几百个节点，逐个走 Eloquent 的
     * mutateAttributeForArray → 反射 → Attribute 闭包 会产生数倍开销；
     * 这里直接读取已预热的运行时缓存并复用同一份时间基准。
     *
     * 键顺序与访问器 append 顺序保持一致：
     * last_check_at, last_push_at, online, is_online, available_status, cache_key。
     *
     * @return array<string, mixed>
     */
    public function runtimeState(): array
    {
        $now = time();
        // 直接读原始属性，避开 type / parent_id / id 的属性访问器链路
        $rawType = (string) ($this->attributes['type'] ?? '');
        $rawId = (int) ($this->attributes['id'] ?? 0);
        $type = strtoupper($rawType);
        $id = (int) ($this->attributes['parent_id'] ?? 0) ?: $rawId;

        $lastCheckAt = ServerCacheBag::getFor($type, $id, 'LAST_CHECK_AT');
        $lastPushAt = ServerCacheBag::getFor($type, $id, 'LAST_PUSH_AT');
        $isOnline = $this->computeIsOnline($lastCheckAt, $now);

        return [
            'last_check_at' => $lastCheckAt,
            'last_push_at' => $lastPushAt,
            'online' => ServerCacheBag::getFor($type, $id, 'ONLINE_USER') ?? 0,
            'is_online' => $isOnline,
            'available_status' => $this->computeAvailableStatus($lastCheckAt, $lastPushAt, $now),
            'cache_key' => "{$rawType}-{$rawId}-{$this->updated_at}-{$isOnline}",
        ];
    }

    private function computeIsOnline(mixed $lastCheckAt, ?int $now = null): int
    {
        // last_check_at 为空视为离线；窗口与 CHECK_INTERVAL 一致
        if (!$lastCheckAt) {
            return 0;
        }

        return ($now ?? time()) - self::CHECK_INTERVAL > $lastCheckAt ? 0 : 1;
    }

    private function computeAvailableStatus(mixed $lastCheckAt = null, mixed $lastPushAt = null, ?int $now = null): int
    {
        $now ??= time();
        $lastCheckAt ??= $this->last_check_at;

        if (!$lastCheckAt || $now - self::CHECK_INTERVAL >= $lastCheckAt) {
            return self::STATUS_OFFLINE;
        }

        $lastPushAt ??= $this->last_push_at;
        if (!$lastPushAt || $now - self::CHECK_INTERVAL >= $lastPushAt) {
            return self::STATUS_ONLINE_NO_PUSH;
        }

        return self::STATUS_ONLINE;
    }

    private function computeCacheKey(int $isOnline): string
    {
        return "{$this->type}-{$this->id}-{$this->updated_at}-{$isOnline}";
    }

    /**
     * 获取合并后的有效配置（子节点继承父节点配置）
     *
     * 以父节点为底克隆以保证协议/倍率等字段完整；再覆盖展示字段。
     * 必须写回 parent_id，以便 last_check_at / is_online 等访问器按父节点缓存键解析；
     * 并同步 $appends，避免 toArray 后丢失 is_online 等字段（用户节点列表 500）。
     */
    public function getEffectiveAttribute(): self
    {
        if (!$this->parent_id || !$this->parent) {
            return $this;
        }
        $parent = $this->parent;
        $merged = clone $parent;
        $merged->id = $this->id;
        $merged->name = $this->name;
        $merged->host = $this->host;
        $merged->port = $this->port;
        $merged->server_port = $this->server_port;
        $merged->group_ids = $this->group_ids;
        $merged->tags = $this->tags;
        $merged->show = $this->show;
        $merged->sort = $this->sort;
        // 保留子节点 parent_id，访问器才能用「父节点 id」读 LAST_CHECK 等缓存
        $merged->parent_id = $this->parent_id;
        $merged->setAppends(array_values(array_unique(array_merge(
            $this->getAppends(),
            $parent->getAppends(),
            [
                'last_check_at',
                'last_push_at',
                'online',
                'is_online',
                'available_status',
                'cache_key',
                'server_key',
            ],
        ))));

        return $merged;
    }

    /**
     * 创建虚拟节点（继承父节点配置）
     */
    public static function createVirtual(array $data): self
    {
        $parentId = $data["parent_id"] ?? null;
        if (!$parentId || !($parent = self::find($parentId))) {
            throw new \InvalidArgumentException("父节点不存在");
        }
        if ($parent->type === self::TYPE_VIRTUAL) {
            throw new \InvalidArgumentException("不能在虚拟节点下再创建子节点");
        }

        // 权限组必须是父节点子集；未指定时默认继承父节点全部权限组
        if (array_key_exists("group_ids", $data) && $data["group_ids"] !== null) {
            $data["group_ids"] = self::assertGroupIdsWithinParent(
                $data["group_ids"],
                $parent->group_ids,
            );
        } else {
            $data["group_ids"] = self::normalizeGroupIdList($parent->group_ids);
        }

        $data["type"] = "virtual";
        $data["protocol_settings"] = $parent->protocol_settings;
        $data["rate"] = $parent->rate;
        $data["show"] = $data["show"] ?? $parent->show;
        $data["listen_address"] =
            $data["listen_address"] ?? $parent->listen_address;
        $data["server_port"] = $data["server_port"] ?? $parent->server_port;
        $data["banned"] = $data["banned"] ?? ($parent->banned ?? false);
        $data["traffic_limit"] =
            $data["traffic_limit"] ?? ($parent->traffic_limit ?? 0);
        $data["sort"] = $parent->sort ?? 0;

        return self::create($data);
    }

    /**
     * 获取虚拟节点列表（从 protocol_settings.virtual_nodes JSON 字段）
     */
    public function getVirtualNodes(): array
    {
        $settings = $this->protocol_settings ?? [];
        return $settings["virtual_nodes"] ?? [];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, "parent_id", "id");
    }

    /**
     * 虚拟子节点（type=virtual，parent_id 指向本节点）
     */
    public function virtualChildren(): HasMany
    {
        return $this->hasMany(self::class, "parent_id", "id")->where(
            "type",
            self::TYPE_VIRTUAL,
        );
    }

    public function stats(): HasMany
    {
        return $this->hasMany(StatServer::class, "server_id", "id");
    }

    public function machine(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ServerMachine::class, "machine_id");
    }

    public function groups()
    {
        return ServerGroup::whereIn("id", $this->group_ids ?? [])->get();
    }

    public function routes()
    {
        return ServerRoute::whereIn("id", $this->route_ids)->get();
    }

    /**
     * 最后检查时间访问器
     *
     * 走 ServerCacheBag：列表入口一次 Cache::many 预热后，这里只读内存，
     * 避免每节点每次访问都打一次缓存（Redis 下即一次 RTT）。
     */
    protected function lastCheckAt(): Attribute
    {
        return Attribute::make(
            get: fn () => ServerCacheBag::get($this, "LAST_CHECK_AT"),
        );
    }

    /**
     * 最后推送时间访问器
     */
    protected function lastPushAt(): Attribute
    {
        return Attribute::make(
            get: fn () => ServerCacheBag::get($this, "LAST_PUSH_AT"),
        );
    }

    /**
     * 在线用户数访问器
     */
    protected function online(): Attribute
    {
        return Attribute::make(
            get: fn () => ServerCacheBag::get($this, "ONLINE_USER") ?? 0,
        );
    }

    /**
     * 是否在线访问器
     */
    protected function isOnline(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->computeIsOnline($this->last_check_at),
        );
    }

    /**
     * 缓存键访问器
     */
    protected function cacheKey(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->computeCacheKey($this->is_online),
        );
    }

    /**
     * 服务器密钥访问器（由协议插件 serverKeyResolver 提供，如 Shadowsocks）
     */
    protected function serverKey(): Attribute
    {
        return Attribute::make(
            get: function () {
                $definition = app(ProtocolDefinitionRegistry::class)->get((string) $this->type);

                return $definition?->resolveServerKey($this);
            },
        );
    }

    /**
     * 指标指标访问器
     */
    protected function metrics(): Attribute
    {
        return Attribute::make(
            get: fn () => ServerCacheBag::get($this, "METRICS"),
        );
    }

    /**
     * 版本号访问器（从 metrics 缓存中读取）
     */
    protected function version(): Attribute
    {
        return Attribute::make(
            get: function () {
                $metrics = $this->metrics;
                return $metrics["version"] ?? null;
            },
        );
    }

    /**
     * 在线连接数访问器
     */
    protected function onlineConn(): Attribute
    {
        return Attribute::make(
            get: function () {
                return $this->metrics["active_connections"] ?? 0;
            },
        );
    }

    /**
     * 负载状态访问器
     */
    protected function loadStatus(): Attribute
    {
        return Attribute::make(
            get: fn () => ServerCacheBag::get($this, "LOAD_STATUS"),
        );
    }

    public function getCurrentRate(): float
    {
        if (!$this->rate_time_enable) {
            return (float) $this->rate;
        }

        $now = now()->format("H:i");
        $ranges = $this->rate_time_ranges ?? [];
        $matchedRange = collect($ranges)->first(
            fn($range) => $now >= $range["start"] && $now <= $range["end"],
        );

        return $matchedRange
            ? (float) $matchedRange["rate"]
            : (float) $this->rate;
    }
}
