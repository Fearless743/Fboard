# Fboard Rust Core

Fboard 面板的 Rust 重构核心。保留 `v2_*` MySQL 表结构、HTTP API、admin SPA 与旧客户端兼容；插件以编译进二进制的原生插件与 **Lua** 为主，存量 PHP 插件为可选兜底层（完整 Laravel 常驻 worker 进程池，默认禁用，不引入 PHP 运行时依赖、Composer 或动态库到 Rust 核心，见「PHP worker」）。

```
                    ┌──────────────────────────────┐
  admin SPA ───────▶│  fboard (Rust / axum)        │
  client app ──────▶│  · /api/v1 /api/v2           │
  fboard-node ─────▶│  · Sanctum 兼容 token        │
                    │  · 订阅生成 / 订单 / 支付     │
                    └──────────┬───────────────────┘
                               │ 进程内调用
                    ┌──────────▼───────────────────┐
                    │ plugin runtime               │
                    │  · Rust 内置核心插件          │
                    │  · Lua 用户插件 (plugins/)    │
                    └──────────────────────────────┘
```

## 设计基线

- **数据库**：沿用 `v2_*` 表与字段（`rust/migrations/001_schema.sql` 全量建表；`002_first_purchase.sql` 幂等加列，见「迁移」）。
- **认证**：Sanctum 兼容。`personal_access_tokens.token = sha256(plain)`，客户端仍收到 `Bearer <plain>`。
- **密码**：兼容 `bcrypt` 以及历史 `md5` / `sha256` / `md5salt` / `sha256salt`。
- **响应**：`{status, message, data, error}`，admin SPA 与旧客户端无需改动。
- **插件**：核心支付/协议/输出/Telegram 编译进二进制；第三方插件优先是 `plugins/<code>/` 下的 Lua 脚本，存量 PHP 插件经可选的 Laravel worker 进程池兜底（原生 > Lua > PHP，见「PHP worker」）。
- **实时通道**：内置 `/ws` WebSocket（机器/单节点两种鉴权）；配置 Redis 后支持多实例广播、远程节点同步、设备快照与 ack 聚合。

## 快速开始

```bash
cp rust/.env.example .env.rust
set -a && . ./.env.rust && set +a

# 建表（可重复执行）
cargo run --manifest-path rust/Cargo.toml -- migrate
cargo run --manifest-path rust/Cargo.toml -- migrate status
```

# 回滚（危险，会删除表，需要显式确认）
FBOARD_ALLOW_DESTRUCTIVE=1 cargo run --manifest-path rust/Cargo.toml -- migrate down

# 启动
cargo run --manifest-path rust/Cargo.toml -- serve
```

迁移版本：`001_schema.sql` 建表（`CREATE TABLE IF NOT EXISTS`，可重复执行）；`002_first_purchase.sql`
为 `v2_user` 幂等加列 `is_first_purchase`（`TINYINT(1) NOT NULL DEFAULT 1`，返佣判定用）：
加列走 `information_schema.COLUMNS` 守卫 + `PREPARE`/`EXECUTE`（列存在即跳过，不使用 MySQL
不支持的 `ADD COLUMN IF NOT EXISTS`），随后两处回填 `UPDATE` 把非首购用户写为 0，重复执行
无副作用；该迁移独立执行，仅依赖 001 建出的 `v2_user`/`v2_order`/`v2_commission_log` 三表，
与 001 的 checksum 校验值不产生耦合（checksum 只记录自身 SQL）。回滚为 `DROP COLUMN
is_first_purchase`（账本表 `v2_rust_migrations` 记录版本，漂移保护见生产手册第 3 节）。

默认监听 `0.0.0.0:7001`。admin SPA 产物可选，目录默认 `public/assets/admin`；未构建时 `/{secure_path}` 返回说明页，API 不受影响。

## 环境变量

| 变量 | 说明 |
|------|------|
| `DB_CONNECTION` | 必须是 `mysql` / `mariadb` |
| `DB_HOST` `DB_PORT` `DB_DATABASE` `DB_USERNAME` `DB_PASSWORD` | 数据库连接 |
| `APP_URL` | 订阅、支付回调等生成的站点地址 |
| `APP_KEY` | 用于计算默认 `secure_path`（与旧面板一致） |
| `FBOARD_LISTEN` | 监听地址，默认 `0.0.0.0:7001` |
| `FBOARD_PLUGIN_DIRS` | Lua 插件目录，默认 `plugins`，逗号分隔 |
| `FBOARD_PHP_WORKER_BIN` / `FBOARD_PHP_WORKER_APP` / `FBOARD_PHP_WORKER_COUNT` / `FBOARD_PHP_WORKER_TIMEOUT_MS` / `FBOARD_PHP_PLUGIN_DIRS` | PHP worker 五变量（存量 PHP 插件兼容池），默认禁用、纯 Rust/Lua 不受影响，见「PHP worker」 |
| `REDIS_URL` / `REDIS_HOST` | 可选，多实例 WebSocket 广播与跨实例设备/ack/日志同步 |
| `FBOARD_ADMIN_DIST` | admin 产物目录，默认 `public/assets/admin` |
| `FBOARD_UPLOAD_DIR` | 上传目录，默认 `storage/app` |
| `FBOARD_ALLOW_DESTRUCTIVE` | 执行 `migrate down` 必须设为 `1` |
| `FBOARD_TEST_DATABASE_URL` | 运行数据库集成测试时使用，未设置则跳过 |
| `DB_PASSWORD_FILE` / `APP_KEY_FILE` / `REDIS_PASSWORD_FILE` / `FBOARD_METRICS_TOKEN_FILE` | 密钥文件回退：对应直填项非空优先，未设/空时读文件（仅去尾随 CR/LF），不可读启动失败（见手册第 2 节） |
| `FBOARD_DB_SSL_MODE` | MySQL TLS 模式：`disable`（默认）/`prefer`/`require`/`verify-ca`/`verify-full`，非法值启动失败（见手册第 2 节） |
| `REDIS_TLS` | `1`/`true` 时 Redis 改用 `rediss://`，服务端须为 TLS 端口（见手册第 2 节） |
| `FBOARD_LOG_FORMAT` | `json` 时结构化 JSON 日志，缺省其他值文本日志；级别仍由 `FBOARD_LOG` 控制（见手册第 2 节） |

## 内置功能

- **支付**：`EPay`、`AlipayF2F`、`BTCPay`、`CoinPayments`、`Coinbase`、`MGate`，包含签名、异步通知验签与幂等入账。
- **协议定义**：Shadowsocks、VMess、VLESS、Trojan、Hysteria、TUIC、AnyTLS、SOCKS、Naive、HTTP、Mieru、ShadowQUIC、Sudoku、TrustTunnel、MASQUE 等节点字段与 node config builder。
- **订阅输出**：General、Shadowsocks (SIP008)、Clash、Clash Meta、Sing-Box、Surge、Surfboard、Loon、Quantumult X、Stash、Shadowrocket。
- **Telegram**：`/start`、`/bind`、`/traffic`、`/getlatesturl`、`/unbind`、工单与支付通知。
- **管理端**：配置、套餐、用户、订单、支付、节点、机器、协议定义、插件、统计、公告、工单、优惠券、知识库、提现、流量重置。

## Lua 插件

目录结构：

```
plugins/
  my-plugin/
    plugin.json
    init.lua
    README.md      # 可选
    public/        # 可选静态文件
```

`plugin.json`：

```json
{
  "code": "my_plugin",
  "name": "My Plugin",
  "type": "feature",
  "version": "1.0.0",
  "description": "示例插件",
  "author": "you",
  "entry": "init.lua",
  "methods": [],
  "flags": [],
  "permissions": ["http", "db"],
  "http_allowlist": ["example.com"],
  "timeout_ms": 5000,
  "sha256": "optional sha256 of init.lua",
  "form": {
    "enabled": {
      "type": "boolean",
      "default": true,
      "label": "启用"
    }
  }
}
```

- `type`：`payment`、`protocol`、`output`、`feature`。
- `methods`：支付插件可接受的 `v2_payment.payment` 名称。
- `flags`：自定义订阅输出匹配的客户端 UA 关键字。
- `permissions`：`http` 允许 `fboard.http.request`；`db` 允许 `fboard.db.query` / `fboard.db.execute`；`*` 允许全部 host 能力。
- `http_allowlist`：可选的 HTTP 域名白名单，支持 `example.com` / `.example.com`。
- `timeout_ms`：单次调用超时，默认 5000ms；通过 Lua VM hook 强制执行。
- `sha256`：可选的 `init.lua` 完整性校验。
- `form`：管理端配置表单，格式与旧面板一致。

`init.lua` 必须定义：

```lua
function handle(method, params)
  if method == "action.execute" then
    return { ok = true, action = params.action }
  end
  return nil
end
```

宿主会在 `params` 中注入 `_config`、`_settings`、`_app_url`。常用方法：

- `payment.form` / `payment.pay` / `payment.notify`
- `protocol.definitions`
- `subscribe.render`
- `server.config`
- `hook.filter`（返回 `{ value = ... }`）
- `plugin.ui` / `plugin.ui.nav` / `action.execute`
- `telegram.webhook` / `telegram.ticket_notify` / `telegram.payment_notify`

### 宿主 API

```lua
fboard.json.encode(value)
fboard.json.decode(text)

fboard.crypto.md5(text)
fboard.crypto.sha256(text)
fboard.crypto.hmac_sha256(key, data)
fboard.crypto.base64_encode(text)
fboard.crypto.base64_decode(text)
fboard.crypto.url_encode(text)

fboard.now()
fboard.uuid()
fboard.log("info", "message")

-- 需要 plugin.json permissions 包含 "http"
local resp = fboard.http.request({
  method = "POST",
  url = "https://example.com/api",
  headers = { ["Content-Type"] = "application/json" },
  body = fboard.json.encode({ hello = "world" }),
  timeout = 15,
})
-- resp = { status = 200, body = "...", headers = {...} }
```

需要 `permissions` 包含 `db`（或 `*`），参数为按序绑定的数组表（绝不拼接 SQL）；
仅单条语句，禁止注释与多条语句；错误只回语句校验原因，不回显参数值：

```lua
-- fboard.db.query 仅允许 SELECT/WITH，结果集上限 500 行、单次查询 5s 超时
local rows = fboard.db.query("SELECT id, email FROM v2_user WHERE id = ?", { 1 })
-- rows = { { id = 1, email = "a@example.com" }, ... }（NULL 列不写入行表）

-- fboard.db.execute 仅允许 INSERT/UPDATE/DELETE，返回受影响行数
local affected = fboard.db.execute("UPDATE v2_user SET balance = balance + ? WHERE id = ?", { 100, 1 })
```

本机示例见 `plugins/demo`：`plugin.json` 声明 `permissions: ["db"]`，`init.lua` 的 `db.ping`
方法执行 `SELECT 1 AS ok` 并返回 `{ ok = true, rows = 1, first_ok = 1 }`（失败时
`{ ok = false, error = ... }`）；复制到 `plugins/` 后在管理端启用即可调用。

Lua 状态仅加载 `string` / `table` / `math` / `utf8` / `coroutine`，不提供 `os`、`io`、`package`、`debug`；内存上限 64MB。插件在独立状态中执行，调用放入 blocking 线程，避免阻塞 Tokio worker。

插件启用/停用、配置和上传在管理端完成；上传 zip 允许 `.lua`、`.json`、静态资源，解压后自动重新扫描。内置插件不可删除。

## PHP worker（存量 PHP 插件兼容，v1）

可选兜底层：完整 Laravel 应用以常驻 CLI 子进程池运行存量 PHP 插件（非 FPM、非每请求启动、不用 Octane），Rust 核心与 Lua 不依赖它。**默认禁用**——未设 `FBOARD_PHP_WORKER_APP` 或 `FBOARD_PHP_WORKER_COUNT=0` 时不启动池，纯 Rust/Lua 部署不受影响。

### 架构与调用链

```
serve (rust/src/main.rs: load_with_php)
  -> PhpWorkerPool (rust/src/plugin/php_worker.rs)
       count 个子进程, stdio 逐行 JSON, 每 worker 同时仅一个在途请求
  -> php artisan fboard:php-worker
       (Fboard/app/Console/Commands/PhpPluginWorkerCommand.php)
  -> PhpWorkerDispatcher (Fboard/app/Services/Plugin/PhpWorkerDispatcher.php)
  -> PluginManager / HookManager / PaymentInterface / AbstractProtocol
```

- Rust 侧：`PhpPluginAdapter`（`rust/src/plugin/php.rs`）按插件目录下 `config.json`（`code`/`name`/`type`/`version`/`description`/`author`，表单字段读 `config`、兼容 Lua 式 `form`）注册为普通 `NativePlugin`，`call` 把方法与 `params` 透传给池，插件配置以请求独立字段 `config` 传入（不注入 `_config`）；`payment_methods()` 仅当 `type=payment` 时返回自身 `code`。单个坏 `config.json` 跳过并 `warn`，不阻断其余插件加载。
- 协议：一行一请求/响应（`16 MiB` 行上限，双向一致），请求 `{"id":<u64>,"code":<string|null>,"method":<string>,"params":<any>,"config":<any>}`，响应 `{"id":<同>,"ok":true,"result":<any>}` 或 `{"id":<同>,"ok":false,"error":{"code":<any>,"message":<string>}}`；启动探活为 `ping`（回 `pong`），停机为命令层保留方法 `shutdown`（池 `close()` 发送）。PHP 侧日志走 STDERR，禁止污染 STDOUT。
- Registry：`PluginRegistry::load_with_php(cfg, pool)` 在 `main.rs` 接线时注入池；池为 `None` 时行为与纯 Rust/Lua 一致。

### 同宿主部署要求

PHP worker 是本机子进程，**无法远程连接**，须与 Rust 面板同宿主、同文件系统部署：

- **PHP CLI ≥ 8.3**（Laravel 应用 `composer.json` 的 `"php": "^8.3"`；官方 Fboard Docker 镜像为 php 8.5），由 `FBOARD_PHP_WORKER_BIN` 指向；扩展最低要求是 `pdo_mysql`（Laravel 连同一 MySQL 的 `v2_*` 表），`pcntl` 建议安装（命令层以 `function_exists`/`extension_loaded` 守卫注册 SIGTERM/SIGINT 处理，无它信号处理降级，池停机超宽限仍强制终止）。其余平台要求以 Laravel 应用自身 `composer.json` 为准；官方 Fboard Docker 基础镜像内置 `redis`/`pdo_mysql`/`pdo_sqlite`/`swoole` 并另装 `bcmath`/`pcntl`/`zip`，但 worker 是普通 CLI 进程，不需要 swoole/Octane，也不要为它起 FPM/Octane。
- **完整 Laravel 应用目录**（`FBOARD_PHP_WORKER_APP`）：含可被 PHP 执行的 `artisan`（启动前做存在性检查）、已 `composer install` 的 `vendor/`、应用 `.env`（指向与 Rust 同一数据库，`PluginManager` 据 `v2_plugins` 等表判断哪些插件已启用）、插件目录（默认 `<app>/plugins`，或 `FBOARD_PHP_PLUGIN_DIRS` 指定的目录）可读。Rust 进程用户须对 PHP 二进制、`artisan` 与插件目录可读/可执行。
- **专用低权限 DB 账号（建议）**：worker 用 Laravel 应用 `.env` 的 DB 连接（与 Rust 的 `DB_*` 可为不同账号、指向同一库）；给它建专用账号、只授该库所需权限，不要用 root 或 Rust 主账号正文口令共用。
- **镜像注意**：仓库自带 Rust 镜像（`rust/Dockerfile`，debian-slim）不含 PHP；在容器内启用须自带 PHP CLI 并挂载完整 Laravel 应用，不能靠现有镜像直接打开开关。裸机同宿主部署无此限制。

### env 五变量

与 `rust/.env.example` 的 PHP worker 段及 `config.rs` 解析一致（`parse_usize_clamped` / `parse_u64_clamped` / `parse_php_plugin_dirs` / `php_worker_artisan()`）：

| 变量 | 默认 | 说明 |
|------|------|------|
| `FBOARD_PHP_WORKER_BIN` | `php` | PHP 解释器；未设/空回落 `php` |
| `FBOARD_PHP_WORKER_APP` | 未设（`None`） | Laravel 应用根；worker 命令为 `<app>/artisan`（`php_worker_artisan()`）。未设/空时以 info 日志禁用池（`count>0` 也不启动） |
| `FBOARD_PHP_WORKER_COUNT` | `2`，钳 `0..16` | worker 进程数；`0` 禁用（info 日志）；空/非法回落 `2` |
| `FBOARD_PHP_WORKER_TIMEOUT_MS` | `5000`，钳 `100..60000` | 单请求超时；空/非法回落 `5000`。启动探活超时不是 env，由 `main.rs` 固定 `boot_timeout_ms=30_000` |
| `FBOARD_PHP_PLUGIN_DIRS` | 未设时 `[<app>/plugins]`（`APP` 未设则空） | 逗号分隔多个；已设（含空串）按逗号解析、去空白与空项，空结果为无插件目录 |

### v1 方法覆盖与明确排除

Dispatcher（`PhpWorkerDispatcher::dispatch`）按 method 分发，未知 method 返回结构化错误：

| method | params | PHP 侧入口 |
|--------|--------|------------|
| `ping` | — | 本地回 `"pong"` |
| `hook.filter` | `{hook, value, args}` → `{value}` | `HookManager::filter`（`app/Services/Plugin/HookManager.php`） |
| `hook.action` | `{hook, args}`，回传 `args` | `HookManager::call`（核心无返回值，回传入参） |
| `payment.pay` | `{config, order}` | 已启用支付插件的 `PaymentInterface::pay($order)` |
| `payment.notify` | `{config, params, raw_body, headers}` | `PaymentInterface::notify` 只取内层 `params.params`，其余键不透传 |
| `payment.form` | `{config}` | `PaymentInterface::form()` |
| `subscribe.render` | `{user, servers, flag, client{name,version}, …}` → `{body[, content_type]}` | `AbstractProtocol` 子类 `handle()` |
| `action.execute` | `{action, params}` | `HookManager::filter('plugin.action.execute.{code}.{action}', [], params)` |

聚合语义：`hook.filter` 带 `code=null` 为全局触发（PHP 侧 boot 全部已启用插件后走 `HookManager::filter`），Rust 侧 `filter_hook` 对 PHP 插件**只发一次**聚合调用（逐插件循环跳过 PHP 插件，防双触发），`hook.filter` 的链式结果经聚合回写后作为当前值。

明确排除（v1 的 PHP 路径不存在，Registry 对 PHP `code` 直接跳过）：

- `protocol.definitions`：PHP 协议插件不参与协议定义合并（内置 `core_protocols` 与 Lua 路径不受影响）；注意 `subscribe.render` 仍可达，输出渲染不等于协议定义。
- `server.config`：PHP 插件不接管节点配置生成。
- `plugin.ui` / `plugin.ui.nav`：PHP 插件不提供管理端 UI 扩展与导航项。

GrpcGateway 独立进程说明：`plugins/GrpcGateway` 是独立进程插件——其 `Plugin::boot()` 为空实现（注释「gRPC 是独立进程，不随 HTTP 请求启动」），仅 `install()` 注册 `GrpcServerCommand`（artisan 命令 `plugin:grpc:server`）。worker 池既不启动也不托管它；需要时在 Laravel 应用侧用 supervisor/systemd 单独拉起该命令，与 Rust 池无关（其 proto 由 REST 路由扫描生成，指向 Rust 核心时须另行验证路由覆盖，不要默认等价旧面板的 REST 面）。

### 共存优先级

`PluginRegistry::all()` 顺序为 builtin（原生编译）> Lua > PHP，`get()` 取首个命中，同 `code` 只生效一个：

- 注册时同 `code` 与 builtin/Lua 冲突的 PHP 插件被跳过并 `warn`（`PHP plugin conflicts with a native plugin; ignored`）；PHP 目录内同 `code` 重复亦忽略后者。支付解析 `resolve_payment` 按同一顺序，故原生/Lua 优先、PHP 兜底。
- 结论不变：**原生 > Lua > PHP**。存量 PHP 插件与同名 Lua/内置插件并存时不要指望 PHP 版本生效。

### 失败降级

- **池启动失败不阻断核心**：`main.rs` 对 `COUNT=0` / `APP` 未设为 info 禁用、对 `artisan` 不存在与 `PhpWorkerPool::start` 失败为 `warn` 并置 `None` 继续启动（与 `FBOARD_REQUIRE_REDIS=1` 的 fail-fast 不同），只少 PHP 插件、不退出。
- **超时杀重启**：单请求超 `TIMEOUT_MS`、读写错误、EOF、坏行、`id` 不符或响应超 16 MiB 均杀该 worker，下次借用时惰性重生并 `ping` 探活；已发送的请求不重试到其他 worker，发送前失败才换槽位尝试。`ok:false` 是端到端应用错误（错误信息取 `error.message`），不杀 worker。请求行超 16 MiB 在 Rust 本地直接拒绝、不触碰 worker。
- **聚合 hook 失败 fail-open**：聚合 `hook.filter` 调用出错只 `warn` 并保留当前值继续走（与逐插件失败同口径），不中断订阅/配置生成。
- **停机**：`serve` 返回后 `pool.close()` 经 `shutdown` 通知各 worker 退出，2 秒宽限未退强制终止，再关 DB 连接池。

## 运维端点

- `GET /healthz`：进程存活检查，不依赖数据库。
- `GET /readyz`：数据库 `SELECT 1` + 迁移账本检查（drift/pending 或账本查询失败均 503，见手册第 7 节）。
- `GET /metrics`：Prometheus 文本格式的基础指标（运行时间、DB、用户数、插件数、WS 连接数、Redis 状态、DB 连接池 size/idle、进程 RSS）。

配置 `REDIS_URL` 后：

- 登录限流、邮箱验证码等共享缓存（`SharedCache`）进 Redis、跨实例一致；未接 Redis 时回退单机内存（见手册第 5 节）。
- 流量重置与提醒邮件使用 Redis 分布式锁，多实例只执行一次。
- 配置保存、插件上传/删除会通过 Redis 广播失效事件，其他实例自动刷新。
- WebSocket 跨实例广播继续使用 Redis pub/sub。

### 队列与统计口径

四个系统端点均为真实计数（直接查 `failed_jobs` 等表），但 Rust 核心不跑 Laravel 队列：
`waiting`/`active`/`delayed`/`processes`/`jobsPerMinute` 恒为 0（无可观测的 pending job）。

- `/system/getSystemStatus`：`runtime` 为 `"rust"`，`users` 为 `v2_user` 实数；`schedule`
  取缓存键 `SCHEDULE_LAST_CHECK_AT`（流量重置调度器每 60s 写入、TTL 300s，`now - 120 < ts`
  判定新鲜，缺失或不可解析时降级为 `false`）；`php_version`/`laravel_version`/`horizon`
  为 `null`，`memory`/`cpu` 为 `null`。
- `/system/getQueueStats`：`failedJobs`/`recentJobs`（`failed_at >= now - 7 天`）/`failed`
  为 `failed_jobs` 真实计数；`wait` 为空表，`periods` 固定 `recentJobs: 1`（分钟）/
  `failedJobs: 10080`（周）。
- `/system/getQueueWorkload`：按 `queue` 名聚合 `failed_jobs`（`connection` 维度折叠，
  按 name 排序）；`length` 恒为 0（无 pending job），`wait` 退化为该队列的 failed 计数。
- `/system/getHorizonFailedJobs`：分页 `current` 默认 1、`page_size` 钳制在 10..=100
  （默认 20，非数字按缺失处理），列表取 `id, connection, queue, LEFT(exception, 500),
  failed_at` 倒序，信封 `{data, total, current, page_size}` 与 PHP 逐字段一致。
- 排行榜 `stat_ranking` 含上期对比 `previousValue`/`change`（`pct_change` 一位小数，
  上期无流量时为 0）。

## 容器部署

```bash
# 可选：先构建 admin SPA，产物写入 public/assets/admin
cd ../admin && FBOARD_PUBLIC_ASSETS_DIR=../Fboard-rs/public/assets/admin bun run build
cd ../Fboard-rs

docker build -f rust/Dockerfile -t fboard-rs .
docker compose -f rust/docker-compose.example.yml up -d

# 首次启动前建表
docker compose -f rust/docker-compose.example.yml run --rm fboard migrate
```

镜像内包含 Rust 二进制、默认订阅/邮件模板；用户 Lua 插件挂载到 `/app/plugins`。默认监听 `7001`。

## 裸机部署（systemd）

与容器部署并列：单元文件 `rust/deploy/fboard.service`（`User=fboard`、`WorkingDirectory=/opt/fboard`、`EnvironmentFile=-/opt/fboard/rust/.env`、`ExecStart=/opt/fboard/fboard serve`、`Restart=on-failure`、`ProtectSystem=strict` 且 `ReadWritePaths` 仅放行 `plugins` 与 `storage/app`、`NoNewPrivileges`、`TimeoutStopSec=30`）。其头部注释即部署步骤，概要：

```bash
useradd --system --create-home --home-dir /opt/fboard fboard
mkdir -p /opt/fboard/plugins /opt/fboard/storage/app /opt/fboard/rust
cargo build --release --manifest-path rust/Cargo.toml   # 拷 target/release/fboard 到 /opt/fboard/fboard
cp rust/.env.example /opt/fboard/rust/.env               # 填真实值；单元的 After= 里 mariadb/redis 单元名按发行版改（如 mysql.service、redis-server.service）
/opt/fboard/fboard migrate                               # 首次建表，再启动 serve
cp rust/deploy/fboard.service /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now fboard
```

仓库根的 `resources/` 与 `public/` 须拷到 `/opt/fboard/` 下（进程相对路径以 `WorkingDirectory` 为根）。停机走 SIGTERM 优雅停机（见手册第 7 节），`TimeoutStopSec=30` 与之呼应。

## 生产替换上线手册

将旧 Laravel 面板替换为 Rust 核心（复用同一 MariaDB 的 `v2_*` 数据）时按本节操作；已覆盖的部署细节见「容器部署」「运维端点」，此处不重复。数据库有两种拓扑，命令不同，照抄前先对号入座：

- **沿用现有外部 MariaDB**：Rust 进程直连旧库（路径 B，或路径 A 改指外部库，见第 3 节）。
- **使用 compose 自带 MariaDB**：compose 里是新建空库，数据必须先把旧库 dump 导入进去（路径 A），否则用户/token/节点数据不会自动进来。

### 1. 前置：备份与维护窗

先从旧的外部 Laravel 库做一份可回滚备份（回滚点），并在低峰维护窗内停掉旧面板写入（停旧服务或打开维护页），等在途支付回调落库后再切流。注意这一步只能导旧外部库——compose 自带 MariaDB 此时还是空库，导它没有回滚价值（其日常备份见第 7 节，上线后再做）：

```bash
# 旧外部 MariaDB（宿主机能直连 3306 时）；两种拓扑都由此文件导入/恢复
mysqldump -h 127.0.0.1 -P 3306 -u fboard -p --single-transaction --routines --triggers fboard \
  > "fboard-pre-rust-$(date +%Y%m%d%H%M%S).sql"
```

本项目仅支持 MariaDB 11 / MySQL（`DB_CONNECTION=mysql|mariadb`，见上表）。替换时**不轮换 token**：面板用户 token 仍按 Sanctum 兼容的 `sha256(plain)` 存于 `personal_access_tokens`、客户端继续用 `Bearer <plain>`；节点/机器 token 仍在库中（`v2_server_machine.token`、设置项 `server_token`）。只要复用同一数据库、不要重置这些值，旧客户端与已部署节点无需改配置即可重连（重连期间会有短暂断开，维护窗内完成）。

### 2. 密钥与环境变量

生产 `.env` 必填：`DB_DATABASE`、`DB_PASSWORD`、`APP_KEY`、`APP_URL`；用 `rust/docker-compose.example.yml` 时另必填 `MARIADB_ROOT_PASSWORD`、`MARIADB_PASSWORD`（必须与 `DB_PASSWORD` 同值，用户名同为 `fboard`）、`REDIS_PASSWORD`。可选：`FBOARD_METRICS_TOKEN`、`FBOARD_CORS_ORIGINS`。

`FBOARD_ENV=production` 时启动强校验（不满足直接退出）：`DB_PASSWORD` 非空且不等于示例值 `change-me`；`APP_KEY` 长度 ≥ 16；`APP_URL` 必须以 `https://` 开头。注意：替换旧面板时 `APP_KEY` 应沿用旧面板的值（用于推导默认 `secure_path`）而不重新生成；强密钥生成只用于全新安装的 `APP_KEY` 及其余口令：

```bash
openssl rand -hex 32   # 填入 APP_KEY（仅全新安装）/ DB_PASSWORD / REDIS_PASSWORD / FBOARD_METRICS_TOKEN
```

口令用十六进制字符可直接拼入 `REDIS_URL` 等连接串，避免特殊字符需要 URL 编码。

密钥文件回退（`config.rs` 的 `resolve_secret`）：`DB_PASSWORD_FILE`、`APP_KEY_FILE`、`REDIS_PASSWORD_FILE`、`FBOARD_METRICS_TOKEN_FILE` 分别对应 `DB_PASSWORD`、`APP_KEY`、`REDIS_PASSWORD`、`FBOARD_METRICS_TOKEN`。直填项非空优先；直填未设或为空才读 `_FILE` 指向的文件（内容仅去掉尾随 CR/LF）。配置了文件但不可读是启动错误并指出变量名，不静默降级为空密钥；`production` 强校验（上段）作用于解析后的值。使用 `_FILE` 时对应直填项留空。

连接 TLS：

- `FBOARD_DB_SSL_MODE`（`validate_db_ssl_mode`）：合法值仅 `disable`/`prefer`/`require`/`verify-ca`/`verify-full`（去空格、不分大小写归一化），未设/空默认 `disable`，非法值启动失败。非 `disable` 时拼入由 `DB_*` 自建的连接串的 `ssl-mode` 参数（`append_db_ssl_mode_param` 按 sqlx 方言映射：`prefer→preferred`、`require→required`、`verify-ca→verify_ca`、`verify-full→verify_identity`）；`disable` 时连接串与旧行为一致。已设 `FBOARD_DATABASE_URL` 整串时合法的该变量不改整串，但非法值仍在校验阶段被拒绝。
- `REDIS_TLS`（`config.rs`，`parse_flag` 同口径 `1`/`true`）：由 `REDIS_URL` 得到时把 `redis://` 改写为 `rediss://`（已是 `rediss://` 或非 Redis URL 不动）；由 `REDIS_HOST` 等拼装时直接用 `rediss` scheme。服务端须为 TLS 端口，模板见 `rust/.env.example`。

日志格式：`FBOARD_LOG_FORMAT=json`（不分大小写）时 `main` 走 `tracing_subscriber` JSON 输出，其余缺省文本输出；日志级别仍由 `FBOARD_LOG` / `EnvFilter` 控制，格式与级别互不替代。

### 3. 首次启动

两条路径最终都执行同一套 `migrate up`（`CREATE TABLE IF NOT EXISTS` 建表 + 在 `v2_rust_migrations` 记账）。对已有 Laravel 库是兼容的：既有表不重建，只补缺失表并写入账本；但列级差异不会自动调和，上线前须在备份库上先跑通 `migrate status` 与冒烟（见第 7 节）。

```bash
cp rust/.env.example rust/.env   # 然后按第 2 节填必填项

# 路径 A1：compose 连现有外部 MariaDB（FBOARD_AUTO_MIGRATE=1 时 serve 启动自动建表）
# compose 示例把 DB_HOST 写死为自带 mariadb 服务、DB_DATABASE 写死为 fboard：
# 先把示例复制为自己的 compose 文件，删掉 mariadb 服务及 fboard 的 depends_on，
# 并把 DB_HOST/DB_PORT/DB_DATABASE 改成现有库地址后，再用该文件启动：
cp rust/docker-compose.example.yml rust/docker-compose.yml   # 改 DB_HOST 等后用 -f rust/docker-compose.yml
docker compose -f rust/docker-compose.yml config   # 先校验必填变量
docker compose -f rust/docker-compose.yml up -d --build

# 路径 A2：compose 自带 MariaDB——先导入旧库 dump，再启动（空库直接 up 不会有旧数据）
set -a && . ./rust/.env && set +a   # 让下面 exec 的 $MARIADB_ROOT_PASSWORD 有值
docker compose -f rust/docker-compose.example.yml config
docker compose -f rust/docker-compose.example.yml up -d --wait mariadb
docker compose -f rust/docker-compose.example.yml exec -T mariadb \
  mysql -u root -p"$MARIADB_ROOT_PASSWORD" fboard < fboard-pre-rust-YYYYMMDDHHMMSS.sql
docker compose -f rust/docker-compose.example.yml up -d --build

# 路径 B：手动 migrate + serve 连现有外部 MariaDB（自动迁移关闭时用）
set -a && . ./rust/.env && set +a
cargo run --manifest-path rust/Cargo.toml -- migrate
cargo run --manifest-path rust/Cargo.toml -- migrate status
cargo run --manifest-path rust/Cargo.toml -- serve
```

迁移有 checksum 漂移保护：已应用版本记录的 checksum 与当前迁移 SQL 不一致时，`migrate up`（含自动迁移）会在执行任何迁移 Up SQL 前中止并报错（账本表 `v2_rust_migrations` 的幂等 DDL 除外，它始终先执行），`migrate status` 输出 `DRIFT`。这表示账本记录与代码中的迁移文件对不上（迁移文件被改过，或库被其他版本初始化过）——处置见第 6 节，不要直接改账本蒙混。`migrate status` 还逐版本输出 `pending`（账本无记录），并以 `MISSING_COLUMNS <表> <列,…>` 报告关键列缺失（`CRITICAL_COLUMNS`，仅报告、不改表）。

启动预检：`serve` 在自动迁移（开启时）之后调用 `migration_state` 做只读预检（账本 drift/pending + 关键列缺失；不执行账本 DDL、不改任何表，列检查只读 `information_schema`）。不干净时 `FBOARD_ENV=production` 直接启动失败并打印 `summary`（形如 `not clean; drift: …; pending: …; missing_columns: 表.列,…`，空段省略），非生产环境仅 `warn` 后继续启动；预检本身查询失败则任何环境都启动失败。因此稳态关掉 `FBOARD_AUTO_MIGRATE` 也照样预检——旧库缺列在生产上线时会被拦下，先按第 6 节处置再放行。

### 4. 反向代理（仅示例，需替换证书与域名）

Rust 核心只监听明文 `7001`，TLS 由前置 nginx 终止；`/ws` 需透传 Upgrade 头，静态资源长缓存，`/metrics` 不对公网开放（仅本机监控或监控网段可访问）：

```nginx
server {
    listen 443 ssl;
    server_name panel.example.com;

    ssl_certificate     /etc/letsencrypt/live/panel.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/panel.example.com/privkey.pem;

    # 只长缓存带哈希的静态资源；入口 index.html 走下面的 location /，不加 immutable
    location ^~ /assets/admin/assets/ {
        proxy_pass http://127.0.0.1:7001;
        add_header Cache-Control "public, max-age=2592000, immutable";
    }

    location = /metrics {
        allow 127.0.0.1;
        deny all;
        proxy_pass http://127.0.0.1:7001;
    }

    location /ws {
        proxy_pass http://127.0.0.1:7001;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_read_timeout 3600s;
    }

    location / {
        proxy_pass http://127.0.0.1:7001;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

### 5. 多实例

多实例**必须**同时配置可用的 `REDIS_URL`（或 `REDIS_HOST` 等价组合）与 `FBOARD_REQUIRE_REDIS=1`；后者开启时，未配置 Redis 或连接不可达就直接以非零码退出，而不是降级单机运行。compose 示例已按此设置（`FBOARD_REQUIRE_REDIS=1` + 带口令的 `REDIS_URL`）。

指标端点如需对外抓取，配置 `FBOARD_METRICS_TOKEN` 后 `/metrics` 要求 `Authorization: Bearer <token>`，无/错 token 返回 401；未配置 token 时不要把 `/metrics` 暴露到公网（按第 4 节在反代层隐藏）。

共享缓存语义（`SharedCache` 双后端，`main.rs` 接线）：Redis 桥接成功且以同一 `redis_url` 建 `SharedCache::from_redis_url` 后端成功时，登录失败计数、邮箱验证码、注册/找回限流、节点在线用户等进 Redis 共享、多实例一致（`auth`/`remind`/`server`/`ws` 调用均已改 async），启动日志报 `cache backend: redis (shared across instances)`；`FBOARD_REQUIRE_REDIS=1` 时该后端不可用直接启动失败。非 REQUIRE 时后端不可用 `warn` 并回退单机内存，且若 Redis 桥接在而缓存回退内存仍提示「登录限流/邮箱验证码等内存缓存不跨实例共享」。未配置 Redis（或不可达回退）时用进程内 `MemoryCache`，多实例下各算各的——同一账号从不同实例可绕过限流、验证码可能落到另一实例取不到，此时只跑单实例或接受此限制。Redis 后端错误 fail-open：`warn` 后 `get` 视为未命中、`put`/`forget` 不落库、`increment` 返回 0（Lua 原子递增、每次刷新过期），故障期限制判定可能放行，强一致场景以 Redis 可用性为准。

### 6. 回滚

切换前先给**旧 Laravel 镜像**留标签（或记录其版本/`git rev-parse HEAD`），并保留第 1 节的 DB 备份：

```bash
docker tag <旧Laravel镜像>:<标签> <旧Laravel镜像>:pre-rust-$(date +%Y%m%d%H%M%S)
```

此后 Rust 升级场景的回滚另行处理，且必须在构建**前**留标：构建沿用 `fboard-rs:local` 标签会覆盖旧镜像，先构建再留标已来不及。构建前先对当前 `fboard-rs:local` 打 `pre-upgrade-<时间戳>` 标签再构建；或给新镜像用新标签构建验证，验证通过后再更新 `:local`。不要在首次部署、镜像尚不存在时对新镜像打“旧镜像”标签：

```bash
docker tag fboard-rs:local fboard-rs:pre-upgrade-$(date +%Y%m%d%H%M%S)   # 构建前，必须在新镜像覆盖 :local 之前执行
docker compose -f rust/docker-compose.example.yml build fboard          # 之后再构建，:local 更新为新版本
```

回滚步骤：停 Rust 核心 → 用备份恢复数据库（切流后 Rust 期间的新写入会丢失，先导出确认）→ 反代 upstream 指回旧面板 → 验证旧面板可用。恢复命令按拓扑二选一（外部库直连 / compose 内库）；路径 A1 的自定义 compose 把下面所有 `-f rust/docker-compose.example.yml` 替换为 `-f rust/docker-compose.yml`：

```bash
docker compose -f rust/docker-compose.example.yml stop fboard
# 外部 MariaDB：
mysql -h 127.0.0.1 -P 3306 -u root -p fboard < fboard-pre-rust-YYYYMMDDHHMMSS.sql
# compose 自带 MariaDB：
set -a && . ./rust/.env && set +a
docker compose -f rust/docker-compose.example.yml exec -T mariadb \
  mysql -u root -p"$MARIADB_ROOT_PASSWORD" fboard < fboard-pre-rust-YYYYMMDDHHMMSS.sql
```

checksum 漂移的处置：`migrate status` 显示 `DRIFT` 时，不要手工 UPDATE `v2_rust_migrations.checksum`。或恢复与账本一致的迁移文件版本，或用迁移前的 DB 备份恢复后重新执行迁移。`MISSING_COLUMNS`（如 `v2_user.password`）同样只报告、不自动补列：先在备份库核对现库与 `rust/migrations/001_schema.sql` 的差异，用备份恢复或补列迁移处置后重跑 `migrate status` 确认消失；生产预检也会因缺列拒绝启动（第 3 节）。`pending` 表示账本无记录，先显式跑 `migrate`（或开自动迁移重启）落账后再上线。

### 7. 运维

四个端点的区别：`/healthz` 只报进程存活（不查库）；`/readyz` 先 `SELECT 1`（2 秒超时），库可达后才轻量查迁移账本（`ledger_clean`，只看 drift/pending、不查 `information_schema`）：账本不干净返回 503 `migration ledger not clean: drift or pending`，账本查询失败/超时返回 503 `migration ledger unavailable`，库本身不可达短路返回 503 `database unavailable`，两者皆过才 200 `ready`——探活前者、流量就绪后者，账本漂移时即使库能查也要摘流；`/metrics` 是 Prometheus 文本指标（见第 5 节 token），含 `fboard_db_pool_size`/`fboard_db_pool_idle`（连接池当前大小/空闲数，即 `pool.size()`/`num_idle()`）与 `fboard_process_rss_bytes`（进程 RSS 字节：Linux 读 `/proc/self/status` 的 `VmRSS` 换算，非 Linux 或读不到为 0）；`/version` 返回 JSON（恒含 `version` 与 `git_sha`；未在构建时注入 `FBOARD_GIT_SHA` 时 `git_sha` 为 `"unknown"`），用于核对上线版本。

```bash
curl -fsS http://127.0.0.1:7001/healthz
curl -fsS http://127.0.0.1:7001/readyz
curl -fsS http://127.0.0.1:7001/version
curl -fsS http://127.0.0.1:7001/metrics -H "Authorization: Bearer $FBOARD_METRICS_TOKEN"
```

日志级别由 `FBOARD_LOG` 控制（默认 `info`），`FBOARD_LOG_FORMAT=json` 时输出结构化 JSON（见第 2 节）。进程响应 SIGTERM/Ctrl-C 优雅停机：信号路径调用 `WsRegistry::close_all` 断开长连接、排空在途请求，`serve` 返回后关闭连接池（compose 下 `docker compose stop`、systemd 下 `systemctl stop fboard` 均为此路径）。用 compose 时执行 `docker compose -f rust/docker-compose.example.yml stop` 即可（路径 A1 改用 `-f rust/docker-compose.yml`）。

备份建议：至少每日一份全量 + 每次升级/迁移前一份，保留最近 7 份以上并定期验证可恢复。外部库用第 1 节的 `mysqldump` 命令；上线后 compose 自带 MariaDB 的日常备份（未发布 3306 端口，只能进容器导出）为：

```bash
set -a && . ./rust/.env && set +a
docker compose -f rust/docker-compose.example.yml exec -T mariadb \
  mysqldump -u root -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --triggers fboard \
  > "fboard-backup-$(date +%Y%m%d%H%M%S).sql"
```

日常备份也可直接用封装脚本 `rust/scripts/backup.sh`（`mysqldump|gzip` + sha256，密码经 `MYSQL_PWD` 不走命令行；无客户端时明确报错退出）：

```bash
set -a && . ./rust/.env && set +a   # 脚本读 DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD（缺省同 .env.example）
rust/scripts/backup.sh backup                 # -> $BACKUP_DIR/fboard-backup-<时间戳>.sql.gz(.sha256)，默认 ./backups
BACKUP_DRY_RUN=1 rust/scripts/backup.sh backup # 只打印将来执行的命令
rust/scripts/backup.sh verify backups/fboard-backup-<时间戳>.sql.gz   # 仅 gzip -t + sha256sum -c，不连库
FBOARD_ALLOW_DESTRUCTIVE=1 rust/scripts/backup.sh restore backups/fboard-backup-<时间戳>.sql.gz fboard  # 目标库名须与 DB_DATABASE 相同，先 verify 通过才导入
```

`BACKUP_RETENTION_DAYS`（默认 7，非负整数）控制保留天数：每次 `backup` 后清理超期旧备份（本次新建文件不删）；`BACKUP_DRY_RUN=1` 时 `restore` 也只打印 `gunzip|mysql` 命令不真导入。脚本 `umask 077`，且本身不安装定时器——自动备份仍靠外部计划任务触发本脚本（见第 8 节）。

### 8. 已知限制清单

- 无内置自动 DB 备份调度：`backup.sh`（第 7 节）与第 1 节命令都靠外部计划任务触发，并验证可恢复。
- 第三方 Lua 插件宿主能力见「Lua 插件」节（JSON/HTTP/加密等）；直查库仅 `permissions` 含 `db` 的插件可用 `fboard.db` 窄 API（仅 SELECT/WITH 与 INSERT/UPDATE/DELETE、参数绑定、500 行上限、5s 超时），不能任意访问 DB。
- PHP worker 为可选兜底层（见「PHP worker」节）：默认禁用、同宿主部署、方法仅 v1 覆盖集（明确排除 `protocol.definitions`/`server.config`/`plugin.ui` 的 PHP 路径），且原生 > Lua > PHP，同 `code` 冲突时 PHP 被跳过。
- 共享缓存条件见第 5 节：未接 Redis 时登录限流/邮箱验证码为单机内存、不跨实例共享；已接 Redis 时进 Redis 共享，但后端错误 fail-open，故障期限制可能放行。
- `migrate down` 是删表回滚，需 `FBOARD_ALLOW_DESTRUCTIVE=1` 且仅用于测试/重建，生产回滚走第 6 节备份恢复。

## 测试

```bash
cd rust
cargo test
cargo check
```

测试覆盖 token/密码/重置周期、内置 Clash/SingBox/EPay 等纯函数，以及 Lua 插件加载、JSON 调用与沙箱限制。

## 已知差异 / 后续工作

- 管理端队列与 Horizon 面板为真实计数（直接查 `failed_jobs`），但 `waiting`/`active` 等 Laravel 队列指标 Rust 无对应物，恒 0；排行榜含上期对比 `previousValue`/`change`（见「队列与统计口径」）。
- 第三方 Lua 插件宿主能力见「Lua 插件」节；数据库访问仅限 `permissions` 含 `db` 的插件，经 `fboard.db.query`/`fboard.db.execute`（语句白名单 + 参数绑定）。
- Redis 未配置时按单实例运行；多实例务必配置 `REDIS_URL`。
- 数据库迁移的回滚会删除表，仅用于测试/重建环境，生产升级前仍需备份。
- 真实支付网关沙箱回归需在部署环境配置对应商户账号后执行；代码层面已覆盖签名/验签与 mock 网关测试。
