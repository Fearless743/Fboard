use std::env;
use std::fmt;
use std::path::PathBuf;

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

fn redis_url_from_parts(host: &str, port: &str, db: &str, password: &str) -> String {
    if password.is_empty() {
        format!("redis://{host}:{port}/{db}")
    } else {
        format!(
            "redis://:{}@{host}:{port}/{db}",
            urlencoding::encode(password)
        )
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

        let database_url = env::var("FBOARD_DATABASE_URL").unwrap_or_else(|_| {
            format!(
                "mysql://{}:{}@{}:{}/{}",
                urlencoding::encode(&user),
                urlencoding::encode(&password),
                host,
                port,
                database
            )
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
        let redis_url = env::var("REDIS_URL")
            .ok()
            .filter(|value| !value.trim().is_empty())
            .or_else(|| {
                let host = env::var("REDIS_HOST")
                    .ok()
                    .filter(|value| !value.trim().is_empty())?;
                let port = env_or("REDIS_PORT", "6379");
                let db = env_or("REDIS_DB", "0");
                Some(redis_url_from_parts(&host, &port, &db, &redis_password))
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
        })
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
        let url = redis_url_from_parts("127.0.0.1", "6379", "0", "p@ss:w/rd?x");
        assert_eq!(url, "redis://:p%40ss%3Aw%2Frd%3Fx@127.0.0.1:6379/0");
        assert!(!url.contains("p@ss"));
        assert_eq!(
            redis_url_from_parts("127.0.0.1", "6379", "0", ""),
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
}
