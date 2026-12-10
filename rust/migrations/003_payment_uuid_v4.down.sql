-- 不缩回 char(32)：已写入的 36 位 UUIDv4 会被截断并破坏回调地址，故回滚为 no-op。
SELECT 1;
