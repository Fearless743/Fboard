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
     * 不可逆（刻意 no-op）：up 已删除旧键行，并覆盖/钳制了 min/max 的原始非法值，脏数据本身已丢失。
     * deposit_bonus 的来源（up 由旧键复制生成 vs up 前本就存在的合法新键存量）在数据中无任何标记，
     * down 无法证明来源；无标记时搬移或删除新键可能销毁合法的既有配置，故不做任何搬移。
     * 需要回滚到迁移前状态时请从备份恢复 v2_settings 相关行，或按备份手工重建旧键。
     */
    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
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

        // 缺失行以运行时默认值替补参与有效 min/max 计算：单行存量同样可能倒挂
        //（仅 max=50 时有效 min=100>50；仅 min=2147483647 时有效 max=999999900<min）
        $min = $minRow !== null ? $this->normalizeAmount($minRow->value ?? null, self::MIN_DEFAULT) : self::MIN_DEFAULT;
        $max = $maxRow !== null ? $this->normalizeAmount($maxRow->value ?? null, self::MAX_DEFAULT) : self::MAX_DEFAULT;

        if ($max < $min) {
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
        } elseif ($maxRow === null && $max !== self::MAX_DEFAULT) {
            // 有效 max 抬升自缺失侧的 min：插入 max 行固化，否则运行时默认 max 仍 < min
            $now = now()->toDateTimeString();
            DB::table(self::TABLE)->insert([
                'name' => self::MAX_KEY,
                'value' => (string) $max,
                'created_at' => $now,
                'updated_at' => $now,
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
