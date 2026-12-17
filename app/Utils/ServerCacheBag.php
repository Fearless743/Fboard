<?php

namespace App\Utils;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;

/**
 * 节点运行时缓存的请求级批量读取器。
 *
 * Server 的运行时访问器（last_check_at / last_push_at / online / metrics /
 * load_status）都按「SERVER_{TYPE}_{ID}_{SUFFIX}」逐键读缓存。节点列表接口
 * 一次要读 N 个节点的多类键，逐键 Cache::get 会产生 N×k 次往返（Redis 下
 * 即 N×k 次 RTT），是订阅 / 用户节点列表的主要耗时。
 *
 * 本类在进入列表构建前用一次 Cache::many() 把所有键读进内存，之后访问器
 * 按「TYPE|ID」二级索引命中内存；未预热的键仍回落 Cache::get，语义与直接
 * 读缓存一致。
 *
 * Octane 常驻进程下必须按请求清理：入口与 finally 各 flush 一次，
 * 避免上一个请求的节点状态泄漏到下一个请求。
 */
class ServerCacheBag
{
    /** 用户节点列表 / 订阅需要的运行时字段 */
    public const SUFFIXES_LIST = [
        'LAST_CHECK_AT',
        'LAST_PUSH_AT',
        'ONLINE_USER',
    ];

    /** 管理端节点列表额外需要的运行时字段 */
    public const SUFFIXES_ADMIN = [
        'LAST_CHECK_AT',
        'LAST_PUSH_AT',
        'ONLINE_USER',
        'METRICS',
        'LOAD_STATUS',
    ];

    /** 兼容旧引用：全量后缀 */
    public const SUFFIXES = self::SUFFIXES_ADMIN;

    /**
     * 预热结果，按「TYPE|ID」二级索引，避免每次读取都重新拼缓存键。
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $values = [];

    private static bool $warmed = false;

    /**
     * 缓存键记忆表，按「TYPE|ID」二级索引。
     *
     * @var array<string, array<string, string>>
     */
    private static array $keyCache = [];

    /**
     * 批量预热一批节点的运行时缓存（单次 Cache::many）。
     *
     * @param  iterable<Server>  $servers
     * @param  list<string>  $suffixes  需要的运行时字段后缀
     */
    public static function warm(iterable $servers, array $suffixes = self::SUFFIXES_LIST): void
    {
        $keys = [];
        $buckets = [];
        foreach ($servers as $server) {
            $bucket = self::bucketKey($server);
            if (!isset($buckets[$bucket])) {
                $buckets[$bucket] = [
                    'type' => strtoupper((string) $server->type),
                    'id' => (int) ($server->parent_id ?: $server->id),
                ];
            }
            foreach ($suffixes as $suffix) {
                $keys[$bucket . "\0" . $suffix] = true;
            }
        }

        $values = [];
        if ($keys !== []) {
            $cacheKeys = [];
            $plan = [];
            foreach (array_keys($keys) as $compound) {
                [$bucket, $suffix] = explode("\0", $compound, 2);
                $cacheKey = self::cacheKey($buckets[$bucket]['type'], $buckets[$bucket]['id'], $suffix);
                $cacheKeys[] = $cacheKey;
                $plan[$cacheKey] = [$bucket, $suffix];
            }

            $raw = Cache::many($cacheKeys);
            foreach ($plan as $cacheKey => [$bucket, $suffix]) {
                $values[$bucket][$suffix] = $raw[$cacheKey] ?? null;
            }
        }

        self::$values = $values;
        self::$warmed = true;
    }

    /**
     * 读取单个节点的某类运行时缓存值。
     *
     * 已预热但键不存在时返回 null（与 Cache::get 未命中一致），不回落到
     * 二次缓存查询；未预热时回落 Cache::get。
     */
    public static function get(Server $server, string $suffix): mixed
    {
        return self::getFor(
            strtoupper((string) $server->type),
            (int) ($server->parent_id ?: $server->id),
            $suffix,
        );
    }

    /**
     * 按「大写协议类型 + 节点 id」直接取，供批量路径避开模型属性访问器。
     */
    public static function getFor(string $type, int $id, string $suffix): mixed
    {
        if (self::$warmed) {
            $bucket = $type . '|' . $id;
            if (isset(self::$values[$bucket])) {
                return self::$values[$bucket][$suffix] ?? null;
            }
        }

        return Cache::get(self::cacheKey($type, $id, $suffix));
    }

    public static function keyFor(Server $server, string $suffix): string
    {
        return self::cacheKey(
            strtoupper((string) $server->type),
            (int) ($server->parent_id ?: $server->id),
            $suffix,
        );
    }

    /**
     * 与 Server 运行时访问器一致的缓存键：SERVER_{TYPE}_{SUFFIX}_{ID}。
     *
     * 键按「TYPE|ID」记忆化：一次列表要拼上千个键，CacheKey::get 每次都要
     * 逐条正则校验模式，重复拼接是纯浪费。
     */
    private static function cacheKey(string $type, int $id, string $suffix): string
    {
        $bucket = $type . '|' . $id;

        return self::$keyCache[$bucket][$suffix]
            ??= CacheKey::get("SERVER_{$type}_{$suffix}", $id);
    }

    /**
     * 二级索引键：同一「类型 + 节点 id」共享一个桶（虚拟节点按父节点 id 取数）。
     */
    private static function bucketKey(Server $server): string
    {
        return strtoupper((string) $server->type) . '|' . (int) ($server->parent_id ?: $server->id);
    }

    /**
     * 清空本次请求的批量结果。
     */
    public static function flush(): void
    {
        self::$values = [];
        self::$keyCache = [];
        self::$warmed = false;
    }
}
