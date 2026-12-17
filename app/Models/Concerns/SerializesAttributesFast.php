<?php

namespace App\Models\Concerns;

use DateTimeInterface;

/**
 * 模型数组/JSON 序列化的热路径优化。
 *
 * 背景：Laravel 的 `attributesToArray()` 对每个日期列做两次日期处理——
 * 先在 `addDateAttributesToArray()` 里 `asDateTime()` + `serializeDate()`
 * 生成 ISO 字符串，随后 `addCastAttributesToArray()` 又按 cast 覆盖一次。
 * 对项目普遍使用的 `'created_at' => 'timestamp'`（输出 Unix 整数）来说，
 * 前一次序列化结果会被完整丢弃，却仍要付出 Carbon 创建 + 格式化的开销。
 *
 * 本 trait 做三件事，输出与原生实现逐字节一致：
 *  1. `addDateAttributesToArray()`：跳过已配置 cast 的日期列（交给 cast 阶段）；
 *  2. `castAttribute()`：`timestamp` cast 且入参为数值时直接返回 int
 *     （等价于 `asDateTime($v)->getTimestamp()`）；
 *  3. `serializeDate()`：用 gmdate 直接产出与 `Carbon::toJSON()` 相同的
 *     UTC ISO8601 字符串（含微秒），避免构造 Carbon 对象。
 *
 * 另附 `getCasts()` 的按类缓存：Laravel 的 cast 流程里 `hasCast()`、
 * `getCastType()`、`isEncryptedCastable()` 等每个属性会重复调用多次，
 * 逐次 `array_merge` 的开销可观。casts 只在 `mergeCasts()` 或构造时
 * （`casts()` 方法）变化，前者按实例失效、后者对所有实例一致。
 */
trait SerializesAttributesFast
{
    /** @var array<class-string, array<string, mixed>> 按类的 casts 缓存 */
    private static array $castsCache = [];

    /** @var array<string, mixed>|null 本实例 mergeCasts 后的覆盖值 */
    private ?array $instanceCastsOverride = null;

    public function getCasts(): array
    {
        if ($this->instanceCastsOverride !== null) {
            return $this->instanceCastsOverride;
        }

        return self::$castsCache[static::class] ??= parent::getCasts();
    }

    public function mergeCasts($casts)
    {
        parent::mergeCasts($casts);

        // 本实例的 casts 已偏离类默认值：单独记录，并让类缓存下次重新构建
        $this->instanceCastsOverride = parent::getCasts();
        unset(self::$castsCache[static::class]);

        return $this;
    }

    /**
     * 与父类输出一致：已配置 cast 的日期列留给 addCastAttributesToArray 处理，
     * 省掉一次必然被覆盖的 Carbon 创建与序列化。
     */
    protected function addDateAttributesToArray(array $attributes)
    {
        $casts = $this->getCasts();

        foreach ($this->getDates() as $key) {
            if (is_null($key) || ! isset($attributes[$key]) || array_key_exists($key, $casts)) {
                continue;
            }

            $attributes[$key] = $this->serializeDate(
                $this->asDateTime($attributes[$key])
            );
        }

        return $attributes;
    }

    /**
     * 标量 / 数组类 cast 直接算值，跳过父类对每个属性都要跑一遍的
     * 「日期 cast → 自定义日期 cast → cast 类 → 可序列化 cast 类 → 枚举 → Arrayable」
     * 判定链。其余 cast（date / datetime / 自定义 cast 类 / 枚举）原样交给父类，
     * 只把待处理键传过去，避免父类重复处理已算好的键。
     */
    protected function addCastAttributesToArray(array $attributes, array $mutatedAttributes)
    {
        $slow = [];

        foreach ($this->getCasts() as $key => $value) {
            if (! array_key_exists($key, $attributes) || in_array($key, $mutatedAttributes)) {
                continue;
            }

            $raw = $attributes[$key];

            switch ($value) {
                case 'int':
                case 'integer':
                    $attributes[$key] = $raw === null ? null : (int) $raw;
                    break;
                case 'bool':
                case 'boolean':
                    $attributes[$key] = $raw === null ? null : (bool) $raw;
                    break;
                case 'string':
                    $attributes[$key] = $raw === null ? null : (string) $raw;
                    break;
                case 'float':
                case 'real':
                case 'double':
                    $attributes[$key] = $raw === null ? null : $this->fromFloat($raw);
                    break;
                case 'array':
                case 'json':
                case 'json:unicode':
                    $attributes[$key] = $raw === null ? null : $this->fromJson($raw);
                    break;
                case 'object':
                    $attributes[$key] = $raw === null ? null : $this->fromJson($raw, true);
                    break;
                case 'timestamp':
                    $attributes[$key] = $this->castAttribute($key, $raw);
                    break;
                default:
                    $slow[$key] = $raw;
            }
        }

        if ($slow !== []) {
            foreach (parent::addCastAttributesToArray($slow, $mutatedAttributes) as $key => $value) {
                $attributes[$key] = $value;
            }
        }

        return $attributes;
    }

    /**
     * `timestamp` cast 的数值入参无需构造 Carbon：asDateTime(int)->getTimestamp() 恒等于该整数。
     *
     * 数据库常见的是 `Y-m-d H:i:s` 字符串（`$dateFormat = 'U'` 的模型才会是纯数字），
     * 严格匹配该格式时同样可以跳过 Carbon：`asDateTime()` 走
     * `Date::createFromFormat($this->getDateFormat(), $v)`，在默认时区下与
     * `strtotime()` 结果一致。
     */
    protected function castAttribute($key, $value)
    {
        if ($value !== null && ($this->getCasts()[$key] ?? null) === 'timestamp') {
            if (is_numeric($value)) {
                return (int) $value;
            }

            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
                $timestamp = strtotime($value);
                if ($timestamp !== false) {
                    return $timestamp;
                }
            }
        }

        return parent::castAttribute($key, $value);
    }

    /**
     * 与 `Carbon::toJSON()` 等价的 UTC ISO8601（含微秒）输出，省去 Carbon 实例化。
     *
     * 年份落在 Carbon 支持的 4 位区间之外时回退父类，保持极端值输出一致。
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        $year = (int) $date->format('Y');
        if ($year < 1000 || $year > 9999) {
            return parent::serializeDate($date);
        }

        return gmdate('Y-m-d\TH:i:s', $date->getTimestamp()) . '.' . $date->format('u') . 'Z';
    }
}
