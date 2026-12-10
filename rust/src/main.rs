use std::sync::Arc;

use anyhow::Context;
use axum::Router;
use sqlx::mysql::MySqlPoolOptions;
use tokio::net::TcpListener;
use tracing_subscriber::EnvFilter;

mod api;
mod cache;
mod config;
mod error;
mod mail;
mod migrate;
mod models;
mod plugin;
mod remind;
mod response;
mod routes;
mod settings;
mod state;
mod traffic;
mod util;
mod ws;
mod ws_redis;

use config::Config;
use state::AppState;

#[tokio::main]
async fn main() -> anyhow::Result<()> {
    let cfg = Config::from_env()?;
    let filter =
        EnvFilter::try_from_default_env().unwrap_or_else(|_| EnvFilter::new(cfg.log_level.clone()));
    if std::env::var("FBOARD_LOG_FORMAT").is_ok_and(|v| v.eq_ignore_ascii_case("json")) {
        tracing_subscriber::fmt()
            .json()
            .with_env_filter(filter)
            .init();
    } else {
        tracing_subscriber::fmt().with_env_filter(filter).init();
    }

    let args: Vec<String> = std::env::args().collect();
    let command = args.get(1).map(|s| s.as_str()).unwrap_or("serve");

    match command {
        "migrate" => {
            let direction = args
                .get(2)
                .map(|value| value.parse::<migrate::Direction>())
                .transpose()?
                .unwrap_or(migrate::Direction::Up);
            if direction == migrate::Direction::Down
                && std::env::var("FBOARD_ALLOW_DESTRUCTIVE").as_deref() != Ok("1")
            {
                anyhow::bail!(
                    "migrate down is destructive; set FBOARD_ALLOW_DESTRUCTIVE=1 to confirm"
                );
            }
            let pool = migrate::connect(&cfg.database_url).await?;
            migrate::run(&pool, direction).await?;
            pool.close().await;
        }
        "serve" => serve(cfg).await?,
        other => {
            eprintln!("unknown command: {other}");
            eprintln!("usage: fboard [serve|migrate [up|down|status]]");
            std::process::exit(2);
        }
    }
    Ok(())
}

async fn serve(cfg: Config) -> anyhow::Result<()> {
    let pool = MySqlPoolOptions::new()
        .max_connections(cfg.db_max_connections)
        .min_connections(cfg.db_min_connections)
        .acquire_timeout(std::time::Duration::from_secs(cfg.db_acquire_timeout_secs))
        .connect(&cfg.database_url)
        .await?;

    sqlx::query_scalar::<_, i32>("SELECT 1")
        .fetch_one(&pool)
        .await
        .context("database self-check (SELECT 1) failed")?;

    if cfg.auto_migrate {
        migrate::run(&pool, migrate::Direction::Up)
            .await
            .context("auto_migrate failed")?;
    }

    let preflight = migrate::migration_state(&pool)
        .await
        .context("startup migration preflight failed")?;
    if !preflight.is_clean() {
        if cfg.env == "production" {
            anyhow::bail!("startup preflight failed: {}", preflight.summary());
        }
        tracing::warn!("startup preflight: {}", preflight.summary());
    }

    let loaded = if cfg.env == "production" {
        settings::Settings::load_strict(&pool)
            .await
            .context("failed to load settings in production")?
    } else {
        settings::Settings::load(&pool).await
    };
    // PHP worker pool is an optional extension, unlike `require_redis`
    // (fail-fast): a missing/broken PHP runtime must not block core startup,
    // so start failures degrade to `None` (no PHP plugins) and continue.
    let php_pool = if cfg.php_worker_count == 0 {
        tracing::info!("PHP worker pool disabled: FBOARD_PHP_WORKER_COUNT=0");
        None
    } else if let Some(artisan) = cfg.php_worker_artisan() {
        // `php_worker_artisan()` is `php_worker_app.join("artisan")` (Z06).
        if artisan.exists() {
            let worker_cfg = plugin::php_worker::PhpWorkerConfig {
                bin: cfg.php_worker_bin.clone(),
                artisan: artisan.display().to_string(),
                count: cfg.php_worker_count,
                timeout_ms: cfg.php_worker_timeout_ms,
                boot_timeout_ms: 30_000,
            };
            match plugin::php_worker::PhpWorkerPool::start(worker_cfg).await {
                Ok(pool) => {
                    tracing::info!(count = cfg.php_worker_count, "PHP worker pool started");
                    Some(pool)
                }
                Err(err) => {
                    tracing::warn!(error = %err, "PHP worker pool failed to start; continuing without PHP plugins");
                    None
                }
            }
        } else {
            tracing::warn!(artisan = %artisan.display(), "PHP worker pool disabled: artisan not found");
            None
        }
    } else {
        tracing::info!("PHP worker pool disabled: FBOARD_PHP_WORKER_APP not configured");
        None
    };
    let plugin = plugin::PluginRegistry::load_with_php(&cfg, php_pool.clone());

    let redis = match cfg.redis_url.clone() {
        Some(url) => match ws_redis::RedisBridge::connect(&url).await {
            Ok(bridge) => Some(bridge),
            Err(err) if cfg.require_redis => {
                anyhow::bail!("Redis required but unavailable: {err}");
            }
            Err(err) => {
                tracing::warn!(error = %err, "Redis unavailable; using single-instance behaviour");
                None
            }
        },
        None if cfg.require_redis => {
            anyhow::bail!("Redis required but REDIS_URL is not configured");
        }
        None => None,
    };

    // Shared cache backend: build the Redis backend only when the bridge
    // connected (implies cfg.redis_url, incl. the REDIS_HOST-derived URL).
    // require_redis failure is fatal; otherwise fall back to memory.
    // No redis_url / bridge down keeps single-instance memory behaviour.
    let cache = match (&redis, &cfg.redis_url) {
        (Some(_), Some(url)) => match cache::SharedCache::from_redis_url(url).await {
            Ok(cache) => cache,
            Err(err) if cfg.require_redis => {
                anyhow::bail!("Redis required but cache backend unavailable: {err}");
            }
            Err(err) => {
                tracing::warn!(error = %err, "Redis cache unavailable; falling back to in-memory cache");
                cache::SharedCache::memory()
            }
        },
        _ => cache::SharedCache::memory(),
    };
    let cache_is_redis = matches!(&cache, cache::SharedCache::Redis(_));

    let state = Arc::new(AppState {
        db: pool.clone(),
        settings: tokio::sync::RwLock::new(loaded),
        cache,
        plugin: plugin.clone(),
        ws: std::sync::Arc::new(ws::WsRegistry::default()),
        redis: redis.clone(),
        started_at: util::now(),
        cfg: cfg.clone(),
    });

    if let Some(bridge) = redis {
        state.ws.set_bridge(bridge.clone());
        tokio::spawn(bridge.run(state.clone()));
        tracing::info!("Redis coordination enabled");
        if cache_is_redis {
            tracing::info!("cache backend: redis (shared across instances)");
        } else {
            tracing::warn!(
                "Redis configured, but login rate-limit / email verification and other in-memory caches are not shared across instances"
            );
        }
    }

    let router: Router = routes::build(state.clone());

    // Traffic reset scheduler (monthly / first-day / yearly plans).
    let traffic_handle = tokio::spawn(traffic::scheduler(state.clone()));
    // Expiry / traffic reminder mails (opt-in via remind_mail_enable).
    let remind_handle = tokio::spawn(remind::scheduler(state.clone()));

    let listener = TcpListener::bind(&cfg.listen).await?;
    tracing::info!("Fboard Rust core listening on {}", cfg.listen);
    let result = axum::serve(
        listener,
        router.into_make_service_with_connect_info::<std::net::SocketAddr>(),
    )
    .with_graceful_shutdown(shutdown_signal(state.ws.clone()))
    .await;
    traffic_handle.abort();
    remind_handle.abort();
    let _ = traffic_handle.await;
    let _ = remind_handle.await;
    if let Some(php_pool) = &php_pool {
        php_pool.close().await;
    }
    pool.close().await;
    result?;
    Ok(())
}

async fn shutdown_signal(ws: Arc<ws::WsRegistry>) {
    let ctrl_c = async {
        let _ = tokio::signal::ctrl_c().await;
    };
    #[cfg(unix)]
    let terminate = async {
        let mut signal =
            tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate()).ok();
        if let Some(signal) = signal.as_mut() {
            signal.recv().await;
        }
    };
    #[cfg(not(unix))]
    let terminate = std::future::pending::<()>();
    tokio::select! {
        _ = ctrl_c => {},
        _ = terminate => {},
    }
    ws.close_all();
    tracing::info!("shutting down");
}
