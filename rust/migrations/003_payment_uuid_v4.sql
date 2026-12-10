-- 版本 003：v2_payment.uuid 扩宽为 char(36)，容纳标准 UUIDv4（36 位带连字符）。
-- 001_schema 的 checksum 已入账本，不能改动，否则存量库升级会被漂移检测拒绝；
-- 本迁移独立执行，ALTER ... MODIFY 可安全重复执行。
-- 存量 uuid（16/32 位）保持原值，仅新生成与重置的 uuid 写入 UUIDv4。
ALTER TABLE v2_payment MODIFY COLUMN uuid char(36) NOT NULL;
