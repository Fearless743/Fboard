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
}
