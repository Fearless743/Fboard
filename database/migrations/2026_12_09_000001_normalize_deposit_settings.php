<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'v2_settings';
    private const NEW_KEY = 'deposit_bonus';
    private const OLD_KEY = 'deposit_bounus';
    private const MIN_KEY = 'deposit_min_amount';
    private const MAX_KEY = 'deposit_max_amount';
    private const MIN_DEFAULT = 100;
    private const MAX_DEFAULT = 999999900;
    private const INT32_MAX = 2147483647;
    // 与 App\Support\Setting::CACHE_KEY 一致（本地常量避免迁移耦合运行时类）
    private const CACHE_KEY = 'admin_settings';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $this->normalizeDepositBonus();
        $this->normalizeDepositAmounts();
        $this->flushSettingCache();
    }

    /**
     * 局限：up 已删除旧键行，并覆盖/钳制了 min/max 的原始非法值，脏数据本身已丢失，无法真正还原。
     * 这里仅回滚「旧键值复制到 deposit_bonus」一种情形：旧键缺失时把现行 deposit_bonus
     * 搬回旧键并删除新键。若 up 时两键本就并存（新键为准删旧键），down 同样会搬回新键值，
     * 不能还原旧键原值，该场景请依赖备份而非 down。min/max 的归一与钳制结果保留不动。
     */
    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $new = DB::table(self::TABLE)->where('name', self::NEW_KEY)->first();
        $oldExists = DB::table(self::TABLE)->where('name', self::OLD_KEY)->exists();

        if ($new !== null && !$oldExists) {
            $now = now()->toDateTimeString();
            DB::table(self::TABLE)->insert([
                'name' => self::OLD_KEY,
                'value' => $new->value,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table(self::TABLE)->where('name', self::NEW_KEY)->delete();
        }

        $this->flushSettingCache();
    }

    private function normalizeDepositBonus(): void
    {
        $new = DB::table(self::TABLE)->where('name', self::NEW_KEY)->first();
        $old = DB::table(self::TABLE)->where('name', self::OLD_KEY)->first();

        if ($old === null) {
            return;
        }

        if ($new !== null && $this->isNonEmptyArrayValue($new->value ?? null)) {
            // 两键并存且新键为非空数组：以新键为准，仅删除旧键
            DB::table(self::TABLE)->where('name', self::OLD_KEY)->delete();
            return;
        }

        if (!$this->isNonEmptyArrayValue($old->value ?? null)) {
            // 新键缺失/为空且旧键也无非空数组：现行口径本就无赠送，不动存量
            return;
        }

        // 新键缺失或为空（空数组/空值/非数组，与现行回退旧键判定一致）：
        // 复制旧键原始值到新键再删旧键，保留现行实际赠送口径
        $now = now()->toDateTimeString();
        if ($new === null) {
            DB::table(self::TABLE)->insert([
                'name' => self::NEW_KEY,
                'value' => $old->value,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            DB::table(self::TABLE)->where('name', self::NEW_KEY)->update([
                'value' => $old->value,
                'updated_at' => $now,
            ]);
        }

        DB::table(self::TABLE)->where('name', self::OLD_KEY)->delete();
    }

    private function normalizeDepositAmounts(): void
    {
        $minRow = DB::table(self::TABLE)->where('name', self::MIN_KEY)->first();
        $maxRow = DB::table(self::TABLE)->where('name', self::MAX_KEY)->first();

        $min = $minRow !== null ? $this->normalizeAmount($minRow->value ?? null, self::MIN_DEFAULT) : null;
        $max = $maxRow !== null ? $this->normalizeAmount($maxRow->value ?? null, self::MAX_DEFAULT) : null;

        if ($min !== null && $max !== null && $max < $min) {
            $max = $min;
        }

        if ($minRow !== null && (string) $min !== (string) ($minRow->value ?? '')) {
            DB::table(self::TABLE)->where('name', self::MIN_KEY)->update([
                'value' => (string) $min,
                'updated_at' => now()->toDateTimeString(),
            ]);
        }

        if ($maxRow !== null && (string) $max !== (string) ($maxRow->value ?? '')) {
            DB::table(self::TABLE)->where('name', self::MAX_KEY)->update([
                'value' => (string) $max,
                'updated_at' => now()->toDateTimeString(),
            ]);
        }
    }

    private function normalizeAmount(mixed $raw, int $default): int
    {
        $decoded = $this->decodeValue($raw);

        if (!is_numeric($decoded)) {
            return $default;
        }

        $value = (float) $decoded;

        if ($value < 1) {
            return $default;
        }

        if ($value > self::INT32_MAX) {
            return self::INT32_MAX;
        }

        return (int) $value;
    }

    private function isNonEmptyArrayValue(mixed $raw): bool
    {
        $decoded = $this->decodeValue($raw);

        return is_array($decoded) && $decoded !== [];
    }

    /**
     * v2_settings.value 编码与 App\Models\Setting::getContentValue 一致：
     * 数组以 JSON 字符串存储，纯数字亦以字符串存储，读取时尝试 json_decode。
     */
    private function decodeValue(mixed $raw): mixed
    {
        if (!is_string($raw)) {
            return $raw;
        }

        $decoded = json_decode($raw, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $raw;
    }

    private function flushSettingCache(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable) {
            // 缓存不可用不阻断迁移本身
        }
    }
};
