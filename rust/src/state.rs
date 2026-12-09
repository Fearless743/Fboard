use std::sync::Arc;

use axum::extract::FromRequestParts;
use axum::extract::State;
use axum::http::request::Parts;
use axum::http::StatusCode;
use sqlx::MySqlPool;
use tokio::sync::RwLock;

use crate::cache::MemoryCache;
use crate::config::Config;
use crate::error::ApiError;
use crate::models::UserRow;
use crate::plugin::PluginRegistry;
use crate::settings::Settings;
use crate::util;

pub struct AppState {
    pub db: MySqlPool,
    pub cfg: Config,
    pub settings: RwLock<Settings>,
    pub cache: MemoryCache,
    pub plugin: Arc<PluginRegistry>,
    pub ws: Arc<crate::ws::WsRegistry>,
    pub redis: Option<Arc<crate::ws_redis::RedisBridge>>,
    pub started_at: i64,
}

impl AppState {
    pub async fn settings(&self) -> Settings {
        self.settings.read().await.clone()
    }

    pub async fn refresh_settings(&self) {
        let loaded = Settings::load(&self.db).await;
        *self.settings.write().await = loaded;
    }

    pub fn secure_path(&self) -> String {
        // Avoid awaiting in handlers that only need the path; cached value is
        // refreshed on settings writes.
        let settings = self.settings.try_read();
        match settings {
            Ok(s) => s.secure_path(&self.cfg.app_key),
            Err(_) => "admin".to_string(),
        }
    }

    pub fn subscribe_path(&self) -> String {
        let settings = self.settings.try_read();
        match settings {
            Ok(s) => s.subscribe_path(),
            Err(_) => "s".to_string(),
        }
    }

    /// Run a task on at most one instance when Redis is configured. Without
    /// Redis the task runs locally (single-instance deployment).
    pub async fn run_exclusive<T, F, Fut>(&self, key: &str, ttl_seconds: u64, task: F) -> Option<T>
    where
        F: FnOnce() -> Fut,
        Fut: std::future::Future<Output = T>,
    {
        let Some(redis) = self.redis.as_ref() else {
            return Some(task().await);
        };
        let token = redis.try_lock(key, ttl_seconds).await?;
        let result = task().await;
        redis.unlock(key, &token).await;
        Some(result)
    }

    pub fn publish_invalidation(&self, kind: &str) {
        if let Some(redis) = self.redis.as_ref() {
            redis.publish_invalidation(kind);
        }
    }
}

pub type SharedState = Arc<AppState>;

/// Whether `last_used_at` needs refreshing: never used, or idle for over an hour.
pub fn should_touch_last_used(last_used_at: Option<i64>, now: i64) -> bool {
    match last_used_at {
        None => true,
        Some(last) => now.saturating_sub(last) > 3600,
    }
}

pub async fn load_user_by_token(db: &MySqlPool, raw_token: &str) -> Option<UserRow> {
    let token = util::bearer_token(Some(raw_token)).unwrap_or_else(|| raw_token.to_string());
    let hash = util::sha256_hex(&token);
    let user = sqlx::query_as::<_, UserRow>(
        r#"SELECT u.* FROM personal_access_tokens t
           JOIN v2_user u ON u.id = t.tokenable_id
           WHERE t.token = ?
             AND (t.tokenable_type = 'App\\Models\\User' OR t.tokenable_type LIKE '%User')
             AND (t.expires_at IS NULL OR t.expires_at > NOW())
           LIMIT 1"#,
    )
    .bind(&hash)
    .fetch_optional(db)
    .await
    .ok()
    .flatten()?;

    // last_used_at is informational; failure must not reject a valid session.
    // Throttle writes: only UPDATE when the token was never used or idle > 1h.
    let last_used_at_row: Option<Option<i64>> = sqlx::query_scalar(
        "SELECT CAST(UNIX_TIMESTAMP(last_used_at) AS SIGNED) FROM personal_access_tokens WHERE token = ?",
    )
    .bind(&hash)
    .fetch_optional(db)
    .await
    .ok()
    .flatten();
    if should_touch_last_used(last_used_at_row.unwrap_or(None), util::now()) {
        let _ =
            sqlx::query("UPDATE personal_access_tokens SET last_used_at = NOW() WHERE token = ?")
                .bind(&hash)
                .execute(db)
                .await;
    }
    Some(user)
}

pub struct AuthUser(pub UserRow);

impl FromRequestParts<SharedState> for AuthUser {
    type Rejection = ApiError;

    async fn from_request_parts(
        parts: &mut Parts,
        state: &SharedState,
    ) -> Result<Self, Self::Rejection> {
        let header = parts
            .headers
            .get(axum::http::header::AUTHORIZATION)
            .and_then(|v| v.to_str().ok());
        let token = util::bearer_token(header)
            .or_else(|| query_param(parts.uri.query(), "auth_data"))
            .ok_or_else(|| ApiError::new(StatusCode::FORBIDDEN, "未登录或登陆已过期"))?;

        let user = load_user_by_token(&state.db, &token)
            .await
            .ok_or_else(|| ApiError::new(StatusCode::FORBIDDEN, "未登录或登陆已过期"))?;

        if user.banned != 0 {
            return Err(ApiError::forbidden("Your account has been suspended"));
        }
        Ok(AuthUser(user))
    }
}

pub struct AdminUser(pub UserRow);

impl AdminUser {
    pub fn empty() -> Self {
        AdminUser(UserRow::default())
    }
}

impl FromRequestParts<SharedState> for AdminUser {
    type Rejection = ApiError;

    async fn from_request_parts(
        parts: &mut Parts,
        state: &SharedState,
    ) -> Result<Self, Self::Rejection> {
        let AuthUser(user) = AuthUser::from_request_parts(parts, state).await?;
        if user.is_admin == 0 {
            return Err(ApiError::new(StatusCode::FORBIDDEN, "Unauthorized"));
        }
        Ok(AdminUser(user))
    }
}

pub struct MaybeUser(pub Option<UserRow>);

impl FromRequestParts<SharedState> for MaybeUser {
    type Rejection = std::convert::Infallible;

    async fn from_request_parts(
        parts: &mut Parts,
        state: &SharedState,
    ) -> Result<Self, Self::Rejection> {
        let header = parts
            .headers
            .get(axum::http::header::AUTHORIZATION)
            .and_then(|v| v.to_str().ok());
        let token = util::bearer_token(header).or_else(|| query_param(parts.uri.query(), "token"));
        let user = match token {
            Some(token) => load_user_by_token(&state.db, &token).await,
            None => None,
        };
        Ok(MaybeUser(user))
    }
}

pub fn query_param(query: Option<&str>, key: &str) -> Option<String> {
    let query = query?;
    for pair in query.split('&') {
        let (k, v) = pair.split_once('=').unwrap_or((pair, ""));
        if k == key {
            return Some(
                percent_encoding::percent_decode_str(v)
                    .decode_utf8_lossy()
                    .to_string(),
            );
        }
    }
    None
}

pub async fn require_client_user(
    state: &SharedState,
    token: Option<&str>,
) -> Result<UserRow, ApiError> {
    let token = util::validate_subscription_token(token)
        .ok_or_else(|| ApiError::forbidden("token is error"))?;
    let user = sqlx::query_as::<_, UserRow>("SELECT * FROM v2_user WHERE token = ? LIMIT 1")
        .bind(&token)
        .fetch_optional(&state.db)
        .await?
        .ok_or_else(|| ApiError::forbidden("token is error"))?;
    if user.banned != 0 {
        return Err(ApiError::forbidden("Your account has been suspended"));
    }
    Ok(user)
}

#[cfg(test)]
mod tests {
    use super::should_touch_last_used;

    #[test]
    fn should_touch_last_used_boundaries() {
        let now = 1_700_000_000;
        // Never used.
        assert!(should_touch_last_used(None, now));
        // Just inside the hour: no write.
        assert!(!should_touch_last_used(Some(now - 3599), now));
        // Exactly one hour: still no write (strictly greater than 3600).
        assert!(!should_touch_last_used(Some(now - 3600), now));
        // One second past the hour: write.
        assert!(should_touch_last_used(Some(now - 3601), now));
        // Negative difference (clock skew / last_used_at in the future): no write.
        assert!(!should_touch_last_used(Some(now + 60), now));
    }
}
