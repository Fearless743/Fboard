-- 版本 002：v2_user 增加「是否首次购买」标记列并回填历史数据。
-- 幂等性：本脚本可重复执行（容器启动/迁移中断重跑）。加列走 information_schema
--       COLUMNS 守卫 + PREPARE/EXECUTE，存在即跳过；两处回填 UPDATE 直接对非首购
--       用户写 0，重复执行无副作用。
-- 与 001 checksum 无关：本迁移独立执行，仅依赖 v2_user / v2_order /
--       v2_commission_log 三表（001 建表后即可运行），彼此通过 checksum 校验值
--       不产生耦合。
--
-- 列定义与 PHP 原迁移
-- (Fboard/database/migrations/2026_11_30_000001_add_is_first_purchase_to_v2_user.php)
-- 一一对应：
--   tinyint(1) NOT NULL DEFAULT 1，注释「是否首次购买（返佣判定用，订单删除不影响）」。

-- ① 幂等加列：列已存在时不报错（不使用 MySQL 不支持的 ADD COLUMN IF NOT EXISTS）。
--    PREPARE/EXECUTE 让「生成语句」与「执行语句」分离，可移植写法。
SET @col_exists := (
    SELECT COUNT(1) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME    = 'v2_user'
      AND COLUMN_NAME   = 'is_first_purchase'
);
SET @ddl := IF(
    @col_exists = 0,
    'ALTER TABLE v2_user
        ADD COLUMN is_first_purchase TINYINT(1) NOT NULL DEFAULT 1
            COMMENT '是否首次购买（返佣判定用，订单删除不影响）',
    'SELECT 1'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ② 回填一（与 PHP 第一处 update 逐字对应）：
--    PHP: v2_user JOIN v2_order WHERE type != 5 AND period != 'deposit' → is_first_purchase = 0
--    SQL: UPDATE v2_user ... WHERE EXISTS (SELECT user_id FROM v2_order
--        WHERE type != 5 AND period != 'deposit')
UPDATE v2_user
SET is_first_purchase = 0
WHERE EXISTS (
    SELECT 1
    FROM v2_order
    WHERE v2_order.user_id = v2_user.id
      AND v2_order.type != 5
      AND v2_order.period != 'deposit'
);

-- ③ 回填二（与 PHP 第二处 update 逐字对应）：
--    PHP: v2_user JOIN v2_commission_log → is_first_purchase = 0（订单可删，日志仍在）
--    SQL: UPDATE v2_user ... WHERE EXISTS (SELECT user_id FROM v2_commission_log)
UPDATE v2_user
SET is_first_purchase = 0
WHERE EXISTS (
    SELECT 1
    FROM v2_commission_log
    WHERE v2_commission_log.user_id = v2_user.id
);
