use std::sync::atomic::{AtomicI64, Ordering};
use std::sync::Arc;

use dashmap::mapref::entry::Entry;
use dashmap::DashMap;

use crate::util::now;

/// 容量上限：达到上限后拒绝插入新 key（已存在 key 的更新允许），不淘汰未过期条目。
pub const MAX_ENTRIES: usize = 100_000;

const WARN_INTERVAL_SECS: i64 = 60;

/// Small in-process cache used for email codes / login throttling. Redis can be
/// added later without changing handlers; keys follow the legacy `CacheKey` names.
#[derive(Clone)]
pub struct MemoryCache {
    inner: Arc<DashMap<String, (String, i64)>>,
    max_entries: usize,
    last_warn_at: Arc<AtomicI64>,
}

impl Default for MemoryCache {
    fn default() -> Self {
        Self::with_max_entries(MAX_ENTRIES)
    }
}

fn expires_at(ttl_seconds: i64) -> i64 {
    if ttl_seconds > 0 {
        now() + ttl_seconds
    } else {
        0
    }
}

impl MemoryCache {
    // 内部构造器：Default 用 MAX_ENTRIES，测试用小上限验证容量拒绝逻辑。
    fn with_max_entries(max_entries: usize) -> Self {
        Self {
            inner: Arc::new(DashMap::new()),
            max_entries,
            last_warn_at: Arc::new(AtomicI64::new(0)),
        }
    }

    fn warn_capacity_full(&self) {
        let now = now();
        let last = self.last_warn_at.load(Ordering::Relaxed);
        if now.saturating_sub(last) < WARN_INTERVAL_SECS {
            return;
        }
        // CAS 抢占本轮警告权，保证每分钟最多一条。
        if self
            .last_warn_at
            .compare_exchange(last, now, Ordering::AcqRel, Ordering::Relaxed)
            .is_ok()
        {
            tracing::warn!(
                max_entries = self.max_entries,
                "MemoryCache 已达容量上限，拒绝插入新条目"
            );
        }
    }

    /// 新 key 插入前的容量把关：已存在 key 放行（更新不增条数）；
    /// 未满放行；满则先清理过期、仍满拒绝（不淘汰未过期条目）。
    /// 并发下检查与插入间存在 TOCTOU，边界处可能多出少量条目，属可接受近似。
    fn can_insert_new_key(&self, key: &str) -> bool {
        if self.inner.contains_key(key) || self.inner.len() < self.max_entries {
            return true;
        }
        self.purge_expired();
        if self.inner.contains_key(key) || self.inner.len() < self.max_entries {
            return true;
        }
        self.warn_capacity_full();
        false
    }

    pub fn get(&self, key: &str) -> Option<String> {
        let entry = self.inner.get(key)?;
        if entry.1 != 0 && entry.1 < now() {
            drop(entry);
            self.inner.remove(key);
            return None;
        }
        Some(entry.0.clone())
    }

    pub fn put(&self, key: impl Into<String>, value: impl Into<String>, ttl_seconds: i64) {
        let key = key.into();
        if !self.can_insert_new_key(&key) {
            return;
        }
        let expires = expires_at(ttl_seconds);
        self.inner.insert(key, (value.into(), expires));
    }

    pub fn forget(&self, key: &str) {
        self.inner.remove(key);
    }

    pub fn increment(&self, key: &str, ttl_seconds: i64) -> i64 {
        let expires = expires_at(ttl_seconds);
        if !self.can_insert_new_key(key) {
            // 容量已满且为新 key：不落库，与 put 拒绝语义一致。
            return 1;
        }
        // DashMap entry 持有分片锁，读-改-写在同一锁内完成，无 get-then-put 竞态。
        match self.inner.entry(key.to_owned()) {
            Entry::Occupied(mut entry) => {
                let (value, exp) = entry.get_mut();
                if *exp != 0 && *exp < now() {
                    // 已过期等同新计数（与旧 get+put 语义一致）。
                    *value = "1".to_owned();
                    *exp = expires;
                    return 1;
                }
                let current = value.parse::<i64>().unwrap_or(0).saturating_add(1);
                *value = current.to_string();
                *exp = expires;
                current
            }
            Entry::Vacant(entry) => {
                entry.insert(("1".to_owned(), expires));
                1
            }
        }
    }

    #[allow(dead_code)] // 公开 API 保留，当前二进制内无调用方（仅测试用）。
    pub fn remember(&self, key: &str, value: impl Into<String>, ttl_seconds: i64) -> String {
        let value = value.into();
        self.put(key, value.clone(), ttl_seconds);
        value
    }

    pub fn purge_expired(&self) {
        let now = now();
        self.inner.retain(|_, (_, exp)| *exp == 0 || *exp >= now);
    }
}

/// Redis-backed cache sharing the async contract of [`SharedCache`].
/// Errors are fail-open: logged and treated as a miss/no-op.
#[derive(Clone)]
pub struct RedisCache {
    manager: redis::aio::ConnectionManager,
}

#[derive(Clone)]
pub enum SharedCache {
    Memory(MemoryCache),
    Redis(Box<RedisCache>), // Box 消 clippy large_enum_variant（RedisCache 320B >> Memory 24B）
}

impl SharedCache {
    pub fn memory() -> Self {
        Self::Memory(MemoryCache::default())
    }

    pub async fn from_redis_url(url: &str) -> anyhow::Result<Self> {
        let client = redis::Client::open(url)?;
        // 初始建连限时 10s：redis-rs ConnectionManager 默认重试退避总时长达数分钟，
        // 不可达 Redis 会让启动挂死（require 路径迟迟到不了 bail），故在此单点限时
        // 映射为 Err。不要改 Manager 重连配置（低重试次数会影响已建连后的自动重连语义）。
        let manager = tokio::time::timeout(
            std::time::Duration::from_secs(10),
            client.get_connection_manager(),
        )
        .await
        .map_err(|_| anyhow::anyhow!("redis initial connection timed out after 10s"))??;
        Ok(Self::Redis(Box::new(RedisCache { manager })))
    }

    pub async fn get(&self, key: &str) -> Option<String> {
        match self {
            Self::Memory(cache) => cache.get(key),
            Self::Redis(cache) => {
                let mut conn = cache.manager.clone();
                let result: redis::RedisResult<Option<String>> =
                    redis::cmd("GET").arg(key).query_async(&mut conn).await;
                match result {
                    Ok(value) => value,
                    Err(err) => {
                        tracing::warn!(error = %err, key, "redis cache get failed");
                        None
                    }
                }
            }
        }
    }

    pub async fn put(&self, key: &str, value: &str, ttl_seconds: i64) {
        match self {
            Self::Memory(cache) => cache.put(key, value, ttl_seconds),
            Self::Redis(cache) => {
                let mut conn = cache.manager.clone();
                let mut cmd = redis::cmd("SET");
                cmd.arg(key).arg(value);
                if ttl_seconds > 0 {
                    cmd.arg("EX").arg(ttl_seconds);
                }
                let result: redis::RedisResult<()> = cmd.query_async(&mut conn).await;
                if let Err(err) = result {
                    tracing::warn!(error = %err, key, "redis cache put failed");
                }
            }
        }
    }

    pub async fn forget(&self, key: &str) {
        match self {
            Self::Memory(cache) => cache.forget(key),
            Self::Redis(cache) => {
                let mut conn = cache.manager.clone();
                let result: redis::RedisResult<i64> =
                    redis::cmd("DEL").arg(key).query_async(&mut conn).await;
                if let Err(err) = result {
                    tracing::warn!(error = %err, key, "redis cache forget failed");
                }
            }
        }
    }

    pub async fn increment(&self, key: &str, ttl_seconds: i64) -> i64 {
        match self {
            Self::Memory(cache) => cache.increment(key, ttl_seconds),
            Self::Redis(cache) => {
                // Atomic sliding-window increment aligned with MemoryCache:
                // every increment refreshes the expiry (EXPIRE when ttl>0,
                // PERSIST when ttl<=0 clears any existing TTL). A non-numeric
                // existing value is treated as 0 (Memory: parse unwrap_or(0)+1),
                // i.e. overwritten with 1, instead of erroring like bare INCR.
                const SCRIPT: &str = "local ok, v = pcall(redis.call, 'INCR', KEYS[1])\nlocal n\nif ok then n = v else redis.call('SET', KEYS[1], '1') n = 1 end\nif tonumber(ARGV[1]) > 0 then redis.call('EXPIRE', KEYS[1], ARGV[1]) else redis.call('PERSIST', KEYS[1]) end\nreturn n";
                let mut conn = cache.manager.clone();
                let result: redis::RedisResult<i64> = redis::cmd("EVAL")
                    .arg(SCRIPT)
                    .arg(1)
                    .arg(key)
                    .arg(ttl_seconds)
                    .query_async(&mut conn)
                    .await;
                match result {
                    Ok(value) => value,
                    Err(err) => {
                        tracing::warn!(error = %err, key, "redis cache increment failed");
                        0
                    }
                }
            }
        }
    }

    pub fn purge_expired(&self) {
        match self {
            Self::Memory(cache) => cache.purge_expired(),
            Self::Redis(_) => {}
        }
    }
}

pub mod keys {
    pub fn password_error(email: &str) -> String {
        format!("PASSWORD_ERROR_LIMIT_{email}")
    }
    pub fn password_error_ip(ip: &str) -> String {
        format!("PASSWORD_ERROR_LIMIT_IP_{ip}")
    }
    pub fn email_verify_code(email: &str) -> String {
        format!("EMAIL_VERIFY_CODE_{email}")
    }
    pub fn forget_request_limit(email: &str) -> String {
        format!("FORGET_REQUEST_LIMIT_{email}")
    }
    pub fn register_ip_rate(ip: &str) -> String {
        format!("REGISTER_IP_RATE_LIMIT_{ip}")
    }
    pub fn server_online_user(node_type: &str, node_id: u64) -> String {
        format!("SERVER_{}_ONLINE_USER_{node_id}", node_type.to_uppercase())
    }
    pub fn server_last_push(node_type: &str, node_id: u64) -> String {
        format!("SERVER_{}_LAST_PUSH_AT_{node_id}", node_type.to_uppercase())
    }
    pub fn server_load_status(node_type: &str, node_id: u64) -> String {
        format!("SERVER_{}_LOAD_STATUS_{node_id}", node_type.to_uppercase())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::thread;

    #[test]
    fn increment_concurrent_is_exact() {
        let cache = Arc::new(MemoryCache::default());
        let mut handles = Vec::new();
        for _ in 0..8 {
            let cache = Arc::clone(&cache);
            handles.push(thread::spawn(move || {
                for _ in 0..1000 {
                    cache.increment("counter", 60);
                }
            }));
        }
        for handle in handles {
            handle.join().unwrap();
        }
        assert_eq!(cache.get("counter").as_deref(), Some("8000"));
    }

    #[test]
    fn increment_of_expired_entry_restarts_at_one() {
        let cache = MemoryCache::default();
        cache
            .inner
            .insert("k".to_owned(), ("999".to_owned(), now() - 1));
        assert_eq!(cache.increment("k", 60), 1);
        assert_eq!(cache.get("k").as_deref(), Some("1"));
    }

    #[test]
    fn capacity_rejects_new_key_but_allows_updates() {
        // 小上限经内部构造器 with_max_entries 构造（见其注释）。
        let cache = MemoryCache::with_max_entries(2);
        cache.put("a", "1", 0);
        cache.put("b", "2", 0);

        cache.put("c", "3", 0);
        assert_eq!(cache.get("c"), None);
        assert_eq!(cache.inner.len(), 2);

        // 已存在 key 的更新/remember 允许。
        cache.put("a", "updated", 0);
        assert_eq!(cache.get("a").as_deref(), Some("updated"));
        assert_eq!(cache.remember("b", "22", 0), "22");
        assert_eq!(cache.get("b").as_deref(), Some("22"));

        // remember 新 key 同样被拒（返回值不变，但不落库）。
        assert_eq!(cache.remember("d", "4", 0), "4");
        assert_eq!(cache.get("d"), None);
        assert_eq!(cache.inner.len(), 2);
    }

    #[test]
    fn increment_respects_capacity() {
        assert_eq!(MAX_ENTRIES, 100_000);
        let cache = MemoryCache::with_max_entries(1);
        assert_eq!(cache.increment("x", 60), 1);
        assert_eq!(cache.increment("x", 60), 2);
        // 满时新 key increment 不落库，既有 key 仍可递增。
        assert_eq!(cache.increment("y", 60), 1);
        assert_eq!(cache.get("y"), None);
        assert_eq!(cache.inner.len(), 1);
        assert_eq!(cache.increment("x", 60), 3);
    }

    #[test]
    fn purge_expired_keeps_live_entries_and_frees_capacity() {
        let cache = MemoryCache::with_max_entries(3);
        cache.put("live", "v", 3600);
        cache
            .inner
            .insert("forever".to_owned(), ("v".to_owned(), 0));
        cache
            .inner
            .insert("expired".to_owned(), ("v".to_owned(), now() - 1));

        cache.purge_expired();
        assert_eq!(cache.get("expired"), None);
        assert_eq!(cache.get("live").as_deref(), Some("v"));
        assert_eq!(cache.get("forever").as_deref(), Some("v"));
        assert_eq!(cache.inner.len(), 2);

        // 满时先 purge 过期条目腾位，不误杀未过期条目。
        let cache = MemoryCache::with_max_entries(2);
        cache.put("live", "v", 3600);
        cache
            .inner
            .insert("expired".to_owned(), ("v".to_owned(), now() - 1));
        cache.put("new", "v", 3600);
        assert_eq!(cache.get("new").as_deref(), Some("v"));
        assert_eq!(cache.get("live").as_deref(), Some("v"));
    }

    #[tokio::test]
    async fn shared_memory_async_get_put_forget_increment() {
        let cache = SharedCache::memory();
        assert_eq!(cache.get("k").await, None);
        cache.put("k", "v", 3600).await;
        assert_eq!(cache.get("k").await.as_deref(), Some("v"));
        cache.put("k", "v2", 3600).await;
        assert_eq!(cache.get("k").await.as_deref(), Some("v2"));
        cache.forget("k").await;
        assert_eq!(cache.get("k").await, None);

        assert_eq!(cache.increment("counter", 60).await, 1);
        assert_eq!(cache.increment("counter", 60).await, 2);
        assert_eq!(cache.get("counter").await.as_deref(), Some("2"));

        // TTL<=0 means never expires (aligned with MemoryCache).
        cache.put("forever", "v", 0).await;
        assert_eq!(cache.get("forever").await.as_deref(), Some("v"));
    }

    #[tokio::test]
    async fn shared_memory_async_expired_entry_restarts_increment() {
        let cache = SharedCache::memory();
        if let SharedCache::Memory(inner) = &cache {
            inner
                .inner
                .insert("expired".to_owned(), ("999".to_owned(), now() - 1));
            inner
                .inner
                .insert("gone".to_owned(), ("v".to_owned(), now() - 1));
        }
        assert_eq!(cache.get("gone").await, None);
        assert_eq!(cache.increment("expired", 60).await, 1);
        assert_eq!(cache.get("expired").await.as_deref(), Some("1"));
        cache.purge_expired();
    }

    #[tokio::test]
    async fn shared_redis_async_get_put_forget_increment() {
        let Ok(url) = std::env::var("FBOARD_TEST_REDIS_URL") else {
            return;
        };
        let cache = SharedCache::from_redis_url(&url).await.unwrap();
        let suffix = format!(
            "{}:{}",
            std::process::id(),
            std::time::SystemTime::now()
                .duration_since(std::time::UNIX_EPOCH)
                .unwrap()
                .as_nanos()
        );
        let key = format!("fboard:test:shared-cache:{suffix}");
        let counter = format!("{key}:counter");
        cache.forget(&key).await;
        cache.forget(&counter).await;

        assert_eq!(cache.get(&key).await, None);
        cache.put(&key, "v", 60).await;
        assert_eq!(cache.get(&key).await.as_deref(), Some("v"));
        assert_eq!(cache.increment(&counter, 60).await, 1);
        assert_eq!(cache.increment(&counter, 60).await, 2);
        assert_eq!(cache.get(&counter).await.as_deref(), Some("2"));
        cache.forget(&key).await;
        cache.forget(&counter).await;
        assert_eq!(cache.get(&key).await, None);
        cache.purge_expired();
    }

    #[tokio::test]
    async fn shared_memory_increment_sliding_ttl_and_edges() {
        let cache = SharedCache::memory();
        let SharedCache::Memory(inner) = &cache else {
            unreachable!()
        };
        // 存活 key 每次 increment 刷新过期（滑动窗口，与 Redis Lua 对齐）。
        inner
            .inner
            .insert("counter".to_owned(), ("41".to_owned(), now() + 10));
        assert_eq!(cache.increment("counter", 3600).await, 42);
        let exp = inner.inner.get("counter").unwrap().1;
        assert!(exp >= now() + 3599, "sliding ttl not refreshed: exp={exp}");
        // ttl<=0 清除既有过期（永久），与原 exp=0 语义对齐。
        assert_eq!(cache.increment("counter", 0).await, 43);
        assert_eq!(inner.inner.get("counter").unwrap().1, 0);
        // 非数字既有值按 0+1=1 覆盖。
        cache.put("bad", "not-a-number", 3600).await;
        assert_eq!(cache.increment("bad", 60).await, 1);
        assert_eq!(cache.get("bad").await.as_deref(), Some("1"));
    }

    #[tokio::test]
    async fn shared_cache_fail_open_on_unreachable_redis() {
        use tokio::io::{AsyncBufReadExt, AsyncReadExt, AsyncWriteExt, BufReader};
        // fail-open 操作路径真跑：起一个只回 -ERR 的假 Redis（CLIENT SETINFO 回 +OK
        // 放行建连，其余命令报错），验证 get→None、increment→0、put/forget 吞错不 panic。
        // （ConnectionManager 无懒构造 API、不可达 URL 只会卡在初始连接重试里，
        // 必须先建连成功才能拿到实例走操作路径，故用假 Redis 注入命令错误。）
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        let server = tokio::spawn(async move {
            let (socket, _) = listener.accept().await.unwrap();
            let (read_half, mut write_half) = tokio::io::split(socket);
            let mut reader = BufReader::new(read_half);
            let mut line = String::new();
            loop {
                line.clear();
                if reader.read_line(&mut line).await.unwrap_or(0) == 0 {
                    break;
                }
                let Ok(n_args) = line.trim_start_matches('*').trim().parse::<usize>() else {
                    break;
                };
                let mut first = String::new();
                let mut ok = true;
                for i in 0..n_args {
                    let mut header = String::new();
                    if reader.read_line(&mut header).await.unwrap_or(0) == 0 {
                        ok = false;
                        break;
                    }
                    let Ok(len) = header.trim_start_matches('$').trim().parse::<usize>() else {
                        ok = false;
                        break;
                    };
                    let mut buf = vec![0u8; len + 2];
                    if reader.read_exact(&mut buf).await.is_err() {
                        ok = false;
                        break;
                    }
                    if i == 0 {
                        first = String::from_utf8_lossy(&buf[..len]).into_owned();
                    }
                }
                if !ok {
                    break;
                }
                let reply: &[u8] = if first.eq_ignore_ascii_case("CLIENT") {
                    b"+OK\r\n"
                } else {
                    b"-ERR fake redis failure\r\n"
                };
                if write_half.write_all(reply).await.is_err() {
                    break;
                }
            }
        });
        let url = format!("redis://{addr}/");
        let cache = SharedCache::from_redis_url(&url).await.unwrap();
        let timed = tokio::time::timeout(std::time::Duration::from_secs(20), async {
            assert_eq!(cache.get("k").await, None);
            cache.put("k", "v", 60).await;
            cache.forget("k").await;
            assert_eq!(cache.increment("counter", 60).await, 0);
        })
        .await;
        server.abort();
        assert!(timed.is_ok(), "fail-open ops hung on failing redis");
    }

    #[tokio::test]
    async fn shared_redis_matches_memory_sequence_and_ttl() {
        let Ok(url) = std::env::var("FBOARD_TEST_REDIS_URL") else {
            return;
        };
        let redis = SharedCache::from_redis_url(&url).await.unwrap();
        let memory = SharedCache::memory();
        let suffix = format!(
            "{}:{}",
            std::process::id(),
            std::time::SystemTime::now()
                .duration_since(std::time::UNIX_EPOCH)
                .unwrap()
                .as_nanos()
        );
        let key = format!("fboard:test:shared-eq:{suffix}");
        redis.forget(&key).await;
        async fn pttl(cache: &SharedCache, key: &str) -> i64 {
            let SharedCache::Redis(rc) = cache else {
                unreachable!()
            };
            let mut conn = rc.manager.clone();
            redis::cmd("PTTL")
                .arg(key)
                .query_async(&mut conn)
                .await
                .unwrap()
        }
        // 同一序列双后端等价；可区分序列锁定滑动刷新：先短 TTL 建计数，
        // 再以长 TTL increment，断言 PTTL 被刷新到长 TTL（固定窗口回归在此必挂）。
        assert_eq!(redis.increment(&key, 5).await, 1);
        assert_eq!(memory.increment(&key, 5).await, 1);
        let short_pttl = pttl(&redis, &key).await;
        assert!(
            short_pttl > 0 && short_pttl <= 5_000,
            "short PTTL expected, got {short_pttl}"
        );
        assert_eq!(redis.increment(&key, 3600).await, 2);
        assert_eq!(memory.increment(&key, 3600).await, 2);
        let long_pttl = pttl(&redis, &key).await;
        assert!(
            long_pttl > 3_500_000,
            "PTTL must refresh to 3600s, got {long_pttl}"
        );
        assert_eq!(redis.increment(&key, 3600).await, 3);
        assert_eq!(memory.increment(&key, 3600).await, 3);
        assert!(pttl(&redis, &key).await > 3_500_000);
        assert_eq!(redis.get(&key).await, memory.get(&key).await);
        // ttl<=0：PERSIST 清除既有 TTL（PTTL==-1），值继续递增。
        assert_eq!(redis.increment(&key, 0).await, 4);
        assert_eq!(memory.increment(&key, 0).await, 4);
        assert_eq!(pttl(&redis, &key).await, -1);
        // 非数字既有值按 0+1=1 覆盖（与 Memory 对齐），并设过期。
        redis.put(&key, "not-a-number", 3600).await;
        assert_eq!(redis.increment(&key, 60).await, 1);
        assert!(pttl(&redis, &key).await > 0);
        redis.forget(&key).await;
        memory.forget(&key).await;
    }

    #[tokio::test]
    async fn from_redis_url_unreachable_refused_returns_err_within_limit() {
        // 连接拒绝地址须在初始建连限时（10s）内返回 Err，不得卡在默认重试退避里数分钟。
        let start = std::time::Instant::now();
        let result = SharedCache::from_redis_url("redis://127.0.0.1:1/").await;
        let elapsed = start.elapsed();
        assert!(result.is_err(), "unreachable redis must fail construction");
        assert!(
            elapsed < std::time::Duration::from_secs(20),
            "construction must return within limit, took {elapsed:?}"
        );
    }
}
