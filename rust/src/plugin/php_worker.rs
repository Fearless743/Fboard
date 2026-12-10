//! PHP plugin worker subprocess pool.
//!
//! Protocol: one JSON object per line (`\n`-separated) on stdin/stdout.
//! Request:  `{"id":<u64>,"code":<string|null>,"method":<string>,"params":<any>,"config":<any>}`
//! Response: `{"id":<same>,"ok":true,"result":<any>}` or
//!           `{"id":<same>,"ok":false,"error":{"code":<any>,"message":<string>}}`
//! Each worker has a single in-flight request. Transport failures
//! (timeout, I/O error, EOF, malformed line, mismatched id) kill that
//! worker; it is respawned lazily on the next borrow. A well-formed
//! `ok:false` response is an application error and keeps the worker alive.
//! Lines are capped at `MAX_LINE_BYTES` (16 MiB, counting the newline)
//! in both directions, matching the PHP worker: oversize requests are
//! rejected locally without touching the worker, oversize responses
//! are a transport failure.

use std::process::Stdio;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::Arc;
use std::time::Duration;

use anyhow::{anyhow, bail, Context, Result};
use serde_json::{json, Value};
use tokio::io::{AsyncBufReadExt, AsyncWriteExt, BufReader};
use tokio::process::{Child, ChildStdin, ChildStdout, Command};
use tokio::sync::Mutex;
use tokio::time::timeout;

pub(crate) const MAX_LINE_BYTES: usize = 16 * 1024 * 1024;

const SHUTDOWN_GRACE: Duration = Duration::from_secs(2);
const SHUTDOWN_WRITE_TIMEOUT: Duration = Duration::from_secs(1);

#[derive(Clone, Debug)]
pub struct PhpWorkerConfig {
    pub bin: String,
    pub artisan: String,
    pub count: usize,
    pub timeout_ms: u64,
    pub boot_timeout_ms: u64,
}

#[derive(Clone, Debug)]
struct CommandSpec {
    program: String,
    args: Vec<String>,
}

struct Worker {
    child: Option<Child>,
    stdin: Option<ChildStdin>,
    stdout: Option<BufReader<ChildStdout>>,
}

impl Worker {
    fn is_alive(&mut self) -> bool {
        match self.child.as_mut() {
            Some(child) => matches!(child.try_wait(), Ok(None)),
            None => false,
        }
    }
}

async fn kill_worker(worker: &mut Worker) {
    if let Some(mut child) = worker.child.take() {
        let _ = child.kill().await;
        let _ = child.wait().await;
    }
    worker.stdin = None;
    worker.stdout = None;
}

async fn spawn_worker(spec: &CommandSpec) -> Result<Worker> {
    let mut cmd = Command::new(&spec.program);
    cmd.args(&spec.args)
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::inherit())
        .kill_on_drop(true);
    let mut child = cmd
        .spawn()
        .with_context(|| format!("spawn php worker: {} {:?}", spec.program, spec.args))?;
    let stdin = child
        .stdin
        .take()
        .ok_or_else(|| anyhow!("php worker stdin missing"))?;
    let stdout = child
        .stdout
        .take()
        .ok_or_else(|| anyhow!("php worker stdout missing"))?;
    Ok(Worker {
        child: Some(child),
        stdin: Some(stdin),
        stdout: Some(BufReader::new(stdout)),
    })
}

enum CallFailure {
    /// Nothing was sent to a usable worker; trying another slot is safe.
    BeforeSend(anyhow::Error),
    /// The request was sent (or an application-level error came back).
    AfterSend(anyhow::Error),
}

/// Read one `\n`-terminated line, refusing to buffer more than
/// `MAX_LINE_BYTES` (newline included). Returns `(bytes_read, line)`;
/// `bytes_read == 0` means EOF before any byte.
async fn read_bounded_line(stdout: &mut BufReader<ChildStdout>) -> Result<(usize, String)> {
    let mut buf: Vec<u8> = Vec::new();
    loop {
        let mut consume = 0usize;
        let mut done = false;
        {
            let available = stdout.fill_buf().await?;
            if available.is_empty() {
                done = true;
            } else if let Some(pos) = available.iter().position(|b| *b == b'\n') {
                let take = pos + 1;
                if buf.len() + take > MAX_LINE_BYTES {
                    bail!("php worker response line too large: exceeds {MAX_LINE_BYTES} bytes");
                }
                buf.extend_from_slice(&available[..take]);
                consume = take;
                done = true;
            } else {
                if buf.len() + available.len() > MAX_LINE_BYTES {
                    bail!("php worker response line too large: exceeds {MAX_LINE_BYTES} bytes");
                }
                buf.extend_from_slice(available);
                consume = available.len();
            }
        }
        if consume > 0 {
            stdout.consume(consume);
        }
        if done {
            break;
        }
    }
    let n = buf.len();
    let out = String::from_utf8(buf)
        .map_err(|e| anyhow!(e).context("php worker response is not valid utf-8"))?;
    Ok((n, out))
}

async fn request_raw(
    worker: &mut Worker,
    id: u64,
    code: Option<&str>,
    method: &str,
    params: Value,
    config: Value,
    dur: Duration,
) -> Result<Value> {
    let line = match serde_json::to_string(
        &json!({"id": id, "code": code, "method": method, "params": params, "config": config}),
    ) {
        Ok(line) => line,
        Err(e) => return Err(anyhow!(e).context("serialize php worker request")),
    };
    // Local rejection only: nothing written, worker stays alive.
    if line.len() + 1 > MAX_LINE_BYTES {
        return Err(anyhow!(
            "php worker request line too large: {} bytes (limit {MAX_LINE_BYTES})",
            line.len() + 1
        ));
    }

    let read_fut = async {
        let stdin = worker
            .stdin
            .as_mut()
            .ok_or_else(|| anyhow!("php worker stdin closed"))?;
        stdin.write_all(line.as_bytes()).await?;
        stdin.write_all(b"\n").await?;
        stdin.flush().await?;
        let stdout = worker
            .stdout
            .as_mut()
            .ok_or_else(|| anyhow!("php worker stdout closed"))?;
        anyhow::Ok(read_bounded_line(stdout).await?)
    };

    let resp_line = match timeout(dur, read_fut).await {
        Err(_) => {
            kill_worker(worker).await;
            return Err(anyhow!(
                "php worker request timed out after {}ms method={method}",
                dur.as_millis()
            ));
        }
        Ok(Err(e)) => {
            kill_worker(worker).await;
            return Err(e);
        }
        Ok(Ok((0, _))) => {
            kill_worker(worker).await;
            return Err(anyhow!("php worker closed stdout (EOF) method={method}"));
        }
        Ok(Ok((_, line))) => line,
    };

    let value: Value = match serde_json::from_str(&resp_line) {
        Ok(value) => value,
        Err(e) => {
            kill_worker(worker).await;
            return Err(anyhow!(e).context(format!(
                "php worker bad response line: {}",
                resp_line.trim()
            )));
        }
    };

    if value.get("id").and_then(Value::as_u64) != Some(id) {
        let got = value.get("id").cloned().unwrap_or(Value::Null);
        kill_worker(worker).await;
        return Err(anyhow!(
            "php worker response id mismatch: expected {id}, got {got}"
        ));
    }

    match value.get("ok").and_then(Value::as_bool) {
        Some(true) => Ok(value.get("result").cloned().unwrap_or(Value::Null)),
        Some(false) => {
            let msg = value
                .pointer("/error/message")
                .and_then(Value::as_str)
                .map(str::to_owned)
                .or_else(|| match value.get("error") {
                    Some(Value::String(s)) => Some(s.clone()),
                    Some(other) => Some(other.to_string()),
                    None => None,
                })
                .unwrap_or_else(|| "php worker returned ok:false".to_string());
            Err(anyhow!("php worker error: {msg}"))
        }
        None => {
            kill_worker(worker).await;
            Err(anyhow!(
                "php worker response missing ok field: {}",
                resp_line.trim()
            ))
        }
    }
}

fn ms_or_default(ms: u64, default_ms: u64) -> Duration {
    Duration::from_millis(if ms == 0 { default_ms } else { ms })
}

pub struct PhpWorkerPool {
    spec: CommandSpec,
    timeout_dur: Duration,
    boot_timeout: Duration,
    workers: Vec<Mutex<Worker>>,
    next_id: AtomicU64,
    closed: AtomicBool,
}

impl PhpWorkerPool {
    pub async fn start(cfg: PhpWorkerConfig) -> Result<Arc<Self>> {
        let args: Vec<&str> = vec![cfg.artisan.as_str(), "fboard:php-worker"];
        Self::start_with_command(
            &cfg.bin,
            &args,
            cfg.count,
            cfg.timeout_ms,
            cfg.boot_timeout_ms,
        )
        .await
    }

    /// Test/internal entry point with an explicit argv (e.g. `python3 <script>`).
    /// `start` is a thin wrapper: `bin artisan fboard:php-worker`.
    pub(crate) async fn start_with_command(
        program: &str,
        args: &[&str],
        count: usize,
        timeout_ms: u64,
        boot_timeout_ms: u64,
    ) -> Result<Arc<Self>> {
        let spec = CommandSpec {
            program: program.to_string(),
            args: args.iter().map(|s| s.to_string()).collect(),
        };
        let timeout_dur = ms_or_default(timeout_ms, 5000);
        let boot_timeout = ms_or_default(boot_timeout_ms, 5000);
        let boot_ids = AtomicU64::new(1);
        let mut raw: Vec<Worker> = Vec::with_capacity(count);
        for i in 0..count {
            let mut worker = match spawn_worker(&spec).await {
                Ok(worker) => worker,
                Err(e) => {
                    for started in &mut raw {
                        kill_worker(started).await;
                    }
                    return Err(e.context(format!("start php worker {i} failed")));
                }
            };
            let ping_id = boot_ids.fetch_add(1, Ordering::SeqCst);
            if let Err(req) = request_raw(
                &mut worker,
                ping_id,
                None,
                "ping",
                json!({}),
                json!({}),
                boot_timeout,
            )
            .await
            {
                kill_worker(&mut worker).await;
                for started in &mut raw {
                    kill_worker(started).await;
                }
                return Err(req.context(format!("php worker {i} boot ping failed")));
            }
            raw.push(worker);
        }
        Ok(Arc::new(Self {
            spec,
            timeout_dur,
            boot_timeout,
            workers: raw.into_iter().map(Mutex::new).collect(),
            next_id: boot_ids,
            closed: AtomicBool::new(false),
        }))
    }

    fn alloc_id(&self) -> u64 {
        self.next_id.fetch_add(1, Ordering::SeqCst)
    }

    async fn attempt_on(
        &self,
        worker: &mut Worker,
        id: u64,
        code: Option<&str>,
        method: &str,
        params: Value,
        config: Value,
    ) -> std::result::Result<Value, CallFailure> {
        if !worker.is_alive() {
            kill_worker(worker).await;
            let spawned = spawn_worker(&self.spec)
                .await
                .map_err(CallFailure::BeforeSend)?;
            *worker = spawned;
            let ping_id = self.alloc_id();
            if let Err(req) = request_raw(
                worker,
                ping_id,
                None,
                "ping",
                json!({}),
                json!({}),
                self.boot_timeout,
            )
            .await
            {
                let err = req.context("php worker respawn ping failed");
                kill_worker(worker).await;
                return Err(CallFailure::BeforeSend(err));
            }
        }
        request_raw(worker, id, code, method, params, config, self.timeout_dur)
            .await
            .map_err(CallFailure::AfterSend)
    }

    pub async fn call(
        &self,
        code: Option<&str>,
        method: &str,
        params: Value,
        config: Value,
    ) -> Result<Value> {
        if self.closed.load(Ordering::SeqCst) {
            bail!("php worker pool is closed");
        }
        let count = self.workers.len();
        if count == 0 {
            bail!("no php workers configured");
        }
        let id = self.alloc_id();
        let start = (id as usize) % count;

        // Prefer an idle worker; respawn-before-send failures fall through
        // to the next slot, sent requests are never retried elsewhere.
        let mut last_err: Option<anyhow::Error> = None;
        for offset in 0..count {
            let idx = (start + offset) % count;
            if let Ok(mut guard) = self.workers[idx].try_lock() {
                // Re-check after acquiring: close() may have marked the pool
                // closed (and already passed this slot) while a previous
                // slot's respawn was in flight. Never send on a closed pool.
                if self.closed.load(Ordering::SeqCst) {
                    bail!("php worker pool is closed");
                }
                match self
                    .attempt_on(&mut guard, id, code, method, params.clone(), config.clone())
                    .await
                {
                    Ok(value) => return Ok(value),
                    Err(CallFailure::BeforeSend(e)) => last_err = Some(e),
                    Err(CallFailure::AfterSend(e)) => return Err(e),
                }
            }
        }
        // All workers busy: queue on each in turn until one takes the request.
        for offset in 0..count {
            let idx = (start + offset) % count;
            let mut guard = self.workers[idx].lock().await;
            if self.closed.load(Ordering::SeqCst) {
                bail!("php worker pool is closed");
            }
            match self
                .attempt_on(&mut guard, id, code, method, params.clone(), config.clone())
                .await
            {
                Ok(value) => return Ok(value),
                Err(CallFailure::BeforeSend(e)) => last_err = Some(e),
                Err(CallFailure::AfterSend(e)) => return Err(e),
            }
        }
        Err(last_err.unwrap_or_else(|| anyhow!("no php worker available")))
    }

    // Retained public pool API for health checks/tests; boot uses request_raw directly.
    #[allow(dead_code)]
    pub async fn ping(&self) -> Result<()> {
        if self.closed.load(Ordering::SeqCst) {
            bail!("php worker pool is closed");
        }
        if self.workers.is_empty() {
            bail!("no php workers configured");
        }
        let mut last_err: Option<anyhow::Error> = None;
        for mutex in &self.workers {
            let mut guard = mutex.lock().await;
            if self.closed.load(Ordering::SeqCst) {
                bail!("php worker pool is closed");
            }
            let id = self.alloc_id();
            match self
                .attempt_on(&mut guard, id, None, "ping", json!({}), json!({}))
                .await
            {
                Ok(_) => return Ok(()),
                Err(CallFailure::BeforeSend(e)) | Err(CallFailure::AfterSend(e)) => {
                    last_err = Some(e)
                }
            }
        }
        Err(last_err.unwrap_or_else(|| anyhow!("no php worker available")))
            .context("all php workers ping failed")
    }

    pub async fn close(&self) {
        if self.closed.swap(true, Ordering::SeqCst) {
            return;
        }
        for mutex in &self.workers {
            let mut guard = mutex.lock().await;
            self.close_worker(&mut guard).await;
        }
    }

    async fn close_worker(&self, worker: &mut Worker) {
        let Some(mut child) = worker.child.take() else {
            worker.stdin = None;
            worker.stdout = None;
            return;
        };
        if matches!(child.try_wait(), Ok(Some(_))) {
            drop(child);
            worker.stdin = None;
            worker.stdout = None;
            return;
        }
        if let Some(mut stdin) = worker.stdin.take() {
            let id = self.alloc_id();
            let line = serde_json::to_string(
                &json!({"id": id, "code": Value::Null, "method": "shutdown", "params": {}, "config": {}}),
            )
            .unwrap_or_default();
            let _ = timeout(SHUTDOWN_WRITE_TIMEOUT, async {
                stdin.write_all(line.as_bytes()).await?;
                stdin.write_all(b"\n").await?;
                stdin.flush().await?;
                anyhow::Ok(())
            })
            .await;
            // stdin dropped here: EOF also signals exit to line readers.
        }
        match timeout(SHUTDOWN_GRACE, child.wait()).await {
            Ok(_) => {}
            Err(_) => {
                let _ = child.kill().await;
                let _ = child.wait().await;
            }
        }
        drop(child);
        worker.stdout = None;
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::path::{Path, PathBuf};
    static SEQ: AtomicU64 = AtomicU64::new(1);

    const FAKE_WORKER: &str = r##"
import json
import sys
import time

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
    elif method == "slow":
        time.sleep(5)
        resp = {"id": rid, "ok": True, "result": "slow-done"}
    elif method == "bad":
        print("this-is-not-json", flush=True)
        continue
    elif method == "mismatch":
        resp = {"id": (rid or 0) + 999, "ok": True, "result": "wrong-id"}
    elif method == "fail":
        resp = {"id": rid, "ok": False, "error": {"code": "boom", "message": "boom-fail"}}
    elif method == "huge":
        resp = {"id": rid, "ok": True, "result": "x" * (17 * 1024 * 1024)}
    else:
        resp = {"id": rid, "ok": False, "error": {"code": "unknown", "message": "unknown method"}}
    print(json.dumps(resp), flush=True)
"##;

    // Generation counter in argv[1]: the first two processes (pool boot)
    // answer ping normally; respawned processes hang on ping, simulating
    // a boot ping stuck in flight while close() runs concurrently.
    const FAKE_WORKER_HANG_RESPAWN_PING: &str = r##"
import json
import sys
import time

state_path = sys.argv[1] if len(sys.argv) > 1 else ""
gen = 1
if state_path:
    try:
        with open(state_path) as f:
            gen = int((f.read().strip() or "0")) + 1
    except Exception:
        gen = 1
    with open(state_path, "w") as f:
        f.write(str(gen))
hang_ping = gen > 2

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
        if hang_ping:
            time.sleep(30)
        resp = {"id": rid, "ok": True, "result": "pong"}
    elif method == "echo":
        resp = {"id": rid, "ok": True, "result": req.get("params")}
    else:
        resp = {"id": rid, "ok": False, "error": {"code": "unknown", "message": "unknown method"}}
    print(json.dumps(resp), flush=True)
"##;

    fn write_script(tag: &str, content: &str) -> PathBuf {
        let n = SEQ.fetch_add(1, Ordering::SeqCst);
        let path = std::env::temp_dir().join(format!(
            "fboard-php-worker-fake-{}-{tag}-{n}.py",
            std::process::id()
        ));
        std::fs::write(&path, content).expect("write fake worker script");
        path
    }

    fn write_fake_worker(tag: &str) -> PathBuf {
        write_script(tag, FAKE_WORKER)
    }

    async fn make_pool(script: &Path, count: usize, timeout_ms: u64) -> Arc<PhpWorkerPool> {
        let script_str = script.to_str().expect("script path utf8");
        PhpWorkerPool::start_with_command("python3", &[script_str], count, timeout_ms, 3000)
            .await
            .expect("start fake pool")
    }

    #[tokio::test]
    async fn ping_echo_and_app_error() {
        let script = write_fake_worker("basic");
        let pool = make_pool(&script, 2, 2000).await;
        pool.ping().await.expect("pool ping");

        let pong = pool
            .call(None, "ping", json!({}), json!({}))
            .await
            .expect("call ping");
        assert_eq!(pong, json!("pong"));

        let echoed = pool
            .call(
                Some("demo"),
                "echo",
                json!({"hello": "world", "n": 42}),
                json!({"k": "v"}),
            )
            .await
            .expect("call echo");
        assert_eq!(echoed, json!({"hello": "world", "n": 42}));

        let err = pool
            .call(Some("demo"), "fail", json!({}), json!({}))
            .await
            .expect_err("ok:false must map to error");
        assert!(
            err.to_string().contains("boom-fail"),
            "error must contain error.message: {err}"
        );

        // Application error must not kill the worker.
        let echoed = pool
            .call(Some("demo"), "echo", json!([1, 2, 3]), json!({}))
            .await
            .expect("echo after app error");
        assert_eq!(echoed, json!([1, 2, 3]));

        pool.close().await;
        let _ = std::fs::remove_file(&script);
    }

    #[tokio::test]
    async fn timeout_kills_worker_and_respawns_count1() {
        let script = write_fake_worker("timeout");
        let pool = make_pool(&script, 1, 300).await;

        let err = pool
            .call(None, "slow", json!({}), json!({}))
            .await
            .expect_err("slow must time out");
        assert!(
            err.to_string().contains("timed out"),
            "timeout error expected: {err}"
        );

        // count=1: the killed worker must be respawned lazily on next borrow.
        let echoed = pool
            .call(None, "echo", json!({"after": "timeout"}), json!({}))
            .await
            .expect("echo after timeout respawn");
        assert_eq!(echoed, json!({"after": "timeout"}));

        pool.close().await;
        let _ = std::fs::remove_file(&script);
    }

    #[tokio::test]
    async fn bad_line_and_id_mismatch_kill_and_respawn() {
        let script = write_fake_worker("badline");
        let pool = make_pool(&script, 1, 2000).await;

        let err = pool
            .call(None, "bad", json!({}), json!({}))
            .await
            .expect_err("bad line must error");
        assert!(
            err.to_string().contains("bad response line"),
            "bad line error expected: {err}"
        );
        let echoed = pool
            .call(None, "echo", json!({"after": "bad"}), json!({}))
            .await
            .expect("echo after bad line respawn");
        assert_eq!(echoed, json!({"after": "bad"}));

        let err = pool
            .call(None, "mismatch", json!({}), json!({}))
            .await
            .expect_err("id mismatch must error");
        assert!(
            err.to_string().contains("id mismatch"),
            "id mismatch error expected: {err}"
        );
        let echoed = pool
            .call(None, "echo", json!({"after": "mismatch"}), json!({}))
            .await
            .expect("echo after mismatch respawn");
        assert_eq!(echoed, json!({"after": "mismatch"}));

        pool.close().await;
        let _ = std::fs::remove_file(&script);
    }

    #[tokio::test]
    async fn close_stops_children_and_is_idempotent() {
        let script = write_fake_worker("close");
        let pool = make_pool(&script, 2, 2000).await;
        pool.ping().await.expect("ping before close");

        pool.close().await;
        pool.close().await;

        for mutex in &pool.workers {
            let guard = mutex.lock().await;
            assert!(
                guard.child.is_none(),
                "child must be exited/reaped after close"
            );
        }
        let err = pool
            .call(None, "echo", json!({}), json!({}))
            .await
            .expect_err("call after close must fail");
        assert!(err.to_string().contains("closed"), "got: {err}");
        assert!(pool.ping().await.is_err(), "ping after close must fail");

        let _ = std::fs::remove_file(&script);
    }

    #[tokio::test]
    async fn public_start_with_bin_and_artisan() {
        let script = write_fake_worker("public");
        let cfg = PhpWorkerConfig {
            bin: "python3".to_string(),
            artisan: script.to_str().expect("script path utf8").to_string(),
            count: 1,
            timeout_ms: 2000,
            boot_timeout_ms: 3000,
        };
        // Fake worker ignores the trailing `fboard:php-worker` argv.
        let pool = PhpWorkerPool::start(cfg).await.expect("public start");
        pool.ping().await.expect("public pool ping");
        let echoed = pool
            .call(None, "echo", json!({"via": "public"}), json!({}))
            .await
            .expect("public echo");
        assert_eq!(echoed, json!({"via": "public"}));
        pool.close().await;
        let _ = std::fs::remove_file(&script);
    }

    #[tokio::test]
    async fn oversize_request_rejected_without_killing_worker() {
        let script = write_fake_worker("bigreq");
        let pool = make_pool(&script, 1, 2000).await;
        let pid_before = {
            let guard = pool.workers[0].lock().await;
            guard.child.as_ref().and_then(|child| child.id())
        };
        assert!(pid_before.is_some(), "worker must have a pid at boot");

        let big = "x".repeat(MAX_LINE_BYTES + 1);
        let err = pool
            .call(None, "echo", json!({"blob": big}), json!({}))
            .await
            .expect_err("oversize request must be rejected locally");
        assert!(
            err.to_string().contains("request line too large"),
            "oversize request error expected: {err}"
        );

        // Same subprocess must survive: local rejection never wrote a line.
        let pid_after = {
            let guard = pool.workers[0].lock().await;
            guard.child.as_ref().and_then(|child| child.id())
        };
        assert_eq!(pid_before, pid_after, "worker must not be killed/respawned");
        let echoed = pool
            .call(None, "echo", json!({"after": "bigreq"}), json!({}))
            .await
            .expect("echo after oversize rejection on same worker");
        assert_eq!(echoed, json!({"after": "bigreq"}));

        pool.close().await;
        let _ = std::fs::remove_file(&script);
    }

    #[tokio::test]
    async fn oversize_response_kills_worker_and_respawns() {
        let script = write_fake_worker("bigresp");
        let pool = make_pool(&script, 1, 5000).await;

        let err = pool
            .call(None, "huge", json!({}), json!({}))
            .await
            .expect_err("oversize response must error");
        assert!(
            err.to_string().contains("response line too large"),
            "oversize response error expected: {err}"
        );

        // Worker was killed as a transport failure; next borrow respawns it.
        let echoed = pool
            .call(None, "echo", json!({"after": "bigresp"}), json!({}))
            .await
            .expect("echo after oversize response respawn");
        assert_eq!(echoed, json!({"after": "bigresp"}));

        pool.close().await;
        let _ = std::fs::remove_file(&script);
    }

    #[tokio::test]
    async fn concurrent_close_during_hung_respawn_ping_returns_closed() {
        let script = write_script("hangping", FAKE_WORKER_HANG_RESPAWN_PING);
        let state_path = script.with_extension("state");
        let _ = std::fs::remove_file(&state_path);
        let script_str = script.to_str().expect("script path utf8");
        let state_str = state_path.to_str().expect("state path utf8");
        let pool =
            PhpWorkerPool::start_with_command("python3", &[script_str, state_str], 2, 2000, 800)
                .await
                .expect("start pool with hanging respawn ping");

        // Both workers crash; the next call must respawn (gen 3) and its
        // boot ping hangs, holding that slot's mutex.
        for mutex in &pool.workers {
            let mut guard = mutex.lock().await;
            kill_worker(&mut guard).await;
        }
        let pool2 = Arc::clone(&pool);
        let call_handle =
            tokio::spawn(async move { pool2.call(None, "echo", json!({"x": 1}), json!({})).await });
        // Let the call enter the hung respawn ping, then close concurrently:
        // close shuts the other slot and blocks on the held one; when the
        // boot ping times out the call must see `closed`, never respawn
        // the slot close already passed.
        tokio::time::sleep(Duration::from_millis(300)).await;
        pool.close().await;
        let joined = tokio::time::timeout(Duration::from_secs(10), call_handle)
            .await
            .expect("concurrent call must finish")
            .expect("join concurrent call");
        let err = joined.expect_err("call racing close must fail, not succeed on a leaked worker");
        assert!(
            err.to_string().contains("closed"),
            "call racing close must return closed error, got: {err}"
        );
        for mutex in &pool.workers {
            let guard = mutex.lock().await;
            assert!(
                guard.child.is_none(),
                "no worker process may survive close (respawn-after-close leak)"
            );
        }

        let _ = std::fs::remove_file(&script);
        let _ = std::fs::remove_file(&state_path);
    }

    #[tokio::test]
    async fn start_failure_is_error() {
        let result = PhpWorkerPool::start_with_command(
            "/nonexistent/fboard-php-worker-test-bin-xyz",
            &[],
            1,
            1000,
            1000,
        )
        .await;
        assert!(result.is_err(), "missing binary must fail start");
    }
}
