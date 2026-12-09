# Fboard Rust 重构基线

本仓库是 Fboard 的 Rust 独立实现，Laravel/PHP 代码已移除：

- `rust/`：Fboard 核心 API（axum + sqlx/MySQL），兼容现有 `v2_*` schema 与 admin SPA API。
- `rust/src/plugin/`：插件门面、Rust 内置插件与 Lua 运行时。
- `plugins/`：用户 Lua 插件目录（`plugin.json` + `init.lua`）。

## 本次交付

### 已完成并在 MariaDB 11 上验证

- Sanctum 兼容认证：注册、登录、找回密码、邮件验证码、快速登录、token2Login。
- 用户中心：信息、改密、重置订阅密钥、订阅信息、流量日志、邀请、公告、知识库、工单、提现、礼品卡基础兑换。
- 套餐 / 订单 / 支付：
  - 多周期套餐 `prices` 解析与价格（分）计算；
  - 优惠券、VIP 折扣、余额抵扣、升级折抵、邀请返佣字段；
  - 免费订单直接开通；
  - 内置支付插件：`EPay`、`AlipayF2F`、`BTCPay`、`CoinPayments`、`Coinbase`、`MGate`；签名/验签与幂等入账已实现。
- 订阅：
  - 按权限组、流量、可见性筛选节点；虚拟节点继承父节点；
  - 动态端口、倍率、Shadowsocks 2022 密钥、REALITY 公钥规范化；
  - 内置输出插件渲染 General / Shadowsocks / Clash / Clash Meta / SingBox / Surge / Surfboard / Loon / QuantumultX / Stash / Shadowrocket；
  - 未移植的客户端格式回退到 General URI；
  - 订阅响应头 `subscription-userinfo` 等。
- 节点 / 机器 REST：
  - `handshake`、`config`、`user`、`push`、`report`、`alive`、`alivelist`、`status`；
  - server token 与 machine token 两种鉴权；
  - 流量写回用户与日统计，机器负载快照与历史。
- 管理端核心 CRUD：
  - 配置、邮件模板（列表/详情/保存/重置/测试）、套餐、权限组、路由、网络/证书模板、节点、协议定义、机器；
  - 用户、订单、支付、公告、工单、提现、优惠券、礼品卡模板/兑换码、知识库；
  - 统计概览、订单统计、流量排行、审计日志、流量重置日志；
  - 插件列表、启停、配置、动作、UI 扩展、上传。
- 静态托管：`/{secure_path}` 注入 `window.settings` 与 `/assets/admin/locales/*.js`；提供 `/settings.js`、`/settings.local.js`、`/locales/*`、`/images/*`、`/assets/admin`、`/plugins/{code}/...`。
- 订阅路径按 `subscribe_path` 设置注册（修复此前把动态段当作字面量、误吞 `/locales`、`/images` 请求的问题）。

### 本次生产基线（已完成）

以下每项均有代码/测试证据：验证列为单测名（`cargo test --manifest-path rust/Cargo.toml <name>`）或可复跑命令；无证据的项不列入已完成。

| 区域 | 状态 | env / 端点 | 验证 |
|------|------|------|------|
| 生产强校验与连接池 | 已完成 | `FBOARD_ENV=production` 时 `DB_PASSWORD` 非空且 ≠`change-me`、`APP_KEY` ≥16、`APP_URL` 必须 `https://`；`FBOARD_DB_MAX_CONNECTIONS`（默认 20，钳制 1..=200）/`FBOARD_DB_MIN_CONNECTIONS`（默认 0，≤max）/`FBOARD_DB_ACQUIRE_TIMEOUT_SECS`（默认 10，钳制 1..=120） | `production_rejects_missing_db_password`、`production_rejects_change_me_db_password`、`production_rejects_short_app_key`、`production_rejects_non_https_app_url`、`production_accepts_valid_values`、`db_max_connections_is_clamped_to_1_to_200`（`config.rs`） |
| 容器自动迁移开关 | 已完成 | `FBOARD_AUTO_MIGRATE=1` 时 `serve` 启动先自动 `migrate up`（空库可建表启动）；compose 示例默认开启 | `main.rs` `cfg.auto_migrate` 分支；空库启动后 `curl -fsS localhost:7001/readyz` |
| Redis 必达 | 已完成 | `FBOARD_REQUIRE_REDIS=1` 时 Redis 未配置/不可达以非零码退出，不降级单机 | 无 Redis 时 `FBOARD_REQUIRE_REDIS=1 cargo run --manifest-path rust/Cargo.toml -- serve` 退出码非 0 |
| 生产中间件 | 已完成 | 安全头 `Content-Security-Policy`/`X-Content-Type-Options: nosniff`/`Referrer-Policy`/`Permissions-Policy`/`X-Frame-Options: DENY`；gzip；30s 超时（`/ws` 豁免）；`CatchPanic` 转 500 信封；`x-request-id`；请求体上限 `FBOARD_BODY_LIMIT_BYTES`（默认 2MiB，下限 1024） | `curl -I localhost:7001/` 查响应头；超限请求返回 413；`rust/scripts/smoke.sh` 的 `version` 段 |
| CORS 白名单 | 已完成 | `FBOARD_CORS_ORIGINS` 精确 Origin 逗号分隔；留空不发 `Access-Control-Allow-Origin`，`*` 被过滤 | `cors_origins_parsing_trims_and_drops_empties`（`config.rs`） |
| 版本与指标端点 | 已完成 | `GET /version`（含 `version`/`git_sha`；`git_sha` 为编译期 `option_env!("FBOARD_GIT_SHA")`，未注入时为 `unknown`，Dockerfile builder 阶段在 `cargo build` 前以 `ARG GIT_SHA`→`ENV FBOARD_GIT_SHA` 注入）；`GET /metrics` 配置 `FBOARD_METRICS_TOKEN` 后需 `Authorization: Bearer <token>` 或 `x-metrics-token: <token>`（两种头任一正确均可），无/错 token 401 | `docker build -f rust/Dockerfile --build-arg GIT_SHA=<sha> -t fboard-rs .` 后 `curl localhost:7001/version` 的 `git_sha` 等于 `<sha>`；`rust/scripts/smoke.sh` 的 `version` 段断言 `version`/`git_sha` 字段存在且设 `FBOARD_EXPECT_GIT_SHA=<sha>` 时另断言相等，`metrics auth` 段断言无 token 401 且 Bearer 可访问 |
| 迁移 checksum 漂移检测 | 已完成 | `migrate up`（含自动迁移）前校验账本 `v2_rust_migrations.checksum`，不一致中止且不执行后续迁移；`migrate status` 输出 `DRIFT` | `checksum_status_detects_drift`（`migrate.rs`） |
| 缓存原子化与容量 | 已完成 | `MemoryCache::increment` 原子；上限 100000 条，超限拒绝新增但允许更新已存在项，先清理过期 | `increment_concurrent_is_exact`、`increment_of_expired_entry_restarts_at_one`、`capacity_rejects_new_key_but_allows_updates`、`purge_expired_keeps_live_entries_and_frees_capacity`（`cache.rs`） |
| token 最后使用节流 | 已完成 | `last_used_at` 每小时至多更新 1 次（`should_touch_last_used`） | `should_touch_last_used_boundaries`（`state.rs`） |
| Settings 严格加载 | 已完成 | `FBOARD_ENV=production` 时用 `Settings::load_strict`，库不可达启动失败而非静默空配置 | `load_strict_errors_when_db_unreachable`（`settings.rs`） |
| 插件注册表中毒恢复 | 已完成 | `PluginRegistry` RwLock 中毒后 `reload` 可恢复，不传染 panic | `recovers_from_poisoned_lua_lock`（`plugin/mod.rs`） |
| 上传解压上限 | 已完成 | 插件上传与解压：包 32MiB、单文件 32MiB、总量 64MiB（按实际读取字节计数，超限整文件不落盘）；symlink 逃逸条目跳过；路由层 `/plugin/upload` 放宽至 32MiB | `upload_size_limit_is_32mib`、`rejects_entry_over_limit_and_leaves_no_partial_file`、`rejects_cumulative_over_total_limit`、`symlink_parent_escape_is_skipped`、`extracts_lua_plugin_and_rejects_php`（`api/admin_content.rs`） |
| WS pong 超时与消息守卫 | 已完成 | ping 55s，130s 未收到 pong 断连（`WS_PONG_TIMEOUT`）；入站消息上限 1MiB（`WS_MAX_MESSAGE_BYTES`） | `peer_stale_boundary`（`ws.rs`） |
| Redis 重连退避 | 已完成 | pub/sub 重连指数退避 1s 起、封顶 60s | `backoff_delay_attempt_zero_is_one_second`、`backoff_delay_monotonic_non_decreasing_and_capped`（`ws_redis.rs`） |
| 调度 panic 隔离 | 已完成 | traffic 流量重置、remind 提醒邮件单轮以 `tokio::spawn` 执行，panic 只记日志并继续下一轮 | traffic 见 `traffic.rs` spawn 等待 `JoinHandle` 分支；remind 见 `spawned_panic_is_join_error_and_next_pass_runs`（`remind.rs`） |
| 容器与 compose 生产化 | 已完成 | Dockerfile `--locked` 构建、builder 阶段编译前注入 `GIT_SHA`→`ENV FBOARD_GIT_SHA`（供 `/version` 的 `option_env!` 烘焙正确 `git_sha`，runtime 阶段亦注入同名 ENV 并写入 OCI labels）、非 root、healthcheck；compose 密钥 `${VAR:?}` 必填、Redis `requirepass`、`read_only`+tmpfs、`no-new-privileges` | `docker build -f rust/Dockerfile --build-arg GIT_SHA=<sha> -t fboard-rs .` 后 `curl localhost:7001/version` 的 `git_sha` 等于传入 `<sha>`，且 `rust/scripts/smoke.sh` 的 `version` 段在设 `FBOARD_EXPECT_GIT_SHA=<sha>` 时断言相等；缺密钥时 `docker compose config` 报错 |
| CI 门禁 | 已完成 | `.github/workflows/rust.yml` 顺序门禁：`cargo fmt --check` → `cargo clippy -- -D warnings` → `cargo audit` → `cargo test` → release build；预置 MariaDB 11 service 与 `FBOARD_TEST_DATABASE_URL`，但当前测试代码未读取该变量、仅预留集成测试接入；镜像触发含 `rust-rewrite` 分支并注入 `GIT_SHA` | 以 `.github/workflows/rust.yml` 本身为准（门禁顺序与命令如左、本地同命令序列可复跑）；`rust/README.md`「测试」节仅列 `cargo test`/`cargo check`，不含 fmt/clippy/audit 门禁 |

### 既有能力状态（非未完成项）

| 区域 | 状态 | 说明 |
|------|------|------|
| WebSocket 实时同步 | 已实现（单实例 + 可选 Redis） | 机器/节点握手、全量同步、设备广播、内核操作与日志；Redis pub/sub 跨实例下发/同步/ack |
| 多实例协调 | 已实现 | Redis 分布式锁用于流量重置/提醒邮件；配置与插件失效广播；提醒去重跨实例 |
| 管理端统计排行/队列面板 | 已实现 | 统计接口返回真实聚合；队列面板返回 Horizon 兼容结构（Rust 核心不跑 Laravel 队列） |
| 机器升级/重启/日志 | 已实现 | 通过 WebSocket 下发内核启停/重启/升级并回传 ack/日志；离线机器返回明确错误 |
| 礼品卡复杂规则 | 已实现 | 余额/流量/设备/有效期/套餐/重置包、盲盒、节日加成、邀请返利、使用限制 |
| Telegram 功能插件 | 已实现 | Rust 内置 webhook、命令、工单与支付通知；已实测 |
| Lua 插件系统 | 已实现 | `plugins/<code>/plugin.json` + `init.lua`；支持启停/配置/UI/action/上传；sha256、VM 超时、HTTP 域名白名单 |
| 插件隔离 | 已实现 | 受限 Lua 状态（无 os/io/package/debug）、64MB 内存上限、HTTP 权限白名单 |
| 容器镜像 | 已实现 | `rust/Dockerfile` 多阶段构建 + `rust/docker-compose.example.yml`；CI 发布 GHCR 镜像，含 admin SPA 与 healthcheck |
| 支付插件 | 已实现 | EPay / AlipayF2F / BTCPay / CoinPayments / Coinbase / MGate |
| 邮件模板 | 已实现 | 内置 `resources/views/mail/default/*.html` 渲染、DB 覆盖、占位符默认值、邮件日志 |
| 到期/流量提醒 | 已实现 | `remind_mail_enable` 开启后后台每 30 分钟检查，24 小时内去重 |
| 后台高级节点批量替换 | 已实现 | 批量删除/重置/排序/字段替换/批量更新均已实现 |
| admin SPA 逐页回归 | 已完成基础回归 | Playwright 跑通 21 个页面与主要弹窗，0 控制台/网络错误；新增页面需继续覆盖 |

## 迁移与运维

```bash
cargo run --manifest-path rust/Cargo.toml -- migrate
cargo run --manifest-path rust/Cargo.toml -- migrate status
FBOARD_ALLOW_DESTRUCTIVE=1 cargo run --manifest-path rust/Cargo.toml -- migrate down
```

迁移带 checksum 漂移保护：已应用版本与当前迁移 SQL 不一致时 `migrate up` 中止（不执行后续迁移），`migrate status` 显示 `DRIFT`；处置见 `rust/README.md` 生产手册第 6 节，不要手改账本 checksum。`FBOARD_AUTO_MIGRATE=1` 时 `serve` 启动自动迁移（见上表）。`/healthz`、`/readyz`、`/metrics`、`/version` 分别用于存活、就绪、Prometheus 基础指标与版本核对。

## 运行

```bash
cp rust/.env.example .env.rust
set -a && . ./.env.rust && set +a

cargo run --manifest-path rust/Cargo.toml -- migrate
cargo run --manifest-path rust/Cargo.toml -- serve
```

## 验收脚本（手动）

```bash
# 登录
curl -s -X POST localhost:7001/api/v1/passport/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"admin12345"}'

# 套餐 / 订阅
curl -s localhost:7001/api/v1/guest/plan/fetch
curl -s localhost:7001/s/<token> -A 'v2rayN/6.31' | base64 -d
curl -s localhost:7001/s/<token> -A 'Clash/1.18'
curl -s localhost:7001/s/<token> -A 'sing-box/1.10'

# 节点
curl -s 'localhost:7001/api/v2/server/handshake?token=<server_token>&node_id=1'
curl -s 'localhost:7001/api/v2/server/user?token=<server_token>&node_id=1'
curl -s -X POST 'localhost:7001/api/v2/server/push?token=<server_token>&node_id=1' \
  -H 'Content-Type: application/json' -d '{"1":[1024,2048]}'
```

## 直接替换上线检查清单

替换旧 Laravel 面板时按本节逐项打勾。本节与 `rust/README.md`「生产替换上线手册」第 1–8 节互补、主题不同、互见，不重复长文：本节覆盖上线当下逐项核对（备份与维护窗、密钥、迁移状态、反代、多实例、回滚点、冒烟、不轮换 token），README 手册覆盖各步操作细节（命令、两种数据库拓扑与启动路径、反代示例、回滚步骤）；README 手册第 8 节「已知限制清单」与下节「未做项」亦主题不同——前者覆盖无自动 DB 备份、Lua 宿主 API 边界、单实例内存缓存不跨实例共享、`migrate down` 删表风险，后者覆盖远程节点 TTL 指标、Lua SDK/示例、admin SPA 新增页回归、schema 列级差异校验，两处互见、不要混为同一清单。

- [ ] 已备份旧库并验证可恢复（README 第 1 节）
- [ ] 维护窗内停旧面板写入，在途支付回调落库后再切流（第 1 节）
- [ ] 密钥就绪：`DB_PASSWORD`/`FBOARD_METRICS_TOKEN` 强口令、`APP_KEY` 沿用旧面板值；`FBOARD_ENV=production` 强校验通过；用 compose 时 `MARIADB_ROOT_PASSWORD`/`MARIADB_PASSWORD`/`REDIS_PASSWORD` 齐全（第 2 节、`rust/.env.example`）
- [ ] `migrate status` 无 `DRIFT`；首次启动已二选一执行显式 `migrate` 或开 `FBOARD_AUTO_MIGRATE=1`（第 3 节）
- [ ] 反代已终止 TLS、`/ws` 透传 Upgrade、`/metrics` 不对公网开放（第 4 节）
- [ ] 多实例已配 `REDIS_URL` 与 `FBOARD_REQUIRE_REDIS=1`；已知登录限流/邮箱验证码等内存缓存不跨实例共享的限制已接受或只跑单实例（第 5 节）
- [ ] 旧镜像已留回滚标签 + DB 备份回滚点（第 6 节）
- [ ] 冒烟通过：`GET /healthz`、`/readyz`、`/version`、`GET /metrics`（配置 `FBOARD_METRICS_TOKEN` 时带 `Authorization: Bearer <token>` 或 `x-metrics-token: <token>`），订阅与节点 handshake 正常（第 7 节、`rust/scripts/smoke.sh`）
- [ ] 未轮换 token：Sanctum 兼容 `sha256(plain)`、节点/机器 token 沿用旧值，旧客户端无需改配置（第 1 节）

## 下一步建议（未做项）

本次已覆盖从本节删除：容器自动 `migrate` 开关、checksum 漂移检测、CI fmt/clippy/audit 门禁、Redis 重连退避、调度 panic 隔离均已完成（见上表）。

1. 远程节点 TTL 监控指标——未做：本轮未扩展 `/metrics` 指标面，仍只有进程/WS/Redis 基础指标。
2. Lua 插件 SDK/示例与更多订阅输出、加密兼容性测试——未做：不在本次生产基线任务范围。
3. admin SPA 新增页面与写操作回归——未做：既有 21 页基础回归已记录，新增页面仍需人工 Playwright 覆盖（Lua 上传/解压已补单测，启用流程未补，见上表上传解压上限行）。
4. schema 列级差异校验——未做：当前仅账本 checksum 漂移检测，列级差异不自动调和，上线前须在备份库先跑 `migrate status` 与冒烟（README 第 3 节）。
