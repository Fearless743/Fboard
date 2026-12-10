//! PHP plugin adapter.
//!
//! A PHP plugin is a directory with `config.json` and its PHP sources; calls
//! are forwarded to the `PhpWorkerPool` (see `php_worker`) over the stdio
//! JSON-line protocol. `config.json` mirrors the Lua `plugin.json` shape
//! (`code`/`name`/`type`/`version`/`description`/`author`), except the form
//! fields live under `config` (PHP) instead of `form` (Lua); both keys are
//! accepted when reading `config_fields`.

use std::path::{Path, PathBuf};
use std::sync::Arc;

use anyhow::{Context, Result};
use serde_json::{json, Value};

use crate::plugin::php_worker::PhpWorkerPool;
use crate::plugin::{NativePlugin, PluginContext, PluginKind, PluginMeta};

pub struct PhpPluginAdapter {
    meta: PluginMeta,
    pool: Arc<PhpWorkerPool>,
}

/// Load every PHP plugin found in the configured directories.
pub fn load_from_dirs(dirs: &[PathBuf], pool: Arc<PhpWorkerPool>) -> Vec<Arc<dyn NativePlugin>> {
    let mut out: Vec<Arc<dyn NativePlugin>> = Vec::new();
    for dir in dirs {
        let Ok(entries) = std::fs::read_dir(dir) else {
            continue;
        };
        for entry in entries.flatten() {
            let path = entry.path();
            if !path.is_dir() {
                continue;
            }
            match load_one(&path, Arc::clone(&pool)) {
                Ok(Some(plugin)) => {
                    let meta = plugin.meta();
                    if out
                        .iter()
                        .any(|p| p.meta().code.eq_ignore_ascii_case(&meta.code))
                    {
                        tracing::warn!(code = %meta.code, "duplicate PHP plugin code ignored");
                    } else {
                        tracing::info!(code = %meta.code, name = %meta.name, "loaded PHP plugin");
                        out.push(plugin);
                    }
                }
                Ok(None) => {}
                Err(err) => {
                    tracing::warn!(path = %path.display(), error = %err, "failed to load PHP plugin");
                }
            }
        }
    }
    out
}

fn load_one(dir: &Path, pool: Arc<PhpWorkerPool>) -> Result<Option<Arc<dyn NativePlugin>>> {
    let manifest_path = dir.join("config.json");
    let Ok(text) = std::fs::read_to_string(&manifest_path) else {
        return Ok(None);
    };
    let manifest: Value = serde_json::from_str(&text)
        .with_context(|| format!("invalid {}", manifest_path.display()))?;

    let dir_name = dir
        .file_name()
        .and_then(|v| v.to_str())
        .unwrap_or("plugin")
        .to_string();
    let code = manifest
        .get("code")
        .and_then(|v| v.as_str())
        .unwrap_or(&dir_name)
        .to_ascii_lowercase();

    let readme = std::fs::read_to_string(dir.join("README.md")).unwrap_or_default();
    let meta = PluginMeta {
        code,
        name: manifest
            .get("name")
            .and_then(|v| v.as_str())
            .unwrap_or(&dir_name)
            .to_string(),
        kind: PluginKind::parse(
            manifest
                .get("type")
                .and_then(|v| v.as_str())
                .unwrap_or("feature"),
        ),
        version: manifest
            .get("version")
            .and_then(|v| v.as_str())
            .unwrap_or("1.0.0")
            .to_string(),
        description: manifest
            .get("description")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .to_string(),
        author: manifest
            .get("author")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .to_string(),
        builtin: false,
        path: Some(dir.to_path_buf()),
        // PHP manifests use `config`; accept the Lua-style `form` as fallback.
        config_fields: manifest
            .get("config")
            .or_else(|| manifest.get("form"))
            .cloned()
            .unwrap_or_else(|| json!({})),
        readme,
    };

    Ok(Some(Arc::new(PhpPluginAdapter { meta, pool })))
}

#[async_trait::async_trait]
impl NativePlugin for PhpPluginAdapter {
    fn meta(&self) -> PluginMeta {
        self.meta.clone()
    }

    fn payment_methods(&self) -> Vec<String> {
        if self.meta.kind == PluginKind::Payment {
            vec![self.meta.code.clone()]
        } else {
            Vec::new()
        }
    }

    async fn call(
        &self,
        method: &str,
        params: &Value,
        ctx: &PluginContext<'_>,
    ) -> anyhow::Result<Value> {
        // `PluginRegistry::call` does not inject `_config`/`_settings` into
        // params (only the Lua adapter does, for its in-process scripts), so
        // forward params as-is and pass the plugin config separately, per
        // the pool protocol (`config` is its own request field).
        self.pool
            .call(
                Some(&self.meta.code),
                method,
                params.clone(),
                ctx.config.clone(),
            )
            .await
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::settings::Settings;
    use sqlx::mysql::MySqlPoolOptions;
    use std::sync::atomic::{AtomicU64, Ordering};

    static SEQ: AtomicU64 = AtomicU64::new(1);

    // Same fake worker script as `php_worker` tests: ping -> "pong",
    // echo -> params, shutdown -> exit.
    const FAKE_WORKER: &str = r##"
import json
import sys

while True:
    line = sys.stdin.readline()
    if not line:
        break
    line = line.strip()
    if not line:
        continue
    try:
        req = json.loads(line)
    except Exception:
        continue
    rid = req.get("id")
    method = req.get("method")
    if method == "shutdown":
        break
    elif method == "ping":
        resp = {"id": rid, "ok": True, "result": "pong"}
    elif method == "echo":
        resp = {"id": rid, "ok": True, "result": req.get("params")}
    else:
        resp = {"id": rid, "ok": False, "error": {"code": "unknown", "message": "unknown method"}}
    print(json.dumps(resp), flush=True)
"##;

    async fn fake_pool(tag: &str) -> (Arc<PhpWorkerPool>, PathBuf) {
        let n = SEQ.fetch_add(1, Ordering::SeqCst);
        let script = std::env::temp_dir().join(format!(
            "fboard-php-adapter-fake-{}-{tag}-{n}.py",
            std::process::id()
        ));
        std::fs::write(&script, FAKE_WORKER).expect("write fake worker script");
        let pool = PhpWorkerPool::start_with_command(
            "python3",
            &[script.to_str().expect("script path utf8")],
            1,
            2000,
            3000,
        )
        .await
        .expect("start fake pool");
        (pool, script)
    }

    fn temp_root(tag: &str) -> PathBuf {
        let n = SEQ.fetch_add(1, Ordering::SeqCst);
        std::env::temp_dir().join(format!(
            "fboard-php-adapter-{}-{tag}-{n}",
            std::process::id()
        ))
    }

    fn write_plugin(root: &Path, dir_name: &str, config_json: &str, readme: Option<&str>) {
        let dir = root.join(dir_name);
        std::fs::create_dir_all(&dir).unwrap();
        std::fs::write(dir.join("config.json"), config_json).unwrap();
        if let Some(readme) = readme {
            std::fs::write(dir.join("README.md"), readme).unwrap();
        }
    }

    #[tokio::test]
    async fn parses_config_json_and_skips_broken() {
        let (pool, script) = fake_pool("parse").await;
        let root = temp_root("parse");
        write_plugin(
            &root,
            "paydemo",
            r#"{
                "code": "PayDemo",
                "name": "Pay Demo",
                "type": "payment",
                "version": "2.0.0",
                "description": "pay desc",
                "author": "Tester",
                "config": {"url": {"type": "string", "label": "网关地址"}}
            }"#,
            Some("# PayDemo\n"),
        );
        // Lua-style `form` key is accepted as fallback when `config` is absent.
        write_plugin(
            &root,
            "featdemo",
            r#"{
                "code": "featdemo",
                "name": "Feat Demo",
                "type": "feature",
                "version": "0.1.0",
                "form": {"enabled": {"type": "boolean"}}
            }"#,
            None,
        );
        write_plugin(&root, "broken", "{not json", None);

        let plugins = load_from_dirs(std::slice::from_ref(&root), Arc::clone(&pool));
        assert_eq!(plugins.len(), 2, "broken config.json must be skipped");

        let pay = plugins
            .iter()
            .find(|p| p.meta().code == "paydemo")
            .expect("paydemo loaded");
        let pay_meta = pay.meta();
        assert_eq!(pay_meta.name, "Pay Demo");
        assert_eq!(pay_meta.kind, PluginKind::Payment);
        assert_eq!(pay_meta.version, "2.0.0");
        assert_eq!(pay_meta.description, "pay desc");
        assert_eq!(pay_meta.author, "Tester");
        assert!(!pay_meta.builtin);
        assert_eq!(
            pay_meta.path.as_deref(),
            Some(root.join("paydemo").as_path())
        );
        assert_eq!(
            pay_meta.config_fields,
            json!({"url": {"type": "string", "label": "网关地址"}})
        );
        assert_eq!(pay_meta.readme, "# PayDemo\n");
        assert_eq!(pay.payment_methods(), vec!["paydemo".to_string()]);

        let feat = plugins
            .iter()
            .find(|p| p.meta().code == "featdemo")
            .expect("featdemo loaded");
        let feat_meta = feat.meta();
        assert_eq!(feat_meta.kind, PluginKind::Feature);
        assert_eq!(
            feat_meta.config_fields,
            json!({"enabled": {"type": "boolean"}})
        );
        assert_eq!(feat_meta.description, "");
        assert_eq!(feat_meta.author, "");
        assert_eq!(feat_meta.readme, "");
        assert!(feat.payment_methods().is_empty());

        pool.close().await;
        let _ = std::fs::remove_file(&script);
        let _ = std::fs::remove_dir_all(&root);
    }

    #[tokio::test]
    async fn forwards_ping_to_pool() {
        let (pool, script) = fake_pool("ping").await;
        let root = temp_root("ping");
        write_plugin(
            &root,
            "demo",
            r#"{"code": "demo", "name": "Demo", "type": "payment", "version": "1.0.0"}"#,
            None,
        );
        let plugins = load_from_dirs(std::slice::from_ref(&root), Arc::clone(&pool));
        assert_eq!(plugins.len(), 1);
        let adapter = &plugins[0];

        // Lazy pool never connects: the adapter only forwards to the worker.
        let db = MySqlPoolOptions::new()
            .connect_lazy("mysql://fboard:fboard@127.0.0.1:3306/fboard")
            .expect("lazy pool");
        let settings = Settings::default();
        let ctx = PluginContext::new(&db, &settings, "http://localhost/", json!({"k": "v"}));

        let pong = adapter
            .call("ping", &json!({}), &ctx)
            .await
            .expect("adapter ping");
        assert_eq!(pong, json!("pong"));

        let echoed = adapter
            .call("echo", &json!({"hello": "world"}), &ctx)
            .await
            .expect("adapter echo");
        assert_eq!(echoed, json!({"hello": "world"}));

        pool.close().await;
        let _ = std::fs::remove_file(&script);
        let _ = std::fs::remove_dir_all(&root);
    }
}
