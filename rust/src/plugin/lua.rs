//! Lua plugin runtime.
//!
//! A plugin is a directory with `plugin.json` and `init.lua`. The script must
//! define `handle(method, params)` and return a JSON-compatible Lua value.
//!
//! ```lua
//! function handle(method, params)
//!   if method == "payment.form" then
//!     return { key = { type = "string", label = "密钥" } }
//!   end
//!   return nil
//! end
//! ```
//!
//! Plugins run in a restricted Lua state with only string/table/math/utf8/
//! coroutine libraries. Host capabilities are exposed through `fboard` and are
//! gated by the manifest `permissions` list (`http`, `db`, `*`).

use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use anyhow::{Context, Result};
use base64::Engine;
use hmac::{Hmac, Mac};
use mlua::{
    Function, HookTriggers, Lua, LuaOptions, LuaSerdeExt, StdLib, Table, Value as LuaValue, VmState,
};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use tokio::runtime::Handle;

use crate::plugin::db;
use crate::plugin::{NativePlugin, PluginContext, PluginKind, PluginMeta};
use crate::util;

pub struct LuaPlugin {
    meta: PluginMeta,
    methods: Vec<String>,
    flags: Vec<String>,
    allow_db: bool,
    timeout_ms: u64,
    lua: Arc<Mutex<Lua>>,
}

impl LuaPlugin {
    fn invoke(
        lua: &Lua,
        method: &str,
        params: &Value,
        timeout_ms: u64,
        allow_db: bool,
        db: Option<db::PluginDb>,
        rt: Option<Handle>,
    ) -> Result<Value> {
        install_db(lua, allow_db, db, rt)?;
        let globals = lua.globals();
        let handle: Function = globals
            .get("handle")
            .context("Lua plugin must define handle(method, params)")?;
        let params = lua.to_value(params)?;

        let deadline = std::time::Instant::now() + Duration::from_millis(timeout_ms.max(10));
        lua.set_hook(
            HookTriggers {
                every_nth_instruction: Some(10_000),
                ..HookTriggers::new()
            },
            move |_, _| {
                if std::time::Instant::now() >= deadline {
                    Err(mlua::Error::RuntimeError(
                        "Lua plugin execution timeout".into(),
                    ))
                } else {
                    Ok(VmState::Continue)
                }
            },
        );
        let result: mlua::Result<LuaValue> = handle.call((method, params));
        lua.remove_hook();
        let value: Value = lua.from_value(result?)?;
        Ok(value)
    }
}

/// Install `fboard.db` for this call. The pool is bound per call (tests build
/// states without one), so the table is (re)created in `invoke` rather than
/// captured by `build_state`.
fn install_db(
    lua: &Lua,
    allow_db: bool,
    db: Option<db::PluginDb>,
    rt: Option<Handle>,
) -> Result<()> {
    let fboard = lua.globals().get::<Table>("fboard")?;
    let db_table = lua.create_table()?;

    let (query_db, query_rt) = (db.clone(), rt.clone());
    db_table.set(
        "query",
        lua.create_function(move |lua, (sql, params): (String, Option<Table>)| {
            if !allow_db {
                return Err(mlua::Error::RuntimeError(
                    "db permission denied by plugin.json".into(),
                ));
            }
            let Some(db) = query_db.as_ref() else {
                return Err(mlua::Error::RuntimeError("db not available".into()));
            };
            let rt = query_rt
                .clone()
                .ok_or_else(|| mlua::Error::RuntimeError("db runtime not available".into()))?;
            let values = bind_params(params)?;
            // Errors are forwarded as-is; db.rs messages never embed bound values.
            let rows = rt
                .block_on(db.query(&sql, &values))
                .map_err(mlua::Error::external)?;
            let out = lua.create_table()?;
            for row in rows {
                let row_table = lua.create_table()?;
                for (name, value) in row {
                    if matches!(value, db::PluginDbValue::Null) {
                        continue;
                    }
                    row_table.set(name, db_value_to_lua(lua, &value)?)?;
                }
                out.push(row_table)?;
            }
            Ok(out)
        })?,
    )?;

    let (execute_db, execute_rt) = (db.clone(), rt.clone());
    db_table.set(
        "execute",
        lua.create_function(move |_lua, (sql, params): (String, Option<Table>)| {
            if !allow_db {
                return Err(mlua::Error::RuntimeError(
                    "db permission denied by plugin.json".into(),
                ));
            }
            let Some(db) = execute_db.as_ref() else {
                return Err(mlua::Error::RuntimeError("db not available".into()));
            };
            let rt = execute_rt
                .clone()
                .ok_or_else(|| mlua::Error::RuntimeError("db runtime not available".into()))?;
            let values = bind_params(params)?;
            let affected = rt
                .block_on(db.execute(&sql, &values))
                .map_err(mlua::Error::external)?;
            Ok(LuaValue::Integer(affected as i64))
        })?,
    )?;

    fboard.set("db", db_table)?;
    Ok(())
}

/// Lua array table (or nil) -> bound SQL parameters, in array order.
///
/// Follows Lua sequence semantics: iteration stops at the first nil, so
/// trailing/explicit nil holes are not bound (a nil param is meaningless as
/// the last placeholder anyway; mismatched counts fail at the driver level).
fn bind_params(params: Option<Table>) -> mlua::Result<Vec<db::PluginDbValue>> {
    let Some(params) = params else {
        return Ok(Vec::new());
    };
    let mut out = Vec::new();
    for value in params.sequence_values::<LuaValue>() {
        out.push(lua_value_to_db(value?)?);
    }
    Ok(out)
}

fn lua_value_to_db(value: LuaValue) -> mlua::Result<db::PluginDbValue> {
    match value {
        LuaValue::Nil => Ok(db::PluginDbValue::Null),
        LuaValue::Boolean(v) => Ok(db::PluginDbValue::Bool(v)),
        LuaValue::Integer(v) => Ok(db::PluginDbValue::Int(v)),
        LuaValue::Number(v) => Ok(db::PluginDbValue::Float(v)),
        LuaValue::String(v) => Ok(db::PluginDbValue::Text(v.to_str()?.to_owned())),
        other => Err(mlua::Error::RuntimeError(format!(
            "unsupported db parameter type: {other:?}"
        ))),
    }
}

/// PluginDbValue -> Lua value (Null -> nil; row builders skip nil keys).
fn db_value_to_lua(lua: &Lua, value: &db::PluginDbValue) -> mlua::Result<LuaValue> {
    match value {
        db::PluginDbValue::Null => Ok(LuaValue::Nil),
        db::PluginDbValue::Bool(v) => Ok(LuaValue::Boolean(*v)),
        db::PluginDbValue::Int(v) => Ok(LuaValue::Integer(*v)),
        db::PluginDbValue::UInt(v) => Ok(LuaValue::Integer(*v as i64)),
        db::PluginDbValue::Text(v) => Ok(LuaValue::String(lua.create_string(v)?)),
        db::PluginDbValue::Bytes(v) => Ok(LuaValue::String(
            lua.create_string(String::from_utf8_lossy(v).as_ref())?,
        )),
        db::PluginDbValue::Float(v) => Ok(LuaValue::Number(*v)),
    }
}

#[async_trait::async_trait]
impl NativePlugin for LuaPlugin {
    fn meta(&self) -> PluginMeta {
        self.meta.clone()
    }

    fn payment_methods(&self) -> Vec<String> {
        self.methods.clone()
    }

    fn flags(&self) -> Vec<String> {
        self.flags.clone()
    }

    async fn call(
        &self,
        method: &str,
        params: &Value,
        ctx: &PluginContext<'_>,
    ) -> anyhow::Result<Value> {
        let mut params = params.clone();
        if let Some(object) = params.as_object_mut() {
            object.insert("_config".into(), ctx.config.clone());
            object.insert("_settings".into(), ctx.settings.public_map());
            object.insert("_app_url".into(), json!(ctx.app_url));
        }
        let lua = self.lua.clone();
        let method = method.to_string();
        let timeout_ms = self.timeout_ms;
        let allow_db = self.allow_db;
        // Pool is cloned per call; the handle lets blocking-thread closures
        // block_on the async db helpers.
        let db = Some(db::PluginDb::new((*ctx.db).clone()));
        let rt = Handle::current();
        tokio::task::spawn_blocking(move || {
            let lua = lua
                .lock()
                .map_err(|_| anyhow::anyhow!("Lua state poisoned"))?;
            Self::invoke(&lua, &method, &params, timeout_ms, allow_db, db, Some(rt))
        })
        .await?
    }
}

/// Load every Lua plugin found in the configured directories.
pub fn load(dirs: &[PathBuf]) -> Vec<Arc<dyn NativePlugin>> {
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
            match load_one(&path) {
                Ok(Some(plugin)) => {
                    let meta = plugin.meta();
                    if out
                        .iter()
                        .any(|p| p.meta().code.eq_ignore_ascii_case(&meta.code))
                    {
                        tracing::warn!(code = %meta.code, "duplicate Lua plugin code ignored");
                    } else {
                        tracing::info!(code = %meta.code, name = %meta.name, "loaded Lua plugin");
                        out.push(plugin);
                    }
                }
                Ok(None) => {}
                Err(err) => {
                    tracing::warn!(path = %path.display(), error = %err, "failed to load Lua plugin");
                }
            }
        }
    }
    out
}

fn load_one(dir: &Path) -> Result<Option<Arc<dyn NativePlugin>>> {
    let manifest_path = dir.join("plugin.json");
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
    let entry = manifest
        .get("entry")
        .and_then(|v| v.as_str())
        .unwrap_or("init.lua");
    if entry.contains("..")
        || entry.contains('/')
        || entry.contains('\\')
        || Path::new(entry).is_absolute()
    {
        anyhow::bail!("invalid Lua entry file: {entry}");
    }
    let script_path = dir.join(entry);
    let script = std::fs::read_to_string(&script_path)
        .with_context(|| format!("missing {}", script_path.display()))?;

    let methods: Vec<String> = manifest
        .get("methods")
        .and_then(|v| v.as_array())
        .map(|items| {
            items
                .iter()
                .filter_map(|v| v.as_str().map(|s| s.to_string()))
                .collect()
        })
        .unwrap_or_default();
    let flags: Vec<String> = manifest
        .get("flags")
        .and_then(|v| v.as_array())
        .map(|items| {
            items
                .iter()
                .filter_map(|v| v.as_str().map(|s| s.to_ascii_lowercase()))
                .collect()
        })
        .unwrap_or_default();
    let permissions: Vec<String> = manifest
        .get("permissions")
        .and_then(|v| v.as_array())
        .map(|items| {
            items
                .iter()
                .filter_map(|v| v.as_str().map(|s| s.to_ascii_lowercase()))
                .collect()
        })
        .unwrap_or_default();
    // `db` or `*` in the manifest enables `fboard.db` (enforced per call).
    let allow_db = permissions.iter().any(|p| p == "db" || p == "*");
    let http_allowlist: Vec<String> = manifest
        .get("http_allowlist")
        .and_then(|v| v.as_array())
        .map(|items| {
            items
                .iter()
                .filter_map(|v| v.as_str().map(|s| s.to_ascii_lowercase()))
                .collect()
        })
        .unwrap_or_default();
    let timeout_ms = manifest
        .get("timeout_ms")
        .and_then(|v| v.as_u64())
        .unwrap_or(5_000);

    if let Some(expected) = manifest.get("sha256").and_then(|v| v.as_str()) {
        let actual = hex::encode(Sha256::digest(script.as_bytes()));
        if !actual.eq_ignore_ascii_case(expected.trim()) {
            anyhow::bail!(
                "Lua plugin sha256 mismatch: expected {}, got {}",
                expected.trim(),
                actual
            );
        }
    }

    let lua = build_state(&permissions, &http_allowlist)?;
    lua.load(&script)
        .set_name(script_path.display().to_string())
        .exec()
        .with_context(|| format!("failed to execute {}", script_path.display()))?;
    if lua.globals().get::<Option<Function>>("handle")?.is_none() {
        anyhow::bail!("{entry} must define handle(method, params)");
    }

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
        config_fields: manifest.get("form").cloned().unwrap_or_else(|| json!({})),
        readme,
    };

    Ok(Some(Arc::new(LuaPlugin {
        meta,
        methods,
        flags,
        allow_db,
        timeout_ms,
        lua: Arc::new(Mutex::new(lua)),
    })))
}

fn build_state(permissions: &[String], http_allowlist: &[String]) -> Result<Lua> {
    let libs = StdLib::STRING | StdLib::TABLE | StdLib::MATH | StdLib::UTF8 | StdLib::COROUTINE;
    let lua = Lua::new_with(libs, LuaOptions::default())?;
    lua.set_memory_limit(64 * 1024 * 1024)?;

    let allow_http = permissions.iter().any(|p| p == "*" || p == "http");
    let http_allowlist = http_allowlist.to_vec();
    let fboard = lua.create_table()?;

    let json_table = lua.create_table()?;
    json_table.set(
        "encode",
        lua.create_function(|lua, value: LuaValue| {
            let value: Value = lua.from_value(value)?;
            serde_json::to_string(&value).map_err(mlua::Error::external)
        })?,
    )?;
    json_table.set(
        "decode",
        lua.create_function(|lua, text: String| {
            let value: Value = serde_json::from_str(&text).map_err(mlua::Error::external)?;
            lua.to_value(&value)
        })?,
    )?;
    fboard.set("json", json_table)?;

    fboard.set(
        "log",
        lua.create_function(|_, (level, message): (String, String)| {
            match level.to_ascii_lowercase().as_str() {
                "warn" | "warning" => tracing::warn!(target: "lua_plugin", "{message}"),
                "error" => tracing::error!(target: "lua_plugin", "{message}"),
                "debug" => tracing::debug!(target: "lua_plugin", "{message}"),
                _ => tracing::info!(target: "lua_plugin", "{message}"),
            }
            Ok(())
        })?,
    )?;

    let crypto = lua.create_table()?;
    crypto.set(
        "md5",
        lua.create_function(|_, input: String| Ok(util::md5_hex(&input)))?,
    )?;
    crypto.set(
        "sha256",
        lua.create_function(|_, input: String| Ok(hex::encode(Sha256::digest(input.as_bytes()))))?,
    )?;
    crypto.set(
        "hmac_sha256",
        lua.create_function(|_, (key, data): (String, String)| {
            let mut mac =
                Hmac::<Sha256>::new_from_slice(key.as_bytes()).map_err(mlua::Error::external)?;
            mac.update(data.as_bytes());
            Ok(hex::encode(mac.finalize().into_bytes()))
        })?,
    )?;
    crypto.set(
        "base64_encode",
        lua.create_function(|_, input: String| {
            Ok(base64::engine::general_purpose::STANDARD.encode(input.as_bytes()))
        })?,
    )?;
    crypto.set(
        "base64_decode",
        lua.create_function(|_, input: String| {
            let bytes = base64::engine::general_purpose::STANDARD
                .decode(input.as_bytes())
                .map_err(mlua::Error::external)?;
            String::from_utf8(bytes).map_err(mlua::Error::external)
        })?,
    )?;
    crypto.set(
        "url_encode",
        lua.create_function(|_, input: String| Ok(urlencoding::encode(&input).to_string()))?,
    )?;
    fboard.set("crypto", crypto)?;

    fboard.set("now", lua.create_function(|_, ()| Ok(util::now()))?)?;
    fboard.set(
        "uuid",
        lua.create_function(|_, ()| Ok(uuid::Uuid::new_v4().to_string()))?,
    )?;

    let http = lua.create_table()?;
    http.set(
        "request",
        lua.create_function(move |lua, options: Table| {
            if !allow_http {
                return Err(mlua::Error::RuntimeError(
                    "http permission denied by plugin.json".into(),
                ));
            }
            let method: String = options
                .get::<Option<String>>("method")?
                .unwrap_or_else(|| "GET".into())
                .to_ascii_uppercase();
            let url: String = options
                .get::<Option<String>>("url")?
                .ok_or_else(|| mlua::Error::RuntimeError("http.request requires url".into()))?;
            if !http_allowlist.is_empty() {
                let host = reqwest::Url::parse(&url)
                    .ok()
                    .and_then(|url| url.host_str().map(|h| h.to_ascii_lowercase()))
                    .unwrap_or_default();
                let allowed = http_allowlist.iter().any(|item| {
                    let item = item.trim_start_matches('.');
                    host == item || host.ends_with(&format!(".{item}"))
                });
                if !allowed {
                    return Err(mlua::Error::RuntimeError(format!(
                        "http host {host} is not in plugin allowlist"
                    )));
                }
            }
            let body: Option<String> = options.get("body")?;
            let timeout: u64 = options.get::<Option<u64>>("timeout")?.unwrap_or(15);

            let client = reqwest::blocking::Client::builder()
                .timeout(Duration::from_secs(timeout.clamp(1, 60)))
                .build()
                .map_err(mlua::Error::external)?;
            let method =
                reqwest::Method::from_bytes(method.as_bytes()).map_err(mlua::Error::external)?;
            let mut request = client.request(method, &url);
            if let Some(headers) = options.get::<Option<Table>>("headers")? {
                for pair in headers.pairs::<String, String>() {
                    let (key, value) = pair?;
                    request = request.header(&key, value);
                }
            }
            if let Some(body) = body {
                request = request.body(body);
            }
            let response = request.send().map_err(mlua::Error::external)?;
            let status = response.status().as_u16();
            let headers = lua.create_table()?;
            for (key, value) in response.headers() {
                if let Ok(value) = value.to_str() {
                    headers.set(key.as_str(), value)?;
                }
            }
            let body = response.text().map_err(mlua::Error::external)?;
            let out = lua.create_table()?;
            out.set("status", status)?;
            out.set("body", body)?;
            out.set("headers", headers)?;
            Ok(out)
        })?,
    )?;
    fboard.set("http", http)?;

    lua.globals().set("fboard", fboard)?;
    Ok(lua)
}

#[cfg(test)]
mod tests {
    use super::*;
    use sqlx::mysql::MySqlPoolOptions;

    fn write_plugin(root: &Path, script: &str) {
        let dir = root.join("demo");
        std::fs::create_dir_all(&dir).unwrap();
        std::fs::write(
            dir.join("plugin.json"),
            r#"{
                "code":"demo",
                "name":"Demo",
                "type":"feature",
                "version":"1.2.3",
                "description":"test",
                "author":"test"
            }"#,
        )
        .unwrap();
        std::fs::write(dir.join("init.lua"), script).unwrap();
    }

    #[test]
    fn loads_and_invokes_lua_plugin() {
        let root = std::env::temp_dir().join(format!(
            "fboard-lua-{}-{}",
            std::process::id(),
            util::random_chars(6)
        ));
        write_plugin(
            &root,
            r#"
            function handle(method, params)
              if method == "echo" then
                return { code = "demo", value = params.value, sha = fboard.crypto.sha256("x") }
              end
              if method == "sandbox" then
                return { has_os = os ~= nil, has_io = io ~= nil }
              end
              return nil
            end
            "#,
        );
        let plugins = load(std::slice::from_ref(&root));
        assert_eq!(plugins.len(), 1);
        let plugin = &plugins[0];
        assert_eq!(plugin.meta().code, "demo");
        assert_eq!(plugin.meta().version, "1.2.3");
        // Use a fresh state to keep the test independent from async plumbing.
        let state = build_state(&[], &[]).unwrap();
        state
            .load(
                r#"
                function handle(method, params)
                  return { value = params.value, sha = fboard.crypto.sha256("x") }
                end
                "#,
            )
            .exec()
            .unwrap();
        let result = LuaPlugin::invoke(
            &state,
            "echo",
            &json!({"value": 7}),
            5_000,
            false,
            None,
            None,
        )
        .unwrap();
        assert_eq!(result["value"], 7);
        assert_eq!(
            result["sha"],
            "2d711642b726b04401627ca9fbac32f5c8530fb1903cc4db02258717921a4881"
        );
        assert!(state
            .globals()
            .get::<Option<LuaValue>>("os")
            .unwrap()
            .is_none());
        let _ = std::fs::remove_dir_all(root);
    }

    #[test]
    fn enforces_execution_timeout() {
        let state = build_state(&[], &[]).unwrap();
        state
            .load("function handle() while true do end end")
            .exec()
            .unwrap();
        let err = LuaPlugin::invoke(&state, "loop", &json!({}), 20, false, None, None).unwrap_err();
        assert!(err.to_string().contains("timeout"), "{err}");
    }

    #[test]
    fn enforces_http_allowlist() {
        let state = build_state(&["http".into()], &["example.com".into()]).unwrap();
        state
            .load(
                r#"
                function handle()
                  local ok, err = pcall(function()
                    return fboard.http.request({ url = "https://evil.test/" })
                  end)
                  return { ok = ok, err = tostring(err) }
                end
                "#,
            )
            .exec()
            .unwrap();
        let result =
            LuaPlugin::invoke(&state, "http", &json!({}), 5_000, false, None, None).unwrap();
        assert_eq!(result["ok"], false);
        assert!(result["err"].as_str().unwrap().contains("allowlist"));
    }

    #[test]
    fn verifies_lua_checksum() {
        let root = std::env::temp_dir().join(format!(
            "fboard-lua-sha-{}-{}",
            std::process::id(),
            util::random_chars(6)
        ));
        write_plugin(&root, "function handle() return true end");
        let script = std::fs::read(root.join("demo/init.lua")).unwrap();
        let sha = hex::encode(Sha256::digest(&script));
        let manifest = format!(
            r#"{{"code":"demo","name":"Demo","type":"feature","version":"1.0.0","sha256":"{sha}"}}"#
        );
        std::fs::write(root.join("demo/plugin.json"), manifest).unwrap();
        assert_eq!(load(std::slice::from_ref(&root)).len(), 1);

        std::fs::write(
            root.join("demo/plugin.json"),
            r#"{"code":"demo","name":"Demo","type":"feature","version":"1.0.0","sha256":"deadbeef"}"#,
        )
        .unwrap();
        assert!(load(std::slice::from_ref(&root)).is_empty());
        let _ = std::fs::remove_dir_all(root);
    }

    #[test]
    fn db_calls_require_permission() {
        let state = build_state(&[], &[]).unwrap();
        state
            .load(
                r#"
                function handle()
                  local ok, err = pcall(function()
                    return fboard.db.query("SELECT 1")
                  end)
                  return { ok = ok, err = tostring(err) }
                end
                "#,
            )
            .exec()
            .unwrap();
        let result = LuaPlugin::invoke(&state, "db", &json!({}), 5_000, false, None, None).unwrap();
        assert_eq!(result["ok"], false);
        assert!(
            result["err"].as_str().unwrap().contains("permission"),
            "{:?}",
            result["err"]
        );
    }

    #[test]
    fn db_reports_unbound_pool() {
        let state = build_state(&["db".into()], &[]).unwrap();
        state
            .load(
                r#"
                function handle()
                  local ok, err = pcall(function()
                    return fboard.db.query("SELECT 1")
                  end)
                  return { ok = ok, err = tostring(err) }
                end
                "#,
            )
            .exec()
            .unwrap();
        let result = LuaPlugin::invoke(&state, "db", &json!({}), 5_000, true, None, None).unwrap();
        assert_eq!(result["ok"], false);
        assert!(
            result["err"].as_str().unwrap().contains("not available"),
            "{:?}",
            result["err"]
        );
    }

    #[test]
    fn db_execute_validates_statement_before_pool() {
        // A lazy pool never connects: a DELETE must be rejected by the statement
        // validator before any I/O (or connection) happens.
        let runtime = tokio::runtime::Runtime::new().unwrap();
        let rt = runtime.handle().clone();
        let pool = {
            let _guard = runtime.enter();
            MySqlPoolOptions::new()
                .connect_lazy("mysql://fboard:fboard@127.0.0.1:3306/fboard")
                .unwrap()
        };
        let state = build_state(&["db".into()], &[]).unwrap();
        state
            .load(
                r#"
                function handle()
                  local ok, err = pcall(function()
                    return fboard.db.execute("DELETE FROM x", nil)
                  end)
                  return { ok = ok, err = tostring(err) }
                end
                "#,
            )
            .exec()
            .unwrap();
        let result = LuaPlugin::invoke(
            &state,
            "db",
            &json!({}),
            5_000,
            true,
            Some(db::PluginDb::new(pool)),
            Some(rt),
        )
        .unwrap();
        assert_eq!(result["ok"], false);
        assert!(
            result["err"].as_str().unwrap().contains("execute"),
            "{:?}",
            result["err"]
        );
    }

    #[test]
    fn db_rejects_unsupported_parameter_types() {
        let runtime = tokio::runtime::Runtime::new().unwrap();
        let rt = runtime.handle().clone();
        let pool = {
            let _guard = runtime.enter();
            MySqlPoolOptions::new()
                .connect_lazy("mysql://fboard:fboard@127.0.0.1:3306/fboard")
                .unwrap()
        };
        let state = build_state(&["db".into()], &[]).unwrap();
        state
            .load(
                r#"
                function handle()
                  local ok, err = pcall(function()
                    return fboard.db.query("SELECT ?", { { nested = true } })
                  end)
                  return { ok = ok, err = tostring(err) }
                end
                "#,
            )
            .exec()
            .unwrap();
        // bind_params runs before any I/O, so a lazy pool never gets touched.
        let result = LuaPlugin::invoke(
            &state,
            "db",
            &json!({}),
            5_000,
            true,
            Some(db::PluginDb::new(pool)),
            Some(rt),
        )
        .unwrap();
        assert_eq!(result["ok"], false);
        assert!(
            result["err"].as_str().unwrap().contains("unsupported"),
            "{:?}",
            result["err"]
        );
    }

    /// Env-gated live database round-trip through the Lua API; skips without
    /// FBOARD_TEST_DATABASE_URL.
    #[test]
    fn db_live_roundtrip_through_lua() {
        let Ok(url) = std::env::var("FBOARD_TEST_DATABASE_URL") else {
            return; // no live DB configured; skip
        };
        if url.is_empty() {
            return;
        }

        let runtime = tokio::runtime::Runtime::new().expect("test runtime");
        let pool = runtime
            .block_on(async {
                MySqlPoolOptions::new()
                    .connect(&url)
                    .await
                    .expect("connect to test database")
            })
            .clone();
        let rt = runtime.handle().clone();

        // Unique table per run (pid + nanos) so parallel runs never collide.
        let table = format!(
            "fboard_plugin_lua_test_{}",
            std::time::SystemTime::now()
                .duration_since(std::time::UNIX_EPOCH)
                .map(|d| d.as_nanos())
                .unwrap_or(0)
        );
        runtime.block_on(async {
            sqlx::query(&format!(
                "CREATE TABLE {table} (id INT PRIMARY KEY, name VARCHAR(32), flag BOOLEAN, amount DOUBLE)"
            ))
            .execute(&pool)
            .await
            .expect("create temp table");
        });

        let state = build_state(&["db".into()], &[]).unwrap();
        state
            .load(&format!(
                r#"
                function handle()
                  local affected = fboard.db.execute(
                    "INSERT INTO {table} (id, name, flag, amount) VALUES (?, ?, ?, ?)",
                    {{ 1, "hello", true, 1.5 }}
                  )
                  local rows = fboard.db.query(
                    "SELECT id, name, flag, amount FROM {table} WHERE id = ?",
                    {{ 1 }}
                  )
                  fboard.db.execute("INSERT INTO {table} (id) VALUES (?)", {{ 2 }})
                  local null_row = fboard.db.query(
                    "SELECT id, name FROM {table} WHERE id = ?",
                    {{ 2 }}
                  )
                  return {{ affected = affected, rows = rows, null_row = null_row }}
                end
                "#
            ))
            .exec()
            .unwrap();
        let result = LuaPlugin::invoke(
            &state,
            "db",
            &json!({}),
            10_000,
            true,
            Some(db::PluginDb::new(pool.clone())),
            Some(rt),
        )
        .expect("live db roundtrip through Lua");

        assert_eq!(result["affected"], 1);
        assert_eq!(result["rows"][1]["name"], "hello");
        assert_eq!(result["rows"][1]["flag"], json!(true));
        assert_eq!(result["rows"][1]["amount"], 1.5);
        assert_eq!(result["null_row"][1]["id"], 2);
        // NULL column must be skipped by the row builder.
        assert!(
            result["null_row"][1].get("name").is_none(),
            "NULL column should not set a key; got {:?}",
            result["null_row"][1]
        );

        runtime.block_on(async {
            sqlx::query(&format!("DROP TABLE {table}"))
                .execute(&pool)
                .await
                .ok();
        });
    }
}
