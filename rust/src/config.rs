use std::env;
use std::fmt;
use std::path::{Path, PathBuf};

use anyhow::{Context, Result};

/// Runtime configuration. All values can be provided through the environment
/// (`.env` is loaded when present, but real environment variables win).
#[derive(Clone)]
pub struct Config {
    pub listen: String,
    /// Deployment environment (`FBOARD_ENV`, default `development`).
    pub env: String,
    pub database_url: String,
    pub app_url: String,
    pub app_key: String,
    /// Optional Redis URL for multi-instance WebSocket fan-out.
    pub redis_url: Option<String>,
    /// Lua plugin directories (`plugins`).
    pub plugin_dirs: Vec<PathBuf>,
    /// Directory containing the built admin SPA (`/assets/admin`).
    pub admin_dist: PathBuf,
    pub upload_dir: PathBuf,
    pub log_level: String,
    /// Run migrations automatically on startup (`FBOARD_AUTO_MIGRATE=1`).
    pub auto_migrate: bool,
    /// Fail startup when Redis is unavailable (`FBOARD_REQUIRE_REDIS=1`).
    pub require_redis: bool,
    /// Allowed CORS origins (`FBOARD_CORS_ORIGINS`, comma-separated).
    pub cors_origins: Vec<String>,
    /// Bearer token guarding the metrics endpoint (`FBOARD_METRICS_TOKEN`).
    pub metrics_token: Option<String>,
    /// MySQL pool maximum connections (`FBOARD_DB_MAX_CONNECTIONS`, default 20, clamped to 1..=200).
    pub db_max_connections: u32,
    /// MySQL pool minimum connections (`FBOARD_DB_MIN_CONNECTIONS`, default 0, clamped to `<= db_max_connections`).
    pub db_min_connections: u32,
    /// MySQL pool acquire timeout in seconds (`FBOARD_DB_ACQUIRE_TIMEOUT_SECS`, default 10, clamped to 1..=120).
    pub db_acquire_timeout_secs: u64,
    /// Maximum request body size in bytes (`FBOARD_BODY_LIMIT_BYTES`, default 2097152, minimum 1024).
    pub body_limit_bytes: usize,
    /// PHP interpreter binary for the worker pool (`FBOARD_PHP_WORKER_BIN`, default `php`).
    pub php_worker_bin: String,
    /// Laravel application root for the PHP worker (`FBOARD_PHP_WORKER_APP`); `None` when unset.
    pub php_worker_app: Option<PathBuf>,
    /// PHP worker process count (`FBOARD_PHP_WORKER_COUNT`, default 2, clamped to 0..=16).
    /// Parse failure falls back to the default, matching the existing numeric
    /// style (`env_parse_or` silently uses the default; no warn/error).
    pub php_worker_count: usize,
    /// PHP worker invocation timeout in milliseconds (`FBOARD_PHP_WORKER_TIMEOUT_MS`, default 5000, clamped to 100..=60000).
    /// Parse failure falls back to the default, matching `env_parse_or` above.
    pub php_worker_timeout_ms: u64,
    /// PHP plugin directories (`FBOARD_PHP_PLUGIN_DIRS`, comma-separated).
    /// When unset: `[php_worker_app/plugins]` if an app is configured, else empty.
    pub php_plugin_dirs: Vec<PathBuf>,
}

impl fmt::Debug for Config {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Config")
            .field("listen", &self.listen)
            .field("env", &self.env)
            .field("database_url", &redact_url_password(&self.database_url))
            .field("app_url", &self.app_url)
            .field(
                "app_key",
                &if self.app_key.is_empty() {
                    "<empty>"
                } else {
                    "***"
                },
            )
            .field(
                "redis_url",
                &self.redis_url.as_deref().map(redact_url_password),
            )
            .field("plugin_dirs", &self.plugin_dirs)
            .field("admin_dist", &self.admin_dist)
            .field("upload_dir", &self.upload_dir)
            .field("log_level", &self.log_level)
            .field("auto_migrate", &self.auto_migrate)
            .field("require_redis", &self.require_redis)
            .field("cors_origins", &self.cors_origins)
            .field("metrics_token", &self.metrics_token.as_ref().map(|_| "***"))
            .field("db_max_connections", &self.db_max_connections)
            .field("db_min_connections", &self.db_min_connections)
            .field("db_acquire_timeout_secs", &self.db_acquire_timeout_secs)
            .field("body_limit_bytes", &self.body_limit_bytes)
            .field("php_worker_bin", &self.php_worker_bin)
            .field("php_worker_app", &self.php_worker_app)
            .field("php_worker_count", &self.php_worker_count)
            .field("php_worker_timeout_ms", &self.php_worker_timeout_ms)
            .field("php_plugin_dirs", &self.php_plugin_dirs)
            .finish()
    }
}

/// Replace the password segment of a URL (`scheme://user:password@host/...`)
/// with `***`. URLs without a password are returned unchanged; unrecognised
/// shapes are hidden entirely so a secret can never leak through `Debug`.
fn redact_url_password(url: &str) -> String {
    let Some(scheme_end) = url.find("://") else {
        return "***".to_string();
    };
    let authority_start = scheme_end + 3;
    let authority_end = url[authority_start..]
        .find('/')
        .map(|idx| authority_start + idx)
        .unwrap_or(url.len());
    let authority = &url[authority_start..authority_end];
    let Some(at) = authority.rfind('@') else {
        return url.to_string();
    };
    let Some(colon) = authority[..at].find(':') else {
        return url.to_string();
    };
    let password_start = authority_start + colon + 1;
    let password_end = authority_start + at;
    format!("{}***{}", &url[..password_start], &url[password_end..])
}

fn env_or(key: &str, default: &str) -> String {
    env::var(key).unwrap_or_else(|_| default.to_string())
}

fn env_parse_or<T>(key: &str, default: T) -> T
where
    T: std::str::FromStr,
{
    env::var(key)
        .ok()
        .and_then(|value| value.trim().parse::<T>().ok())
        .unwrap_or(default)
}

fn parse_flag(value: &str) -> bool {
    let value = value.trim();
    value == "1" || value.eq_ignore_ascii_case("true")
}

fn parse_cors_origins(raw: &str) -> Vec<String> {
    raw.split(',')
        .map(str::trim)
        .filter(|origin| !origin.is_empty())
        .map(str::to_string)
        .collect()
}

fn clamp_db_max_connections(value: u32) -> u32 {
    value.clamp(1, 200)
}

fn clamp_db_min_connections(value: u32, max: u32) -> u32 {
    value.min(max)
}

fn clamp_db_acquire_timeout_secs(value: u64) -> u64 {
    value.clamp(1, 120)
}

fn clamp_body_limit_bytes(value: usize) -> usize {
    value.max(1024)
}

/// Parse an optional `usize` env value: unset/blank/illegal falls back to
/// `default` (same silent-fallback style as `env_parse_or`, no warn/error),
/// otherwise the value is clamped to `min..=max`.
fn parse_usize_clamped(raw: Option<&str>, default: usize, min: usize, max: usize) -> usize {
    raw.map(str::trim)
        .filter(|value| !value.is_empty())
        .and_then(|value| value.parse::<usize>().ok())
        .map(|value| value.clamp(min, max))
        .unwrap_or_else(|| default.clamp(min, max))
}

/// Parse an optional `u64` env value: unset/blank/illegal falls back to
/// `default` (same silent-fallback style as `env_parse_or`, no warn/error),
/// otherwise the value is clamped to `min..=max`.
fn parse_u64_clamped(raw: Option<&str>, default: u64, min: u64, max: u64) -> u64 {
    raw.map(str::trim)
        .filter(|value| !value.is_empty())
        .and_then(|value| value.parse::<u64>().ok())
        .map(|value| value.clamp(min, max))
        .unwrap_or_else(|| default.clamp(min, max))
}

/// Resolve PHP plugin directories. A set value (even empty) is parsed as a
/// comma-separated list with trimming and empty items dropped; only an
/// unset value falls back to `[app/plugins]` when an app root is known.
fn parse_php_plugin_dirs(raw: Option<&str>, app: Option<&Path>) -> Vec<PathBuf> {
    if let Some(raw) = raw {
        raw.split(',')
            .map(str::trim)
            .filter(|dir| !dir.is_empty())
            .map(PathBuf::from)
            .collect()
    } else {
        app.map(|app| vec![app.join("plugins")]).unwrap_or_default()
    }
}

/// Choose a secret value: a non-empty direct value wins, otherwise the
/// file-derived value (or empty when neither is present).
fn pick_secret(direct: Option<String>, from_file: Option<String>) -> String {
    match direct {
        Some(value) if !value.is_empty() => value,
        _ => from_file.unwrap_or_default(),
    }
}

/// Read a secret from `path`, stripping only trailing CR/LF characters.
/// The error names the env var that pointed at the file.
fn read_secret_file(var_name: &str, path: &str) -> Result<String> {
    let content = std::fs::read_to_string(path)
        .with_context(|| format!("failed to read secret file {path:?} specified by {var_name}"))?;
    Ok(content.trim_end_matches(['\r', '\n']).to_string())
}

/// Resolve a secret from its direct env value, falling back to the file
/// named by `file_var` only when the direct value is unset or empty.
/// A configured-but-unreadable file is a startup error, never a silent
/// fallback to an empty secret.
fn resolve_secret(direct: Option<String>, file_var: &str) -> Result<String> {
    if direct.as_deref().is_some_and(|value| !value.is_empty()) {
        return Ok(pick_secret(direct, None));
    }
    let from_file = env::var(file_var)
        .ok()
        .filter(|value| !value.is_empty())
        .map(|path| read_secret_file(file_var, &path))
        .transpose()?;
    Ok(pick_secret(direct, from_file))
}

/// Legal `FBOARD_DB_SSL_MODE` values (sqlx MySQL `ssl-mode` parameter).
const DB_SSL_MODES: [&str; 5] = ["disable", "prefer", "require", "verify-ca", "verify-full"];

/// Validate/normalize `FBOARD_DB_SSL_MODE`. Unset/empty defaults to
/// `disable` (unchanged legacy behaviour); any other value outside the
/// legal set is a startup error. Matching is case-insensitive after trim.
fn validate_db_ssl_mode(raw: Option<&str>) -> Result<String> {
    let original = raw.unwrap_or("").trim();
    let normalized = original.to_ascii_lowercase();
    if normalized.is_empty() {
        return Ok("disable".to_string());
    }
    if DB_SSL_MODES.contains(&normalized.as_str()) {
        Ok(normalized)
    } else {
        anyhow::bail!(
            "invalid FBOARD_DB_SSL_MODE `{original}`: expected one of {}",
            DB_SSL_MODES.join(", ")
        )
    }
}

/// Append `ssl-mode` to a MySQL URL unless it is `disable` (or empty),
/// which keeps the legacy URL byte-identical. Uses `&` when the URL
/// already carries a query string.
///
/// The accepted `FBOARD_DB_SSL_MODE` spellings are MySQL's, but sqlx 0.8's
/// `MySqlSslMode::from_str` only accepts its own dialect, so map here:
/// prefer->preferred, require->required, verify-ca->verify_ca,
/// verify-full->verify_identity. Anything else (disable/empty, or a value
/// `validate_db_ssl_mode` would have rejected) leaves the URL untouched.
fn append_db_ssl_mode_param(url: &str, ssl_mode: &str) -> String {
    let sqlx_mode = match ssl_mode.trim().to_ascii_lowercase().as_str() {
        "prefer" => "preferred",
        "require" => "required",
        "verify-ca" => "verify_ca",
        "verify-full" => "verify_identity",
        _ => return url.to_string(),
    };
    let separator = if url.contains('?') { "&" } else { "?" };
    format!("{url}{separator}ssl-mode={sqlx_mode}")
}

/// Build the self-constructed MySQL URL from parts, splicing in
/// `ssl-mode` for any non-`disable` mode. A caller-supplied
/// `FBOARD_DATABASE_URL` does not go through here and stays untouched.
fn build_database_url(
    user: &str,
    password: &str,
    host: &str,
    port: &str,
    database: &str,
    ssl_mode: &str,
) -> String {
    let base = format!(
        "mysql://{}:{}@{host}:{port}/{database}",
        urlencoding::encode(user),
        urlencoding::encode(password)
    );
    append_db_ssl_mode_param(&base, ssl_mode)
}

fn redis_url_from_parts_tls(
    host: &str,
    port: &str,
    db: &str,
    password: &str,
    use_tls: bool,
) -> String {
    let scheme = if use_tls { "rediss" } else { "redis" };
    if password.is_empty() {
        format!("{scheme}://{host}:{port}/{db}")
    } else {
        format!(
            "{scheme}://:{}@{host}:{port}/{db}",
            urlencoding::encode(password)
        )
    }
}

/// Rewrite `redis://` to `rediss://` when TLS is requested. Already-TLS
/// and non-Redis URLs pass through unchanged, so this is idempotent.
fn apply_redis_tls(url: &str, use_tls: bool) -> String {
    if !use_tls {
        return url.to_string();
    }
    match url.strip_prefix("redis://") {
        Some(rest) => format!("rediss://{rest}"),
        None => url.to_string(),
    }
}

/// Production-only strong validation. Pure function of its arguments so it
/// can be unit-tested without touching process environment state.
fn validate_production(
    env_name: &str,
    db_password: &str,
    app_key: &str,
    app_url: &str,
) -> Result<()> {
    if !env_name.eq_ignore_ascii_case("production") {
        return Ok(());
    }
    if db_password.is_empty() || db_password == "change-me" {
        anyhow::bail!(
            "FBOARD_ENV=production requires a non-empty DB_PASSWORD different from `change-me`"
        );
    }
    if app_key.len() < 16 {
        anyhow::bail!("FBOARD_ENV=production requires APP_KEY of at least 16 characters");
    }
    if !app_url.starts_with("https://") {
        anyhow::bail!("FBOARD_ENV=production requires APP_URL starting with https://");
    }
    Ok(())
}

impl Config {
    pub fn from_env() -> Result<Self> {
        // Load .env if it exists; ignore failures (production uses real env).
        let _ = dotenvy::dotenv();

        let env_name = {
            let raw = env_or("FBOARD_ENV", "development").trim().to_lowercase();
            if raw.is_empty() {
                "development".to_string()
            } else {
                raw
            }
        };

        let connection = env_or("DB_CONNECTION", "mysql");
        if connection != "mysql" && connection != "mariadb" {
            anyhow::bail!(
                "Fboard Rust core requires DB_CONNECTION=mysql/mariadb (got `{connection}`). \
                 Set DB_CONNECTION=mysql and DB_* variables, or run `fboard migrate` against MySQL."
            );
        }

        let host = env_or("DB_HOST", "127.0.0.1");
        let port = env_or("DB_PORT", "3306");
        let database = env::var("DB_DATABASE").context("DB_DATABASE is required")?;
        let user = env_or("DB_USERNAME", "root");
        let password = resolve_secret(env::var("DB_PASSWORD").ok(), "DB_PASSWORD_FILE")?;
        let db_ssl_mode_raw = env::var("FBOARD_DB_SSL_MODE").ok();
        let db_ssl_mode = validate_db_ssl_mode(db_ssl_mode_raw.as_deref())?;

        let database_url = env::var("FBOARD_DATABASE_URL").unwrap_or_else(|_| {
            build_database_url(&user, &password, &host, &port, &database, &db_ssl_mode)
        });

        let listen = env_or(
            "FBOARD_LISTEN",
            &format!("0.0.0.0:{}", env_or("PORT", "7001")),
        );
        let app_url = env_or("APP_URL", "http://127.0.0.1:7001");
        let app_key = resolve_secret(env::var("APP_KEY").ok(), "APP_KEY_FILE")?;

        validate_production(&env_name, &password, &app_key, &app_url)?;

        let mut plugin_dirs = Vec::new();
        for dir in env_or("FBOARD_PLUGIN_DIRS", "plugins").split(',') {
            let dir = dir.trim();
            if !dir.is_empty() {
                plugin_dirs.push(PathBuf::from(dir));
            }
        }

        let redis_password =
            resolve_secret(env::var("REDIS_PASSWORD").ok(), "REDIS_PASSWORD_FILE")?;
        let redis_tls = env::var("REDIS_TLS")
            .map(|value| parse_flag(&value))
            .unwrap_or(false);
        let redis_url = env::var("REDIS_URL")
            .ok()
            .filter(|value| !value.trim().is_empty())
            .map(|value| apply_redis_tls(&value, redis_tls))
            .or_else(|| {
                let host = env::var("REDIS_HOST")
                    .ok()
                    .filter(|value| !value.trim().is_empty())?;
                let port = env_or("REDIS_PORT", "6379");
                let db = env_or("REDIS_DB", "0");
                Some(redis_url_from_parts_tls(
                    &host,
                    &port,
                    &db,
                    &redis_password,
                    redis_tls,
                ))
            });

        let admin_dist = PathBuf::from(env_or("FBOARD_ADMIN_DIST", "public/assets/admin"));
        let upload_dir = PathBuf::from(env_or("FBOARD_UPLOAD_DIR", "storage/app"));
        let log_level = env_or("FBOARD_LOG", "info");

        let auto_migrate = env::var("FBOARD_AUTO_MIGRATE")
            .map(|value| parse_flag(&value))
            .unwrap_or(false);
        let require_redis = env::var("FBOARD_REQUIRE_REDIS")
            .map(|value| parse_flag(&value))
            .unwrap_or(false);
        let cors_origins = env::var("FBOARD_CORS_ORIGINS")
            .map(|value| parse_cors_origins(&value))
            .unwrap_or_default();
        let metrics_direct = env::var("FBOARD_METRICS_TOKEN")
            .ok()
            .map(|value| value.trim().to_string());
        let metrics_raw = resolve_secret(metrics_direct, "FBOARD_METRICS_TOKEN_FILE")?;
        let metrics_token = if metrics_raw.is_empty() {
            None
        } else {
            Some(metrics_raw)
        };

        let db_max_connections =
            clamp_db_max_connections(env_parse_or("FBOARD_DB_MAX_CONNECTIONS", 20));
        let db_min_connections = clamp_db_min_connections(
            env_parse_or("FBOARD_DB_MIN_CONNECTIONS", 0),
            db_max_connections,
        );
        let db_acquire_timeout_secs =
            clamp_db_acquire_timeout_secs(env_parse_or("FBOARD_DB_ACQUIRE_TIMEOUT_SECS", 10));
        let body_limit_bytes =
            clamp_body_limit_bytes(env_parse_or("FBOARD_BODY_LIMIT_BYTES", 2_097_152));

        let php_worker_bin = env::var("FBOARD_PHP_WORKER_BIN")
            .ok()
            .map(|value| value.trim().to_string())
            .filter(|value| !value.is_empty())
            .unwrap_or_else(|| "php".to_string());
        let php_worker_app = env::var("FBOARD_PHP_WORKER_APP")
            .ok()
            .map(|value| value.trim().to_string())
            .filter(|value| !value.is_empty())
            .map(PathBuf::from);
        let php_worker_count = parse_usize_clamped(
            env::var("FBOARD_PHP_WORKER_COUNT").ok().as_deref(),
            2,
            0,
            16,
        );
        let php_worker_timeout_ms = parse_u64_clamped(
            env::var("FBOARD_PHP_WORKER_TIMEOUT_MS").ok().as_deref(),
            5000,
            100,
            60000,
        );
        let php_plugin_dirs_raw = env::var("FBOARD_PHP_PLUGIN_DIRS").ok();
        let php_plugin_dirs =
            parse_php_plugin_dirs(php_plugin_dirs_raw.as_deref(), php_worker_app.as_deref());

        Ok(Self {
            listen,
            env: env_name,
            database_url,
            app_url,
            app_key,
            redis_url,
            plugin_dirs,
            admin_dist,
            upload_dir,
            log_level,
            auto_migrate,
            require_redis,
            cors_origins,
            metrics_token,
            db_max_connections,
            db_min_connections,
            db_acquire_timeout_secs,
            body_limit_bytes,
            php_worker_bin,
            php_worker_app,
            php_worker_count,
            php_worker_timeout_ms,
            php_plugin_dirs,
        })
    }

    /// Path to the Laravel `artisan` entrypoint under `php_worker_app`.
    pub fn php_worker_artisan(&self) -> Option<PathBuf> {
        self.php_worker_app.as_ref().map(|app| app.join("artisan"))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const VALID_PROD_APP_KEY: &str = "0123456789abcdef";
    const VALID_PROD_APP_URL: &str = "https://example.com";

    fn sample_config() -> Config {
        Config {
            listen: "127.0.0.1:7001".to_string(),
            env: "development".to_string(),
            database_url: "mysql://root:s3cret-db-pw@127.0.0.1:3306/fboard".to_string(),
            app_url: "http://127.0.0.1:7001".to_string(),
            app_key: "super-secret-app-key".to_string(),
            redis_url: Some("redis://:s3cret-redis-pw@127.0.0.1:6379/0".to_string()),
            plugin_dirs: Vec::new(),
            admin_dist: PathBuf::from("public/assets/admin"),
            upload_dir: PathBuf::from("storage/app"),
            log_level: "info".to_string(),
            auto_migrate: false,
            require_redis: false,
            cors_origins: Vec::new(),
            metrics_token: Some("metrics-secret".to_string()),
            db_max_connections: 20,
            db_min_connections: 0,
            db_acquire_timeout_secs: 10,
            body_limit_bytes: 2_097_152,
            php_worker_bin: "php".to_string(),
            php_worker_app: Some(PathBuf::from("/srv/fboard")),
            php_worker_count: 2,
            php_worker_timeout_ms: 5000,
            php_plugin_dirs: vec![PathBuf::from("/srv/fboard/plugins")],
        }
    }

    #[test]
    fn production_rejects_missing_db_password() {
        assert!(
            validate_production("production", "", VALID_PROD_APP_KEY, VALID_PROD_APP_URL).is_err()
        );
    }

    #[test]
    fn production_rejects_change_me_db_password() {
        assert!(validate_production(
            "production",
            "change-me",
            VALID_PROD_APP_KEY,
            VALID_PROD_APP_URL
        )
        .is_err());
    }

    #[test]
    fn production_rejects_short_app_key() {
        assert!(
            validate_production("production", "real-password", "short", VALID_PROD_APP_URL)
                .is_err()
        );
        assert!(
            validate_production("production", "real-password", "", VALID_PROD_APP_URL).is_err()
        );
    }

    #[test]
    fn production_rejects_non_https_app_url() {
        assert!(validate_production(
            "production",
            "real-password",
            VALID_PROD_APP_KEY,
            "http://example.com"
        )
        .is_err());
    }

    #[test]
    fn production_accepts_valid_values() {
        assert!(validate_production(
            "production",
            "real-password",
            VALID_PROD_APP_KEY,
            VALID_PROD_APP_URL
        )
        .is_ok());
    }

    #[test]
    fn development_skips_production_validation() {
        assert!(validate_production("development", "", "", "http://127.0.0.1:7001").is_ok());
        assert!(validate_production("Development", "", "", "").is_ok());
    }

    #[test]
    fn db_max_connections_is_clamped_to_1_to_200() {
        assert_eq!(clamp_db_max_connections(0), 1);
        assert_eq!(clamp_db_max_connections(1), 1);
        assert_eq!(clamp_db_max_connections(20), 20);
        assert_eq!(clamp_db_max_connections(200), 200);
        assert_eq!(clamp_db_max_connections(999), 200);
    }

    #[test]
    fn db_min_connections_is_clamped_to_max() {
        assert_eq!(clamp_db_min_connections(0, 20), 0);
        assert_eq!(clamp_db_min_connections(5, 20), 5);
        assert_eq!(clamp_db_min_connections(50, 20), 20);
    }

    #[test]
    fn db_acquire_timeout_is_clamped_to_1_to_120() {
        assert_eq!(clamp_db_acquire_timeout_secs(0), 1);
        assert_eq!(clamp_db_acquire_timeout_secs(10), 10);
        assert_eq!(clamp_db_acquire_timeout_secs(120), 120);
        assert_eq!(clamp_db_acquire_timeout_secs(999), 120);
    }

    #[test]
    fn body_limit_has_lower_bound_1024() {
        assert_eq!(clamp_body_limit_bytes(0), 1024);
        assert_eq!(clamp_body_limit_bytes(512), 1024);
        assert_eq!(clamp_body_limit_bytes(1024), 1024);
        assert_eq!(clamp_body_limit_bytes(2_097_152), 2_097_152);
    }

    #[test]
    fn php_worker_count_defaults_clamps_and_falls_back() {
        let cases: &[(Option<&str>, usize)] = &[
            (None, 2),
            (Some(""), 2),
            (Some("  "), 2),
            (Some("0"), 0),
            (Some("2"), 2),
            (Some(" 3 "), 3),
            (Some("16"), 16),
            (Some("17"), 16),
            (Some("999"), 16),
            (Some("abc"), 2),
            (Some("-1"), 2),
            (Some("2.5"), 2),
        ];
        for &(raw, expected) in cases {
            assert_eq!(parse_usize_clamped(raw, 2, 0, 16), expected, "raw={raw:?}");
        }
    }

    #[test]
    fn php_worker_timeout_defaults_clamps_and_falls_back() {
        let cases: &[(Option<&str>, u64)] = &[
            (None, 5000),
            (Some(""), 5000),
            (Some("  "), 5000),
            (Some("0"), 100),
            (Some("99"), 100),
            (Some("100"), 100),
            (Some("5000"), 5000),
            (Some(" 60000 "), 60000),
            (Some("60001"), 60000),
            (Some("999999"), 60000),
            (Some("abc"), 5000),
            (Some("-1"), 5000),
        ];
        for &(raw, expected) in cases {
            assert_eq!(
                parse_u64_clamped(raw, 5000, 100, 60000),
                expected,
                "raw={raw:?}"
            );
        }
    }

    #[test]
    fn php_plugin_dirs_defaults_to_app_plugins_only_when_unset() {
        let app = Path::new("/srv/fboard");
        assert_eq!(
            parse_php_plugin_dirs(None, Some(app)),
            vec![PathBuf::from("/srv/fboard/plugins")]
        );
        assert!(parse_php_plugin_dirs(None, None).is_empty());
        // A set value wins over the default, even when it parses to empty.
        assert_eq!(
            parse_php_plugin_dirs(Some("/a,/b"), Some(app)),
            vec![PathBuf::from("/a"), PathBuf::from("/b")]
        );
        assert!(parse_php_plugin_dirs(Some(""), Some(app)).is_empty());
        assert!(parse_php_plugin_dirs(Some("  "), Some(app)).is_empty());
    }

    #[test]
    fn php_plugin_dirs_trims_and_drops_empty_items() {
        assert_eq!(
            parse_php_plugin_dirs(Some(" /a , ,/b ,"), None),
            vec![PathBuf::from("/a"), PathBuf::from("/b")]
        );
        assert!(parse_php_plugin_dirs(Some(", , ,"), None).is_empty());
    }

    #[test]
    fn php_worker_artisan_derives_from_app_root() {
        assert_eq!(
            sample_config().php_worker_artisan(),
            Some(PathBuf::from("/srv/fboard/artisan"))
        );
        let mut config = sample_config();
        config.php_worker_app = None;
        assert_eq!(config.php_worker_artisan(), None);
    }

    #[test]
    fn cors_origins_parsing_trims_and_drops_empties() {
        assert!(parse_cors_origins("").is_empty());
        assert_eq!(
            parse_cors_origins(" https://a.example , https://b.example ,"),
            vec![
                "https://a.example".to_string(),
                "https://b.example".to_string()
            ]
        );
    }

    #[test]
    fn flag_parsing_accepts_1_and_true() {
        assert!(parse_flag("1"));
        assert!(parse_flag("true"));
        assert!(!parse_flag("0"));
        assert!(!parse_flag(""));
        assert!(!parse_flag("yes-please"));
    }

    #[test]
    fn redis_url_encodes_password() {
        let url = redis_url_from_parts_tls("127.0.0.1", "6379", "0", "p@ss:w/rd?x", false);
        assert_eq!(url, "redis://:p%40ss%3Aw%2Frd%3Fx@127.0.0.1:6379/0");
        assert!(!url.contains("p@ss"));
        assert_eq!(
            redis_url_from_parts_tls("127.0.0.1", "6379", "0", "", false),
            "redis://127.0.0.1:6379/0"
        );
    }

    #[test]
    fn debug_redacts_secrets() {
        let rendered = format!("{:?}", sample_config());
        assert!(!rendered.contains("s3cret-db-pw"), "{rendered}");
        assert!(!rendered.contains("super-secret-app-key"), "{rendered}");
        assert!(!rendered.contains("s3cret-redis-pw"), "{rendered}");
        assert!(!rendered.contains("metrics-secret"), "{rendered}");
        assert!(rendered.contains("mysql://root:***@127.0.0.1:3306/fboard"));
        assert!(rendered.contains("redis://:***@127.0.0.1:6379/0"));
    }

    #[test]
    fn redact_url_without_password_is_unchanged() {
        assert_eq!(
            redact_url_password("redis://127.0.0.1:6379/0"),
            "redis://127.0.0.1:6379/0"
        );
        assert_eq!(
            redact_url_password("mysql://root@127.0.0.1:3306/fboard"),
            "mysql://root@127.0.0.1:3306/fboard"
        );
    }

    fn temp_secret_path(tag: &str) -> PathBuf {
        let nanos = std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)
            .map(|duration| duration.as_nanos())
            .unwrap_or(0);
        std::env::temp_dir().join(format!(
            "fboard-config-test-{}-{tag}-{nanos}.secret",
            std::process::id()
        ))
    }

    #[test]
    fn pick_secret_prefers_direct_over_file() {
        assert_eq!(
            pick_secret(Some("direct".to_string()), Some("from-file".to_string())),
            "direct"
        );
    }

    #[test]
    fn pick_secret_uses_file_when_direct_missing() {
        assert_eq!(
            pick_secret(None, Some("from-file".to_string())),
            "from-file"
        );
    }

    #[test]
    fn pick_secret_uses_file_when_direct_empty() {
        assert_eq!(
            pick_secret(Some(String::new()), Some("from-file".to_string())),
            "from-file"
        );
    }

    #[test]
    fn pick_secret_empty_when_both_missing() {
        assert_eq!(pick_secret(None, None), "");
        assert_eq!(pick_secret(Some(String::new()), None), "");
    }

    #[test]
    fn read_secret_file_strips_only_trailing_crlf() {
        let cases: &[(&str, &str)] = &[
            ("a\nb \r\n", "a\nb "),
            ("only-lf\n", "only-lf"),
            ("no-newline", "no-newline"),
            ("\r\n", ""),
        ];
        for (index, (content, expected)) in cases.iter().enumerate() {
            let path = temp_secret_path(&format!("crlf-{index}"));
            std::fs::write(&path, content).expect("write temp secret file");
            let path_str = path.to_str().expect("temp path is utf-8");
            let secret = read_secret_file("DB_PASSWORD_FILE", path_str);
            let _ = std::fs::remove_file(&path);
            assert_eq!(secret.expect("read temp secret file"), *expected);
        }
    }

    #[test]
    fn read_secret_file_missing_reports_var_name() {
        let path = temp_secret_path("missing");
        let _ = std::fs::remove_file(&path);
        let path_str = path.to_str().expect("temp path is utf-8");
        let err =
            read_secret_file("APP_KEY_FILE", path_str).expect_err("missing secret file must fail");
        assert!(format!("{err:?}").contains("APP_KEY_FILE"), "{err:?}");
    }

    #[test]
    fn db_ssl_mode_accepts_legal_set_and_defaults_to_disable() {
        for mode in DB_SSL_MODES {
            assert_eq!(
                validate_db_ssl_mode(Some(mode)).expect("legal ssl-mode"),
                mode
            );
        }
        assert_eq!(validate_db_ssl_mode(None).expect("unset"), "disable");
        assert_eq!(validate_db_ssl_mode(Some("")).expect("empty"), "disable");
        assert_eq!(validate_db_ssl_mode(Some("  ")).expect("blank"), "disable");
        assert_eq!(
            validate_db_ssl_mode(Some(" REQUIRE ")).expect("case/trim"),
            "require"
        );
        assert_eq!(
            validate_db_ssl_mode(Some("Verify-Full")).expect("mixed case"),
            "verify-full"
        );
    }

    #[test]
    fn db_ssl_mode_rejects_illegal_values() {
        for mode in ["bogus", "required", "verify", "ssl", "1", "verify_ca"] {
            let err = validate_db_ssl_mode(Some(mode)).expect_err("illegal ssl-mode must fail");
            let message = format!("{err:?}");
            assert!(message.contains("FBOARD_DB_SSL_MODE"), "{message}");
            assert!(message.contains(mode), "{message}");
        }
    }

    #[test]
    fn build_database_url_appends_ssl_mode_only_when_not_disable() {
        let legacy = build_database_url("root", "p@ss", "127.0.0.1", "3306", "fboard", "disable");
        assert_eq!(legacy, "mysql://root:p%40ss@127.0.0.1:3306/fboard");
        assert_eq!(
            build_database_url("root", "p@ss", "127.0.0.1", "3306", "fboard", "require"),
            "mysql://root:p%40ss@127.0.0.1:3306/fboard?ssl-mode=required"
        );
        assert_eq!(
            build_database_url("root", "", "db.local", "3307", "app", "verify-full"),
            "mysql://root:@db.local:3307/app?ssl-mode=verify_identity"
        );
        assert_eq!(
            build_database_url("root", "", "db.local", "3307", "app", ""),
            "mysql://root:@db.local:3307/app"
        );
    }

    #[test]
    fn append_db_ssl_mode_param_handles_existing_query() {
        assert_eq!(
            append_db_ssl_mode_param("mysql://h/db?foo=bar", "prefer"),
            "mysql://h/db?foo=bar&ssl-mode=preferred"
        );
        assert_eq!(
            append_db_ssl_mode_param("mysql://h/db?foo=bar", "disable"),
            "mysql://h/db?foo=bar"
        );
    }

    #[test]
    fn build_database_url_ssl_mode_parses_with_sqlx() {
        use sqlx::mysql::{MySqlConnectOptions, MySqlSslMode};
        use std::str::FromStr;
        type SslModeCheck = fn(MySqlSslMode) -> bool;
        // Every legal FBOARD_DB_SSL_MODE must survive sqlx 0.8 URL parsing
        // and land on the matching MySqlSslMode (guards the dialect mapping).
        let cases: &[(&str, SslModeCheck)] = &[
            // disable 不拼参 -> sqlx 缺省 Preferred（旧行为不变）
            ("disable", |m| matches!(m, MySqlSslMode::Preferred)),
            ("prefer", |m| matches!(m, MySqlSslMode::Preferred)),
            ("require", |m| matches!(m, MySqlSslMode::Required)),
            ("verify-ca", |m| matches!(m, MySqlSslMode::VerifyCa)),
            ("verify-full", |m| matches!(m, MySqlSslMode::VerifyIdentity)),
        ];
        for &(mode, check) in cases {
            let url = build_database_url("root", "pw", "127.0.0.1", "3306", "fboard", mode);
            let options = MySqlConnectOptions::from_str(&url)
                .unwrap_or_else(|e| panic!("sqlx must parse built URL for {mode}: {url}: {e}"));
            assert!(
                check(options.get_ssl_mode()),
                "{mode}: unexpected ssl_mode {:?} in {url}",
                options.get_ssl_mode()
            );
        }
    }

    #[test]
    fn redis_tls_rewrites_redis_scheme_to_rediss() {
        assert_eq!(
            apply_redis_tls("redis://127.0.0.1:6379/0", true),
            "rediss://127.0.0.1:6379/0"
        );
        assert_eq!(
            apply_redis_tls("redis://:pw@127.0.0.1:6379/0", true),
            "rediss://:pw@127.0.0.1:6379/0"
        );
        // TLS off: unchanged. Already-TLS / non-Redis: unchanged (idempotent).
        assert_eq!(
            apply_redis_tls("redis://127.0.0.1:6379/0", false),
            "redis://127.0.0.1:6379/0"
        );
        assert_eq!(
            apply_redis_tls("rediss://127.0.0.1:6379/0", true),
            "rediss://127.0.0.1:6379/0"
        );
        assert_eq!(
            apply_redis_tls("http://example.com", true),
            "http://example.com"
        );
    }

    #[test]
    fn redis_url_from_parts_tls_uses_rediss_scheme() {
        assert_eq!(
            redis_url_from_parts_tls("127.0.0.1", "6379", "0", "p@ss:w/rd?x", true),
            "rediss://:p%40ss%3Aw%2Frd%3Fx@127.0.0.1:6379/0"
        );
        assert_eq!(
            redis_url_from_parts_tls("127.0.0.1", "6379", "0", "", true),
            "rediss://127.0.0.1:6379/0"
        );
        assert_eq!(
            redis_url_from_parts_tls("127.0.0.1", "6379", "0", "", false),
            "redis://127.0.0.1:6379/0"
        );
    }
}
