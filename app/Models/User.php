<?php

namespace App\Models;

use App\Utils\Helper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * App\Models\User
 *
 * @property int $id 用户ID
 * @property string $email 邮箱
 * @property string $password 密码
 * @property string|null $password_algo 加密方式
 * @property string|null $password_salt 加密盐
 * @property string $token 邀请码
 * @property string $uuid
 * @property int|null $invite_user_id 邀请人
 * @property int|null $plan_id 订阅ID
 * @property int|null $group_id 权限组ID
 * @property int|null $transfer_enable 流量(KB)
 * @property int|null $speed_limit 限速Mbps
 * @property int|null $u 上行流量
 * @property int|null $d 下行流量
 * @property int|null $banned 是否封禁
 * @property int|null $remind_expire 到期提醒
 * @property int|null $remind_traffic 流量提醒
 * @property int|null $expired_at 过期时间
 * @property int|null $balance 余额
 * @property int|null $commission_balance 佣金余额
 * @property float $commission_rate 返佣比例
 * @property int|null $commission_type 返佣类型
 * @property int|null $device_limit 设备限制数量
 * @property int|null $discount 折扣
 * @property int|null $last_login_at 最后登录时间
 * @property string|null $last_login_ip 最后登录 IP
 * @property string|null $register_ip 注册 IP
 * @property int|null $parent_id 父账户ID
 * @property int|null $is_admin 是否管理员
 * @property int|null $next_reset_at 下次流量重置时间
 * @property int|null $last_reset_at 上次流量重置时间
 * @property int|null $telegram_id Telegram ID
 * @property int $reset_count 流量重置次数
 * @property int $created_at
 * @property int $updated_at
 * @property bool $commission_auto_check 是否自动计算佣金
 *
 * @property-read User|null $invite_user 邀请人信息
 * @property-read \App\Models\Plan|null $plan 用户订阅计划
 * @property-read ServerGroup|null $group 权限组
 * @property-read \Illuminate\Database\Eloquent\Collection<int, InviteCode> $codes 邀请码列表
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Order> $orders 订单列表
 * @property-read \Illuminate\Database\Eloquent\Collection<int, StatUser> $stat 统计信息
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Ticket> $tickets 工单列表
 * @property-read \Illuminate\Database\Eloquent\Collection<int, TrafficResetLog> $trafficResetLogs 流量重置记录
 * @property-read \Illuminate\Database\Eloquent\Collection<int, UserLoginLog> $loginLogs 登录历史
 * @property-read User|null $parent 父账户
 * @property-read string $subscribe_url 订阅链接（动态生成）
 */
class User extends Authenticatable
{
    use HasApiTokens;
    protected $table = 'v2_user';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'banned' => 'boolean',
        'is_admin' => 'boolean',
        'is_staff' => 'boolean',
        'remind_expire' => 'boolean',
        'remind_traffic' => 'boolean',
        'commission_auto_check' => 'boolean',
        'commission_rate' => 'float',
        'plans' => 'array',
        'last_reset_at' => 'timestamp',
    ];
    protected $hidden = ['password'];

    /**
     * v2_user 已删除的套餐列（套餐数据唯一权威源 = plans JSON）。
     * 对这些属性的写入一律忽略，避免误写不存在的列；读取走上方 accessor 聚合。
     */
    private const DROPPED_PLAN_COLUMNS = [
        'plan_id', 'group_id', 'transfer_enable', 'u', 'd',
        'expired_at', 'next_reset_at', 'speed_limit', 'device_limit',
    ];

    public function setAttribute($key, $value)
    {
        if (in_array($key, self::DROPPED_PLAN_COLUMNS, true)) {
            return $this;
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * 注册/批量生成时暂存的套餐意图（普通 PHP 属性，不持久化）。
     * save 后由 UserService::seedInitialPlanRow() 落到 plans。
     */
    public ?array $draftInitialPlan = null;

    /** 已解码的 plans 缓存（按原始 JSON 字符串失效） */
    private ?array $planEntriesCache = null;
    private ?string $planEntriesRawCache = null;
    /** 聚合结果缓存，避免同一模型多次访问旧字段访问器时重复求和 */
    private array $planAggregateCache = [];

    public const COMMISSION_TYPE_SYSTEM = 0;
    public const COMMISSION_TYPE_PERIOD = 1;
    public const COMMISSION_TYPE_ONETIME = 2;
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => strtolower(trim($value)),
        );
    }

    /**
     * 按邮箱查询（大小写不敏感，兼容所有数据库）
     */
    public function scopeByEmail(Builder $query, string $email): Builder
    {
        return $query->where('email', strtolower(trim($email)));
    }

    // 获取邀请人信息
    public function invite_user(): BelongsTo
    {
        return $this->belongsTo(self::class, 'invite_user_id', 'id');
    }

    /**
     * 获取用户订阅计划
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ServerGroup::class, 'group_id', 'id');
    }

    // ===== 套餐读写兼容层（v2_user 旧 9 列已删，数据唯一来源 = plans）=====

    protected function planId(): Attribute
    {
        return Attribute::get(fn () => $this->getPlanAggregate()['plan_id']);
    }

    protected function groupId(): Attribute
    {
        return Attribute::get(fn () => $this->getPlanAggregate()['group_id']);
    }

    protected function transferEnable(): Attribute
    {
        return Attribute::get(fn () => $this->getPlanAggregate()['quota']);
    }

    protected function u(): Attribute
    {
        return Attribute::get(fn () => $this->getPlanAggregate()['used_u']);
    }

    protected function d(): Attribute
    {
        return Attribute::get(fn () => $this->getPlanAggregate()['used_d']);
    }

    protected function expiredAt(): Attribute
    {
        return Attribute::get(fn () => $this->getPlanAggregate()['expired_at']);
    }

    protected function speedLimit(): Attribute
    {
        return Attribute::get(fn () => $this->getPlanAggregate()['speed_limit']);
    }

    protected function deviceLimit(): Attribute
    {
        return Attribute::get(fn () => $this->getPlanAggregate()['device_limit']);
    }

    protected function nextResetAt(): Attribute
    {
        return Attribute::get(fn () => $this->getPlanAggregate()['next_reset_at']);
    }

    /**
     * 全部套餐记录（值对象数组）。
     * @return array<int, UserPlan>
     */
    public function getPlanEntries(): array
    {
        $rawAttr = $this->attributes['plans'] ?? null;
        $signature = is_string($rawAttr) ? 's:' . $rawAttr : 'a:' . json_encode($rawAttr);
        if ($this->planEntriesRawCache === $signature && $this->planEntriesCache !== null) {
            return $this->planEntriesCache;
        }
        $raw = $rawAttr;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            $raw = [];
        }
        $entries = [];
        foreach ($raw as $item) {
            if (is_array($item) && array_key_exists('plan_id', $item) && $item['plan_id'] !== null) {
                $entries[] = UserPlan::fromArray($item);
            }
        }
        $this->planEntriesRawCache = $signature;
        $this->planEntriesCache = $entries;
        $this->planAggregateCache = [];
        return $entries;
    }

    /**
     * 写入全部套餐记录（不自动 save）。
     * @param array<int, UserPlan|array> $entries
     */
    public function putPlanEntries(array $entries): void
    {
        $normalized = [];
        foreach ($entries as $entry) {
            $item = $entry instanceof UserPlan ? $entry : UserPlan::fromArray($entry);
            if ($item->plan_id >= 0) {
                $normalized[] = $item->toArray();
            }
        }
        $this->attributes['plans'] = json_encode($normalized, JSON_UNESCAPED_UNICODE);
        $this->planEntriesCache = null;
        $this->planEntriesRawCache = null;
        $this->planAggregateCache = [];
    }

    /**
     * 按 plan_id 查找（返回引用方便修改后 putPlanEntries）。
     */
    public function findPlanIndex(int $planId): ?int
    {
        foreach ($this->getPlanEntries() as $i => $entry) {
            if ($entry->plan_id === $planId) {
                return $i;
            }
        }
        return null;
    }

    public function getPlanEntry(int $planId): ?UserPlan
    {
        $idx = $this->findPlanIndex($planId);
        return $idx === null ? null : $this->getPlanEntries()[$idx];
    }

    /** @return array<int, UserPlan> */
    public function getActivePlanEntries(?int $now = null): array
    {
        $now ??= time();
        return array_values(array_filter(
            $this->getPlanEntries(),
            fn (UserPlan $p) => $p->isActive($now)
        ));
    }

    public function hasActiveUserPlan(?int $now = null): bool
    {
        return !empty($this->getActivePlanEntries($now));
    }

    public function hasAnyUserPlan(): bool
    {
        return !empty($this->getPlanEntries());
    }

    /**
     * SQL 粗筛：持有有效套餐的用户（用于统计等聚合查询）。
     */
    public function scopeWherePlanActive(Builder $query, ?int $now = null): Builder
    {
        $now ??= time();
        $table = $query->getModel()->getTable();
        $driver = $query->getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            return $query->whereRaw(
                "EXISTS (SELECT 1 FROM json_each({$table}.plans) jp WHERE json_extract(jp.value, '$.expired_at') IS NULL OR CAST(json_extract(jp.value, '$.expired_at') AS INTEGER) > ?)",
                [$now]
            );
        }
        if ($driver === 'mysql' || $driver === 'mariadb') {
            return $query->whereRaw(
                "EXISTS (SELECT 1 FROM JSON_TABLE({$table}.plans, '$[*]' COLUMNS (expired_at BIGINT PATH '$.expired_at')) jt WHERE jt.expired_at IS NULL OR jt.expired_at > ?)",
                [$now]
            );
        }
        return $query->whereNotNull('plans');
    }

    /**
     * 单用户聚合复用入口（内存求和）。
     * 聚合语义：有效套餐=未到期；配额/用量=有效套餐之和；
     * 到期=任一永久则 null 否则最晚；限速/设备=有效值 max；分组=去重并集。
     */
    public function getPlanAggregate(?int $now = null, bool $withNextReset = true): array
    {
        $now ??= time();
        $entries = $this->getActivePlanEntries($now);
        $cacheKey = $withNextReset ? 'full' : 'fast';
        if (isset($this->planAggregateCache[$cacheKey]) && ($this->planAggregateCache[$cacheKey]['ts'] ?? null) === $now) {
            return $this->planAggregateCache[$cacheKey]['value'];
        }
        $value = self::summarizeInstances($entries, $now, null, $withNextReset);
        $this->planAggregateCache[$cacheKey] = ['ts' => $now, 'value' => $value];
        return $value;
    }

    public static function summarizeInstances(array $entries, int $now, ?array $planMap = null, bool $withNextReset = true): array
    {
        $plans = array_values(array_filter($entries, fn (UserPlan $p) => $p->isActive($now)));
        $groupIds = array_values(array_unique(array_map(fn (UserPlan $p) => (int) $p->group_id, $plans)));
        sort($groupIds);
        $planIds = array_values(array_unique(array_map(fn (UserPlan $p) => (int) $p->plan_id, $plans)));
        $maxExpired = null;
        $hasPermanent = false;
        $maxSpeed = null;
        $maxDevice = null;
        $minNext = null;
        $shouldResetTypes = [];
        foreach ($plans as $p) {
            if ($p->expired_at === null) {
                $hasPermanent = true;
            } elseif ($maxExpired === null || $p->expired_at > $maxExpired) {
                $maxExpired = $p->expired_at;
            }
            if ($p->speed_limit !== null && ($maxSpeed === null || $p->speed_limit > $maxSpeed)) {
                $maxSpeed = $p->speed_limit;
            }
            if ($p->device_limit !== null && ($maxDevice === null || $p->device_limit > $maxDevice)) {
                $maxDevice = $p->device_limit;
            }
        }
        if ($withNextReset && !empty($plans)) {
            if ($planMap === null) {
                $planMap = Plan::query()->whereIn('id', $planIds)->get()->keyBy('id')->all();
            }
            foreach ($plans as $p) {
                $plan = $planMap[$p->plan_id] ?? ($planMap[(string) $p->plan_id] ?? null);
                $next = self::nextResetTimestampForEntry($p, $now, $plan);
                if ($next !== null && ($minNext === null || $next < $minNext)) {
                    $minNext = $next;
                }
            }
        }

        return self::normalizePlanAggregate(
            (int) array_sum(array_map(fn (UserPlan $p) => $p->transfer_enable, $plans)),
            (int) array_sum(array_map(fn (UserPlan $p) => $p->u, $plans)),
            (int) array_sum(array_map(fn (UserPlan $p) => $p->d, $plans)),
            count($plans),
            $hasPermanent,
            $maxExpired,
            $maxSpeed,
            $maxDevice,
            $groupIds,
            $planIds,
            $minNext
        );
    }

    public static function nextResetTimestampForEntry(UserPlan $entry, ?int $afterTs = null, ?Plan $plan = null): ?int
    {
        try {
            $plan ??= Plan::find($entry->plan_id);
            if (!$plan) {
                return null;
            }
            $next = app(\App\Services\TrafficResetService::class)->calculateNextResetTimeForPlan(
                $plan,
                $entry->expired_at,
                $afterTs ?? time()
            );
            return $next?->timestamp;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function normalizePlanAggregate(
        int $quota,
        int $usedU,
        int $usedD,
        int $activeCount,
        bool $hasPermanent,
        ?int $maxExpiredAt,
        ?int $maxSpeedLimit,
        ?int $maxDeviceLimit,
        array $groupIds,
        array $planIds = [],
        ?int $minNextResetAt = null
    ): array {
        $used = $usedU + $usedD;
        $planIds = array_values(array_unique(array_map('intval', $planIds)));
        $groupIds = array_values(array_map('intval', $groupIds));

        return [
            'is_active' => $activeCount > 0,
            'quota' => $quota,
            'used' => $used,
            'used_u' => $usedU,
            'used_d' => $usedD,
            'remaining' => max(0, $quota - $used),
            'expired_at' => $activeCount === 0 ? null : ($hasPermanent ? null : $maxExpiredAt),
            'speed_limit' => $maxSpeedLimit,
            'device_limit' => $maxDeviceLimit,
            'group_ids' => $groupIds,
            'plan_id' => count($planIds) === 1 ? $planIds[0] : null,
            'group_id' => count($groupIds) === 1 ? $groupIds[0] : null,
            'next_reset_at' => $minNextResetAt,
            'active_count' => $activeCount,
        ];
    }

    // 获取用户邀请码列表
    public function codes(): HasMany
    {
        return $this->hasMany(InviteCode::class, 'user_id', 'id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'user_id', 'id');
    }

    public function stat(): HasMany
    {
        return $this->hasMany(StatUser::class, 'user_id', 'id');
    }

    // 关联工单列表
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'user_id', 'id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id', 'id');
    }

    /**
     * 关联流量重置记录
     */
    public function trafficResetLogs(): HasMany
    {
        return $this->hasMany(TrafficResetLog::class, 'user_id', 'id');
    }

    /**
     * 关联登录历史
     */
    public function loginLogs(): HasMany
    {
        return $this->hasMany(UserLoginLog::class, 'user_id', 'id');
    }

    public function isActive(): bool
    {
        if ($this->banned) {
            return false;
        }
        if ($this->hasAnyUserPlan()) {
            return $this->hasActiveUserPlan();
        }
        return false;
    }

    public function isAvailable(): bool
    {
        if ($this->banned) {
            return false;
        }
        $agg = $this->getPlanAggregate(null, false);
        return $agg['is_active'] && $agg['remaining'] > 0;
    }

    /**
     * 多套餐 API 计算字段（legacy 字段名，值为套餐聚合）。
     */
    public function getComputedPlanFields(?int $now = null, ?array $planMap = null): array
    {
        $now ??= time();
        $entries = $this->getPlanEntries();
        $active = array_values(array_filter($entries, fn (UserPlan $p) => $p->isActive($now)));

        if (empty($active)) {
            $latest = self::latestInstance($entries);
            if ($latest === null) {
                return [];
            }
            return [
                'transfer_enable' => $latest->transfer_enable,
                'u' => $latest->u,
                'd' => $latest->d,
                'expired_at' => $latest->expired_at,
                'speed_limit' => $latest->speed_limit,
                'device_limit' => $latest->device_limit,
                'plan_id' => $latest->plan_id,
                'group_id' => $latest->group_id,
                'next_reset_at' => null,
            ];
        }

        $planIds = array_values(array_unique(array_map(fn (UserPlan $p) => $p->plan_id, $active)));
        if ($planMap === null) {
            $planMap = Plan::query()->whereIn('id', $planIds)->get()->keyBy('id')->all();
        }
        $agg = self::summarizeInstances($active, $now, $planMap);
        $planIds = array_values(array_unique(array_map(fn (UserPlan $p) => $p->plan_id, $active)));
        $groupIds = array_values(array_unique(array_map(fn (UserPlan $p) => $p->group_id, $active)));

        return [
            'transfer_enable' => $agg['quota'],
            'u' => $agg['used_u'],
            'd' => $agg['used_d'],
            'expired_at' => $agg['expired_at'],
            'speed_limit' => $agg['speed_limit'],
            'device_limit' => $agg['device_limit'],
            'plan_id' => count($planIds) === 1 ? $planIds[0] : null,
            'group_id' => count($groupIds) === 1 ? $groupIds[0] : null,
            'next_reset_at' => $agg['next_reset_at'],
        ];
    }

    /**
     * 最近一条套餐：到期时间最晚者优先（永久视为最晚），并列取 created_at 更大者。
     * @param array<int, UserPlan> $entries
     */
    public static function latestInstance(array $entries): ?UserPlan
    {
        $latest = null;
        foreach ($entries as $entry) {
            if ($latest === null) {
                $latest = $entry;
                continue;
            }
            $e1 = $entry->expired_at ?? PHP_INT_MAX;
            $e2 = $latest->expired_at ?? PHP_INT_MAX;
            if ($e1 > $e2 || ($e1 === $e2 && ($entry->created_at > $latest->created_at
                || ($entry->created_at === $latest->created_at && $entry->plan_id > $latest->plan_id)))) {
                $latest = $entry;
            }
        }
        return $latest;
    }

    /**
     * 后台编辑目标记录：有效记录优先，否则回退到最近一条。
     * @param array<int, UserPlan> $entries
     */
    public static function latestCycleRowForEdit(array $entries, ?int $now = null): ?UserPlan
    {
        $now ??= time();
        $active = array_values(array_filter($entries, fn (UserPlan $p) => $p->isActive($now)));
        if (!empty($active)) {
            usort($active, fn (UserPlan $a, UserPlan $b) => $b->created_at <=> $a->created_at ?: $b->plan_id <=> $a->plan_id);
            return $active[0];
        }
        return self::latestInstance($entries);
    }

    /**
     * plan_list：全部套餐明细（含已过期），耗尽/过期标记实时计算。
     * @return list<array<string, mixed>>
     */
    public function getPlanList(?int $now = null, ?array $planNames = null): array
    {
        $now ??= time();
        $entries = $this->getPlanEntries();
        $planIds = array_map(fn (UserPlan $p) => $p->plan_id, $entries);
        if ($planNames === null) {
            $planNames = Plan::query()->whereIn('id', $planIds)->pluck('name', 'id')->all();
        }
        $list = [];
        foreach ($entries as $entry) {
            $used = $entry->u + $entry->d;
            $quota = $entry->transfer_enable;
            $list[] = [
                'plan_id' => $entry->plan_id,
                'name' => $planNames[$entry->plan_id] ?? '已删除套餐',
                'group_id' => $entry->group_id,
                'transfer_enable' => $quota,
                'u' => $entry->u,
                'd' => $entry->d,
                'remaining' => max(0, $quota - $used),
                'expired_at' => $entry->expired_at,
                'last_reset_at' => $entry->last_reset_at,
                'speed_limit' => $entry->speed_limit,
                'device_limit' => $entry->device_limit,
                'sort_order' => $entry->sort_order,
                'exhausted' => $used >= $quota,
                'is_active' => $entry->isActive($now),
            ];
        }
        return $list;
    }

    /**
     * 检查是否需要重置流量（兼容旧调用，实际按套餐动态判断）。
     */
    public function shouldResetTraffic(): bool
    {
        if (!$this->isActive()) {
            return false;
        }
        $now = time();
        $active = $this->getActivePlanEntries($now);
        $planMap = Plan::query()->whereIn('id', array_map(fn (UserPlan $e) => $e->plan_id, $active))->get()->keyBy('id')->all();
        foreach ($active as $entry) {
            $plan = $planMap[$entry->plan_id] ?? null;
            if (app(\App\Services\TrafficResetService::class)->shouldResetInstance($entry, $now, $plan)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 获取总使用流量
     */
    public function getTotalUsedTraffic(): int
    {
        return ($this->u ?? 0) + ($this->d ?? 0);
    }

    /**
     * 获取剩余流量
     */
    public function getRemainingTraffic(): int
    {
        $used = $this->getTotalUsedTraffic();
        $total = $this->transfer_enable ?? 0;
        return max(0, $total - $used);
    }

    /**
     * 获取流量使用百分比
     */
    public function getTrafficUsagePercentage(): float
    {
        $total = $this->transfer_enable ?? 0;
        if ($total <= 0) {
            return 0;
        }
        
        $used = $this->getTotalUsedTraffic();
        return min(100, ($used / $total) * 100);
    }
}
