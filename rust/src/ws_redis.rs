use std::sync::Arc;
use std::time::Duration;

use futures_util::StreamExt;
use serde_json::{json, Value};

use crate::state::SharedState;
use crate::util;

const CHANNEL: &str = "fboard:ws";
const CONFIG_CHANNEL: &str = "fboard:config";
const REMOTE_TTL: i64 = 180;

/// Exponential backoff: attempt 0 → 1s, then 2^attempt seconds, capped at 60s.
/// Pure and deterministic (no randomness) so tests can assert exact values.
fn backoff_delay(attempt: u32) -> Duration {
    let secs = (1u64 << attempt.min(10)).min(60);
    Duration::from_secs(secs)
}

/// Optional Redis bridge for multi-instance WebSocket fan-out. When Redis is
/// not configured the panel keeps its in-process registry behaviour.
pub struct RedisBridge {
    client: redis::Client,
    manager: redis::aio::ConnectionManager,
    instance_id: String,
}

impl RedisBridge {
    pub async fn connect(url: &str) -> anyhow::Result<Arc<Self>> {
        let client = redis::Client::open(url)?;
        let manager = client.get_connection_manager().await?;
        Ok(Arc::new(Self {
            client,
            manager,
            instance_id: util::guid(),
        }))
    }

    pub fn instance_id(&self) -> &str {
        &self.instance_id
    }

    /// Acquire a short-lived distributed lock. Returns a token that must be
    /// passed to `unlock`. `None` means another instance owns the lock.
    pub async fn try_lock(&self, key: &str, ttl_seconds: u64) -> Option<String> {
        let token = format!("{}:{}", self.instance_id, util::random_chars(12));
        let mut manager = self.manager.clone();
        let result: redis::RedisResult<Option<String>> = redis::cmd("SET")
            .arg(format!("fboard:lock:{key}"))
            .arg(&token)
            .arg("NX")
            .arg("EX")
            .arg(ttl_seconds.max(1))
            .query_async(&mut manager)
            .await;
        match result {
            Ok(Some(_)) => Some(token),
            Ok(None) => None,
            Err(err) => {
                tracing::warn!(error = %err, "redis lock acquire failed");
                None
            }
        }
    }

    pub async fn unlock(&self, key: &str, token: &str) {
        let mut manager = self.manager.clone();
        let script = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end";
        let result: redis::RedisResult<i64> = redis::cmd("EVAL")
            .arg(script)
            .arg(1)
            .arg(format!("fboard:lock:{key}"))
            .arg(token)
            .query_async(&mut manager)
            .await;
        if let Err(err) = result {
            tracing::warn!(error = %err, "redis lock release failed");
        }
    }

    /// Broadcast a settings/plugin invalidation to every other instance.
    pub fn publish_invalidation(&self, kind: &str) {
        let mut manager = self.manager.clone();
        let instance_id = self.instance_id.clone();
        let kind = kind.to_string();
        tokio::spawn(async move {
            let payload = json!({"kind": kind, "origin": instance_id}).to_string();
            let result: redis::RedisResult<i64> = redis::cmd("PUBLISH")
                .arg(CONFIG_CHANNEL)
                .arg(payload)
                .query_async(&mut manager)
                .await;
            if let Err(err) = result {
                tracing::warn!(error = %err, "redis config publish failed");
            }
        });
    }

    /// Fire-and-forget publish; callers are synchronous WS/registry helpers.
    pub fn publish(&self, payload: Value) {
        let mut manager = self.manager.clone();
        let instance_id = self.instance_id.clone();
        let mut payload = payload;
        if let Some(object) = payload.as_object_mut() {
            object.insert("origin".into(), json!(instance_id));
        }
        tokio::spawn(async move {
            let text = payload.to_string();
            let result: redis::RedisResult<i64> = redis::cmd("PUBLISH")
                .arg(CHANNEL)
                .arg(text)
                .query_async(&mut manager)
                .await;
            if let Err(err) = result {
                tracing::warn!(error = %err, "redis publish failed");
            }
        });
    }

    pub async fn run(self: Arc<Self>, state: SharedState) {
        let mut attempt: u32 = 0;
        loop {
            match self.client.get_async_pubsub().await {
                Ok(mut pubsub) => {
                    if let Err(err) = pubsub.subscribe((CHANNEL, CONFIG_CHANNEL)).await {
                        tracing::warn!(error = %err, "redis subscribe failed");
                        tokio::time::sleep(backoff_delay(attempt)).await;
                        attempt = (attempt + 1).min(10);
                        continue;
                    }
                    attempt = 0;
                    tracing::info!("redis WebSocket bridge subscribed");
                    let mut messages = pubsub.on_message();
                    while let Some(message) = messages.next().await {
                        let payload = message.get_payload::<String>().unwrap_or_default();
                        let Ok(value) = serde_json::from_str::<Value>(&payload) else {
                            continue;
                        };
                        if value.get("origin").and_then(|v| v.as_str())
                            == Some(self.instance_id.as_str())
                        {
                            continue;
                        }
                        handle(&state, value).await;
                    }
                }
                Err(err) => {
                    tracing::warn!(error = %err, "redis pubsub connect failed");
                }
            }
            tokio::time::sleep(backoff_delay(attempt)).await;
            attempt = (attempt + 1).min(10);
        }
    }
}

async fn handle(state: &SharedState, payload: Value) {
    let kind = payload.get("kind").and_then(|v| v.as_str()).unwrap_or("");
    let id = payload.get("id").and_then(|v| v.as_u64()).unwrap_or(0);
    let now = util::now();
    match kind {
        "settings.reloaded" => {
            state.refresh_settings().await;
        }
        "plugins.reloaded" => {
            state.plugin.reload();
        }
        "node_online" => {
            state.ws.remote_nodes.insert(id, now + REMOTE_TTL);
        }
        "node_alive" => {
            state.ws.remote_nodes.insert(id, now + REMOTE_TTL);
        }
        "node_offline" => {
            state.ws.remote_nodes.remove(&id);
            state.ws.remote_devices.remove(&id);
        }
        "machine_alive" => {
            state.ws.remote_machines.insert(id, now + REMOTE_TTL);
            if let Some(nodes) = state.ws.remote_machine_nodes.get(&id).map(|v| v.clone()) {
                for node in nodes {
                    state.ws.remote_nodes.insert(node, now + REMOTE_TTL);
                }
            }
        }
        "machine_online" => {
            state.ws.remote_machines.insert(id, now + REMOTE_TTL);
            if let Some(nodes) = payload.get("node_ids").and_then(|v| v.as_array()) {
                let ids: Vec<u64> = nodes.iter().filter_map(|v| v.as_u64()).collect();
                for node in &ids {
                    state.ws.remote_nodes.insert(*node, now + REMOTE_TTL);
                }
                state.ws.remote_machine_nodes.insert(id, ids);
            }
        }
        "machine_offline" => {
            state.ws.remote_machines.remove(&id);
            if let Some((_, nodes)) = state.ws.remote_machine_nodes.remove(&id) {
                for node in nodes {
                    state.ws.remote_nodes.remove(&node);
                    state.ws.remote_devices.remove(&node);
                }
            }
        }
        "node_event" => {
            state.ws.remote_nodes.insert(id, now + REMOTE_TTL);
            let event = payload.get("event").and_then(|v| v.as_str()).unwrap_or("");
            let data = payload.get("data").cloned().unwrap_or(Value::Null);
            state.ws.deliver_node_local(id, event, data);
        }
        "machine_event" => {
            state.ws.remote_machines.insert(id, now + REMOTE_TTL);
            let event = payload.get("event").and_then(|v| v.as_str()).unwrap_or("");
            let data = payload.get("data").cloned().unwrap_or(Value::Null);
            state.ws.deliver_machine_local(id, event, data);
        }
        "sync_node" => {
            crate::ws::push_node_sync_local(state, id).await;
        }
        "devices" => {
            let devices = payload
                .get("devices")
                .and_then(|v| v.as_object())
                .map(|map| {
                    map.iter()
                        .filter_map(|(user, ips)| {
                            let user = user.parse::<i64>().ok()?;
                            let ips = ips
                                .as_array()?
                                .iter()
                                .filter_map(|v| v.as_str().map(|s| s.to_string()))
                                .collect::<Vec<_>>();
                            Some((user, ips))
                        })
                        .collect()
                })
                .unwrap_or_default();
            state.ws.remote_devices.insert(id, devices);
        }
        "devices_remove" => {
            state.ws.remote_devices.remove(&id);
        }
        "ack" => {
            let op = payload.get("op").and_then(|v| v.as_str()).unwrap_or("");
            let data = payload.get("payload").cloned().unwrap_or(Value::Null);
            state.ws.remote_acks.insert(format!("{id}:{op}"), data);
        }
        _ => {}
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn backoff_delay_attempt_zero_is_one_second() {
        assert_eq!(backoff_delay(0), Duration::from_secs(1));
        assert_eq!(backoff_delay(1), Duration::from_secs(2));
        assert_eq!(backoff_delay(2), Duration::from_secs(4));
        assert_eq!(backoff_delay(3), Duration::from_secs(8));
        assert_eq!(backoff_delay(4), Duration::from_secs(16));
        assert_eq!(backoff_delay(5), Duration::from_secs(32));
    }

    #[test]
    fn backoff_delay_monotonic_non_decreasing_and_capped() {
        let mut prev = backoff_delay(0);
        for attempt in 1..=20 {
            let cur = backoff_delay(attempt);
            assert!(cur >= prev, "attempt {attempt}: {cur:?} < prev {prev:?}");
            assert!(cur <= Duration::from_secs(60));
            prev = cur;
        }
        assert_eq!(backoff_delay(6), Duration::from_secs(60));
        assert_eq!(backoff_delay(10), Duration::from_secs(60));
        assert_eq!(backoff_delay(100), Duration::from_secs(60));
        assert_eq!(backoff_delay(u32::MAX), Duration::from_secs(60));
    }
}
