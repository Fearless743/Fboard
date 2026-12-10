# Fboard Rust 重构基线

本仓库是 Fboard 的 Rust 独立实现，Laravel/PHP 代码已移除（存量 PHP 插件兼容为外部同宿主 Laravel 应用经可选 worker 池接入，本仓不恢复 PHP 代码）：

- `rust/`：Fboard 核心 API（axum + sqlx/MySQL），兼容现有 `v2_*` schema 与 admin SPA API。
- `rust/src/plugin/`：插件门面、Rust 内置插件、Lua 运行时与可选 PHP Laravel worker 池（存量 PHP 插件兜底，默认禁用，见下「PHP 插件 Laravel worker 兼容」行）。
- `plugins/`：用户 Lua 插件目录（`plugin.json` + `init.lua`）；PHP 插件经 `FBOARD_PHP_PLUGIN_DIRS` 指向宿主文件系统目录直装（`config.json` + PHP 源码），不走 admin 上传。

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
| 密钥文件回退 | 已完成 | `DB_PASSWORD_FILE`/`APP_KEY_FILE`/`REDIS_PASSWORD_FILE`/`FBOARD_METRICS_TOKEN_FILE`：对应直填 env 非空优先，未设或空时读文件（仅去尾随 CR/LF），不可读启动失败；生产强校验作用于解析后值 | `pick_secret_uses_file_when_direct_missing`、`pick_secret_uses_file_when_direct_empty`、`read_secret_file_strips_only_trailing_crlf`、`read_secret_file_missing_reports_var_name`（`config.rs`） |
| DB/Redis 连接 TLS | 已完成 | `FBOARD_DB_SSL_MODE` 合法值 `disable`（默认）/`prefer`/`require`/`verify-ca`/`verify-full`（大小写不敏感），非法值启动报错；非 `disable` 时拼入自建 `DB_*` URL 的 `ssl-mode` 参数并映射 sqlx 方言（prefer→preferred、require→required、verify-ca→verify_ca、verify-full→verify_identity），整串 `FBOARD_DATABASE_URL` 不受影响；`REDIS_TLS=1/true` 时改用 `rediss://`（`REDIS_URL` 改写或拼装 scheme） | `db_ssl_mode_accepts_legal_set_and_defaults_to_disable`、`db_ssl_mode_rejects_illegal_values`、`build_database_url_appends_ssl_mode_only_when_not_disable`、`append_db_ssl_mode_param_handles_existing_query`、`build_database_url_ssl_mode_parses_with_sqlx`、`redis_tls_rewrites_redis_scheme_to_rediss`、`redis_url_from_parts_tls_uses_rediss_scheme`（`config.rs`） |
| 容器自动迁移开关 | 已完成 | `FBOARD_AUTO_MIGRATE=1` 时 `serve` 启动先自动 `migrate up`（空库可建表启动）；compose 示例默认开启 | `main.rs` `cfg.auto_migrate` 分支；空库启动后 `curl -fsS localhost:7001/readyz` |
| Redis 必达 | 已完成 | `FBOARD_REQUIRE_REDIS=1` 时 Redis 未配置/不可达以非零码退出，不降级单机；`FBOARD_REQUIRE_REDIS=1` 且桥接成功但共享缓存后端建连失败时同样退出（见共享缓存行） | 无 Redis 时 `FBOARD_REQUIRE_REDIS=1 cargo run --manifest-path rust/Cargo.toml -- serve` 退出码非 0；`main.rs` 共享缓存接线分支 |
| 生产中间件 | 已完成 | 安全头 `Content-Security-Policy`/`X-Content-Type-Options: nosniff`/`Referrer-Policy`/`Permissions-Policy`/`X-Frame-Options: DENY`；gzip；30s 超时（`/ws` 豁免）；`CatchPanic` 转 500 信封；`x-request-id`；生产环境（`FBOARD_ENV=production`）追加 `Strict-Transport-Security: max-age=31536000; includeSubDomains`；请求体上限 `FBOARD_BODY_LIMIT_BYTES`（默认 2MiB，下限 1024） | `curl -I localhost:7001/` 查响应头；超限请求返回 413；`production_env_only_matches_production`（`routes.rs`）；`rust/scripts/smoke.sh` 的 `version` 段 |
| CORS 白名单 | 已完成 | `FBOARD_CORS_ORIGINS` 精确 Origin 逗号分隔；留空不发 `Access-Control-Allow-Origin`，`*` 被过滤 | `cors_origins_parsing_trims_and_drops_empties`（`config.rs`） |
| 版本与指标端点 | 已完成 | `GET /version`（含 `version`/`git_sha`；`git_sha` 为编译期 `option_env!("FBOARD_GIT_SHA")`，未注入时为 `unknown`，Dockerfile builder 阶段在 `cargo build` 前以 `ARG GIT_SHA`→`ENV FBOARD_GIT_SHA` 注入）；`GET /metrics` 配置 `FBOARD_METRICS_TOKEN` 后需 `Authorization: Bearer <token>` 或 `x-metrics-token: <token>`（两种头任一正确均可），无/错 token 401（常量时间比较）；指标含 `fboard_db_pool_size`/`fboard_db_pool_idle`（连接池 size/num_idle）、`fboard_process_rss_bytes`（Linux 读 `/proc/self/status` 的 VmRSS，非 Linux 或读不到为 0）、`fboard_machines_recent_total`/`fboard_machines_stale_total`（`v2_server_machine.last_seen_at` 300s 窗口） | `docker build -f rust/Dockerfile --build-arg GIT_SHA=<sha> -t fboard-rs .` 后 `curl localhost:7001/version` 的 `git_sha` 等于 `<sha>`；`rust/scripts/smoke.sh` 的 `version` 段断言 `version`/`git_sha` 字段存在且设 `FBOARD_EXPECT_GIT_SHA=<sha>` 时另断言相等，`metrics auth` 段断言无 token 401 且 Bearer 可访问；`ct_eq_equal_and_empty`、`ct_eq_unequal_same_length`、`ct_eq_different_lengths`、`parse_rss_normal_line`、`parse_rss_missing_line_and_empty`、`parse_rss_abnormal_format`、`parse_rss_overflow`、`classify_machines_counts_recent_and_stale`、`machine_stale_just_beyond_window`（`routes.rs`） |
| 迁移 checksum 漂移检测 | 已完成 | `migrate up`（含自动迁移）前校验账本 `v2_rust_migrations.checksum`，不一致中止且不执行后续迁移；`migrate status` 输出 `DRIFT` 且另报告关键列缺失（期望列集与实际列比对、输出为表名加列名），仅检测不自动改表 | `checksum_status_detects_drift`、`missing_columns_detects_missing_in_expected_order`、`format_missing_columns_uses_table_dot_col`（`migrate.rs`） |
| 启动预检与就绪探针 | 已完成 | `PreflightReport{drift,pending,missing_columns}` 加 `migration_state`（全量含关键列）与 `ledger_clean`（只查账本 drift/pending）；`serve` 在自动迁移后跑预检，`FBOARD_ENV=production` 且不干净时列 `summary` 失败退出、非生产仅 warn 继续；`GET /readyz` 账本不干净、账本查询失败或 DB 不可达均 503、干净才 200，仍不自动改表 | `preflight_report_is_clean_only_when_all_empty`、`preflight_report_summary_lists_nonempty_sections`（`migrate.rs`）；`readyz_clean_ledger_is_200_ready`、`readyz_drift_or_pending_ledger_is_503_with_reason`、`readyz_ledger_error_is_503`、`readyz_database_unavailable_is_503_regardless_of_ledger`（`routes.rs`） |
| 活库迁移回归 | 已完成 | `FBOARD_TEST_DATABASE_URL` 未设或空时跳过（平凡通过）；已设时 `migrate up` 双跑幂等、账本无 `DRIFT`、schema 全部表与关键列存在 | `live_migrate_is_idempotent`（`migrate.rs`）；CI 的 `rust.yml` MariaDB 11 service 已设置该变量（见 CI 行） |
| 共享缓存双后端 | 已完成 | `MemoryCache::increment` 原子、上限 100000 条不变（超限拒绝新增但允许更新已存在项、先清理过期）；`SharedCache::Memory/Redis` 统一 async `get/put/forget/increment` 加 sync `purge_expired`（Redis 后端 no-op），Redis 用 `GET`/`SET+EX`/`DEL` 与 Lua 原子递增（每次刷新过期、`ttl<=0` 时 `PERSIST`、非数值旧值按 0 覆盖为 1，与内存语义对齐），初始建连限时 10s；错误 fail-open（warn 后 get 未命中、put/forget 不落库、increment 返回 0）；`AppState.cache` 为 `SharedCache`，auth/remind/server/ws 缓存调用均已改 async（admin 的 cache.get 亦已补 .await）；`serve` 接线在桥接成功且同一 `redis_url` 建后端成功时用 Redis 共享（日志 `cache backend: redis (shared across instances)`），`FBOARD_REQUIRE_REDIS=1` 时建后端失败退出、非 require 时 warn 回退内存，无 Redis 时单机内存行为不变 | `increment_concurrent_is_exact`、`increment_of_expired_entry_restarts_at_one`、`capacity_rejects_new_key_but_allows_updates`、`purge_expired_keeps_live_entries_and_frees_capacity`、`shared_memory_async_get_put_forget_increment`、`shared_memory_async_expired_entry_restarts_increment`、`shared_memory_increment_sliding_ttl_and_edges`、`shared_cache_fail_open_on_unreachable_redis`、`from_redis_url_unreachable_refused_returns_err_within_limit`、`shared_redis_async_get_put_forget_increment` 与 `shared_redis_matches_memory_sequence_and_ttl`（`FBOARD_TEST_REDIS_URL` 未设时跳过）（`cache.rs`）；`state.rs` 的 `cache: SharedCache` 字段；`main.rs` 接线分支 |
| 充值 INT32 双检 | 已完成 | 建单期与入账开单前均校验 `balance+amount+bonus ≤ 2147483647`（`deposit_exceeds_int32_balance_limit`，求和溢出亦判超限），超限拒绝建单或拒绝入账 | `deposit_balance_limit_boundaries`（`api/order.rs`，恰上限过、超 1 拒） |
| 支付回调金额与入账加固 | 已完成 | EPay/AlipayF2F/BTCPay/Coinbase/CoinPayments/MGate 在验签通过但金额缺失或非数值时一律拒绝（不省略金额让上层跳过比对）；`mark_order_paid` 按单状态决策：PENDING 且 callback_no 非空并在他单已存在拒绝（空 callback_no 不按重复拒绝、兼容 Lua 插件）、PROCESSING 重放再次开通、CANCELLED 拒绝、COMPLETED/DISCOUNTED 幂等成功；管理员手动置付 callback_no 恒为 `manual:{admin_id}:{trade_no}` 且充值单仅超级管理员（`id==1` 且未封禁）可置付 | `notify_rejects_missing_or_non_numeric_money`（EPay）、`rejects_missing_total_amount` 与 `rejects_non_numeric_total_amount`（AlipayF2F/MGate）、`rejects_signed_invoice_missing_amount` 与 `rejects_signed_invoice_non_numeric_amount`（BTCPay）、`rejects_missing_or_nonnumeric_amount_with_valid_signature`（Coinbase）、`rejects_signed_ipn_missing_amount` 与 `rejects_signed_ipn_non_numeric_amount`（CoinPayments）、`callback_decision_full_matrix` 与 `empty_callback_no_never_rejected_as_duplicate`（`api/order.rs`）；手动置付口径见 `api/admin_user.rs` 置付分支 |
| token 最后使用节流 | 已完成 | `last_used_at` 每小时至多更新 1 次（`should_touch_last_used`） | `should_touch_last_used_boundaries`（`state.rs`） |
| Settings 严格加载 | 已完成 | `FBOARD_ENV=production` 时用 `Settings::load_strict`，库不可达启动失败而非静默空配置 | `load_strict_errors_when_db_unreachable`（`settings.rs`） |
| 插件注册表中毒恢复 | 已完成 | `PluginRegistry` RwLock 中毒后 `reload` 可恢复，不传染 panic | `recovers_from_poisoned_lua_lock`（`plugin/mod.rs`） |
| 上传解压上限 | 已完成 | 插件上传与解压：包 32MiB、单文件 32MiB、总量 64MiB（按实际读取字节计数，超限整文件不落盘）；symlink 逃逸条目跳过；路由层 `/plugin/upload` 放宽至 32MiB（口径不变：admin 上传仍拒绝 `.php` 文件落盘，PHP 插件由宿主文件系统目录直装走 worker，见 PHP worker 行） | `upload_size_limit_is_32mib`、`rejects_entry_over_limit_and_leaves_no_partial_file`、`rejects_cumulative_over_total_limit`、`symlink_parent_escape_is_skipped`、`extracts_lua_plugin_and_rejects_php`（`api/admin_content.rs`） |
| WS pong 超时与消息守卫 | 已完成 | ping 55s，130s 未收到 pong 断连（`WS_PONG_TIMEOUT`）；入站消息上限 1MiB（`WS_MAX_MESSAGE_BYTES`） | `peer_stale_boundary`（`ws.rs`） |
| Redis 重连退避 | 已完成 | pub/sub 重连指数退避 1s 起、封顶 60s | `backoff_delay_attempt_zero_is_one_second`、`backoff_delay_monotonic_non_decreasing_and_capped`（`ws_redis.rs`） |
| 调度 panic 隔离 | 已完成 | traffic 流量重置、remind 提醒邮件单轮以 `tokio::spawn` 执行，panic 只记日志并继续下一轮 | traffic 见 `traffic.rs` spawn 等待 `JoinHandle` 分支；remind 见 `spawned_panic_is_join_error_and_next_pass_runs`（`remind.rs`） |
| 优雅停机与 WS 全关 | 已完成 | `WsRegistry::close_all` 清空本地与远端连接映射并 drop 发送端关闭长连接；SIGTERM/Ctrl-C 信号路径调用 `close_all`，axum `serve` 返回后关闭 DB 连接池 | `close_all_clears_local_and_remote_connections`（`ws.rs`，断言 `connection_count()==0`）；`main.rs` 的 `shutdown_signal` 与 serve 收尾代码 |
| JSON 结构化日志 | 已完成 | `FBOARD_LOG_FORMAT=json`（大小写不敏感）时 tracing 输出 JSON，缺省与其他值保持文本输出，日志级别仍由 `FBOARD_LOG` 控制 | `main.rs` 日志格式分支；`rust/.env.example` 的 `FBOARD_LOG_FORMAT` 示例 |
| release 溢出响亮失败 | 已完成 | `rust/Cargo.toml` 的 `[profile.release]` 设 `overflow-checks = true`，金额等整数溢出在 release 构建响亮 panic 而非静默回绕 | `grep -n 'overflow-checks = true' rust/Cargo.toml`；`cargo test --manifest-path rust/Cargo.toml` |
| 备份脚本与裸机部署 | 已完成 | `rust/scripts/backup.sh` 提供 `backup`（mysqldump 或 mariadb-dump 导出 gzip 加 sha256、`umask 077`、按 `BACKUP_RETENTION_DAYS` 清理且不删本次新建文件、无客户端明确报错）、`verify`（仅 `gzip -t` 加 `sha256sum -c` 不连库）、`restore`（先校验、须 `FBOARD_ALLOW_DESTRUCTIVE=1` 且目标库名等于 `DB_DATABASE`），`BACKUP_DRY_RUN=1` 时只打印命令；脚本本身不装定时器，自动备份靠外部计划任务触发；`rust/deploy/fboard.service` 为 systemd 生产单元（`Restart=on-failure`、`ProtectSystem=strict` 且仅放行 `plugins` 与 `storage/app`、`NoNewPrivileges`、`TimeoutStopSec=30` 与优雅停机呼应） | `bash -n rust/scripts/backup.sh`；`rust/scripts/backup.sh verify <备份文件>` 与 `BACKUP_DRY_RUN=1 rust/scripts/backup.sh backup`（用法见 `rust/README.md` 第 7 节）；`rust/deploy/fboard.service` 单元文件与 `rust/README.md`「裸机部署（systemd）」节 |
| 容器与 compose 生产化 | 已完成 | Dockerfile `--locked` 构建、builder 阶段编译前注入 `GIT_SHA`→`ENV FBOARD_GIT_SHA`（供 `/version` 的 `option_env!` 烘焙正确 `git_sha`，runtime 阶段亦注入同名 ENV 并写入 OCI labels）、非 root、healthcheck；compose 密钥 `${VAR:?}` 必填、Redis `requirepass`、`read_only`+tmpfs、`no-new-privileges` | `docker build -f rust/Dockerfile --build-arg GIT_SHA=<sha> -t fboard-rs .` 后 `curl localhost:7001/version` 的 `git_sha` 等于传入 `<sha>`，且 `rust/scripts/smoke.sh` 的 `version` 段在设 `FBOARD_EXPECT_GIT_SHA=<sha>` 时断言相等；缺密钥时 `docker compose config` 报错 |
| CI 门禁与发布 | 已完成 | `.github/workflows/rust.yml` 顺序门禁：`cargo fmt --check` → `cargo clippy -- -D warnings` → `cargo audit` → 预置 MariaDB 11 service 并设 `FBOARD_TEST_DATABASE_URL` 后 `cargo test`（已被活库集成测试读取，未设该变量时测试跳过）→ release build；镜像任务先 checkout `Fearless743/Fboard-admin@main` 以 bun 构建新鲜 admin SPA 并断言产物后，再以注入的 `GIT_SHA` docker build；`.github/workflows/release.yml` 在 `v*` tag 时构建 GHCR 语义化镜像并产出 SBOM、provenance 与 attestation（权限 `contents: read`、`packages: write`、`id-token: write`、`attestations: write`） | 以 `.github/workflows/rust.yml` 与 `.github/workflows/release.yml` 两份文件本身为准（门禁顺序、变量注入、触发与权限如左，本地同命令序列可复跑）；`live_migrate_is_idempotent`（`migrate.rs`）在 CI 设变量后实跑、本地未设变量时走跳过路径 |
| Lua 插件 DB 窄能力 | 已完成 | `fboard.db.query`/`fboard.db.execute`：manifest `permissions` 含 `db` 或 `*` 才安装（缺权限报错、未绑池报错）；query 仅 `SELECT`/`WITH`，execute 仅 `INSERT`/`UPDATE`/`DELETE`；参数经绑定传入（bool/int/float/text/bytes/null 往返）；无 DDL、无多语句（分号后非空即拒）、拒绝 `--`/`/*` 注释与空语句；结果集上限 500 行 | `accepts_single_query_statements`、`rejects_non_query_statements`、`accepts_single_execute_statements`、`rejects_non_execute_statements`、`classifies_sqlx_column_types`（`plugin/db.rs`）；门控单测见 `plugin/lua.rs` 提交（X03）；活库参数绑定往返 `live_db_roundtrip`（`plugin/db.rs`，`FBOARD_TEST_DATABASE_URL` 未设时跳过） |
| 首购列 002 迁移与返佣兼容 | 已完成 | `002_first_purchase.sql` 幂等加列 `v2_user.is_first_purchase`（information_schema 守卫 + PREPARE/EXECUTE，存在即跳过）并两处回填（有非充值订单 / 有佣金日志 → 0），与 PHP 迁移逐字对应；与 001 checksum 无耦合；`save` 建单按 PHP `OrderService::setInvite` 对照：改写前读取首购标记、消耗（置 0）与邀请人佣金类型无关、充值单不消耗、无邀请人同样消耗；`invite_commission_decision` 纯决策（SYSTEM→ONETIME 解析、PERIOD 每期恒计、ONETIME=非充值+首购+从未产生佣金日志） | `invite_commission_decision_matrix`（`api/order.rs`，覆盖 PERIOD/ONETIME/未解析 10 组）；`migrations_are_ordered_and_have_down_sql`（`migrate.rs`，断言 002 已注册、down 为 DROP COLUMN 回滚）；幂等双跑与活库回归沿用迁移行 `live_migrate_is_idempotent`（未设变量时跳过） |
| 支付回调 uuid 扩宽 | 已完成 | `003_payment_uuid_v4.sql` 把 `v2_payment.uuid` 扩到 `char(36)` 以存标准 UUIDv4；不改 001（避免存量库 checksum 漂移），`ALTER ... MODIFY` 可重复执行；存量 16/32 位 uuid 不回填，仅新建/复制/重置写 UUIDv4；down 为 no-op（缩列会截断 36 位 uuid 并破坏回调地址） | `uuid_v4` 格式断言（`api/admin_user.rs` 新增/复制/重置）、`migrations_are_ordered_and_have_down_sql`（断言 003 已注册且 down 为 SELECT 1 no-op）、`live_migrate_is_idempotent`（设 `FBOARD_TEST_DATABASE_URL` 时实跑） |
| comm tiers 下发兼容 | 已完成 | `/api/v1/user/comm/config` 下发 `deposit_bonus_tiers`（「门槛元:赠送元」字符串数组 → `{threshold_cents, bonus_cents}`，元→分 round*100，与 `OrderService::calculateDepositBonus` 同口径、畸形项跳过）与单位键 `deposit_amount_unit:"cents"`/`deposit_bonus_unit:"yuan_tiers"`/`deposit_bonus_tiers_unit:"cents"`；`deposit_bonus` 空/非数组回退历史拼写键 `deposit_bounus` 再归一为 `[]`；配置无效（min<1 或 max<min）时 `deposit_enable=0` fail-closed | `deposit_bonus_tiers_normal`、`deposit_bonus_tiers_yuan_rounding`、`deposit_bonus_empty_falls_back_to_old_key`、`deposit_bonus_tiers_after_fallback`、`deposit_bonus_tiers_skips_malformed`、`deposit_bonus_tiers_empty_array`（`api/user.rs`） |
| PHP 插件 Laravel worker 兼容 | 已完成 | env 五变量：`FBOARD_PHP_WORKER_BIN`（默认 `php`，未设/空回落 `php`）、`FBOARD_PHP_WORKER_APP`（未设为 `None`，worker 命令由 `php_worker_artisan()` 派生为 `<app>/artisan`）、`FBOARD_PHP_WORKER_COUNT`（默认 2，钳制 0..16，`0` 禁用）、`FBOARD_PHP_WORKER_TIMEOUT_MS`（默认 5000，钳制 100..60000，启动探活固定 `boot_timeout_ms=30000` 非 env）、`FBOARD_PHP_PLUGIN_DIRS`（逗号分隔，缺省 `[<app>/plugins]`、`APP` 未设则空）；端点口径：完整 Laravel 常驻 CLI 子进程池（`php artisan fboard:php-worker`，非 FPM/Octane、非每请求启动），须同宿主同文件系统、无法远程连接，stdio 一行一请求/响应（16MiB 行上限双向一致），请求 `{id,code,method,params,config}`（`code` 可为 `null`）、响应 `{id,ok,result}` 或 `{id,ok:false,error:{code,message}}`，每 worker 同时仅一个在途请求，PHP 日志走 STDERR 不污染 STDOUT；方法 v1：`ping`、`hook.filter`（`{hook,value,args}`→`{value}`，`code=null` 为聚合全局触发）、`hook.action`（`{hook,args}` 回传 `args`）、`payment.pay`/`payment.notify`/`payment.form`、`subscribe.render`、`action.execute`，停机保留方法 `shutdown` 由命令层在分发前处理；共存原生优先：`builtin > Lua > PHP`，同 `code` 与原生冲突的 PHP 插件注册时跳过并 warn；`filter_hook` 逐插件循环跳过 PHP 插件、仅发一次聚合 `hook.filter` 防双触发且失败 fail-open 保留当前值；超时杀重启：超时/读写错误/EOF/坏行/`id` 不符/响应超限杀 worker 并下次借用惰性重生探活（已发送不换槽重试、发送前失败才换槽、`ok:false` 应用错误不杀、请求超限本地拒绝不触碰 worker），`close()` 发 `shutdown`、2s 宽限未退强杀；禁用降级：`COUNT=0` 或 `APP` 未设 info 禁用不启池，`artisan` 不存在或池启动失败 warn 降级 `None` 继续启动（不 fail-fast，纯 Rust/Lua 不受影响）；v1 明确排除 PHP 路径：`protocol.definitions`、`server.config`、`plugin.ui`/`plugin.ui.nav`（Registry 对 PHP `code` 直接跳过，`subscribe.render` 可达不等于协议定义），`GrpcGateway` 独立进程插件不由池托管、须 Laravel 侧单独拉起；admin 上传解压口径不变（仍拒绝 `.php` 文件，PHP 插件由宿主文件系统目录直装） | Rust：`php_worker_count_defaults_clamps_and_falls_back`、`php_worker_timeout_defaults_clamps_and_falls_back`、`php_plugin_dirs_defaults_to_app_plugins_only_when_unset`、`php_plugin_dirs_trims_and_drops_empty_items`、`php_worker_artisan_derives_from_app_root`（`config.rs`）；`ping_echo_and_app_error`、`timeout_kills_worker_and_respawns_count1`、`bad_line_and_id_mismatch_kill_and_respawn`、`close_stops_children_and_is_idempotent`、`public_start_with_bin_and_artisan`、`oversize_request_rejected_without_killing_worker`、`oversize_response_kills_worker_and_respawns`、`concurrent_close_during_hung_respawn_ping_returns_closed`、`start_failure_is_error`（`plugin/php_worker.rs` 假 worker）；`parses_config_json_and_skips_broken`、`forwards_ping_to_pool`（`plugin/php.rs`）；`php_after_lua_and_survives_reload`（`plugin/mod.rs`，原生优先取首命中与 reload 保留 PHP 列表）；聚合防双触发与禁用降级接线无专测单测，以 `plugin/mod.rs` 的 `filter_hook`/`load_with_php` 与 `main.rs` 的 `php_pool` 分支代码为准；PHP 仓（`Fboard/`）：`php artisan test --filter=PhpWorkerDispatcherTest` 之 `test_ping_returns_pong`、`test_unknown_method_throws_invalid_argument_exception`、`test_payment_pay_with_nonexistent_code_throws`（`tests/Feature/Plugin/PhpWorkerDispatcherTest.php`），命令 `fboard:php-worker`（`app/Console/Commands/PhpPluginWorkerCommand.php`）与分发 `PhpWorkerDispatcher::dispatch`（`app/Services/Plugin/PhpWorkerDispatcher.php`）；部署口径见 `rust/README.md`「PHP worker」节与 `rust/.env.example` PHP worker 段 |

### 既有能力状态（非未完成项）

| 区域 | 状态 | 说明 |
|------|------|------|
| WebSocket 实时同步 | 已实现（单实例 + 可选 Redis） | 机器/节点握手、全量同步、设备广播、内核操作与日志；Redis pub/sub 跨实例下发/同步/ack |
| 多实例协调 | 已实现 | Redis 分布式锁用于流量重置/提醒邮件；配置与插件失效广播；提醒去重跨实例；共享缓存接 Redis 后端时跨实例共享（见基线表共享缓存行，未接 Redis 时仍为单机内存） |
| 管理端统计排行/队列面板 | 已实现 | 统计排行返回真实聚合且含环比（上一窗口 `previousValue`/`change`，PHP `statRanking` 口径）；队列面板真实功能口径：`system_queue_stats` 读 `failed_jobs` 总数与近 7 天、`system_queue_workload` 按 `connection, queue` 分组聚合 failed 计数（同名 queue 跨 connection 合并、按 name 排序，`length` 如实恒 0、`wait` 退化为该队列 failed 计数）、`system_failed_jobs` 按 `{data,total,current,page_size}` 分页信封下发（current≥1、page_size 钳 10..=100）；`schedule` 取共享缓存键 `SCHEDULE_LAST_CHECK_AT`（X07 每轮写入，now-120s 内视为 fresh，缺失/不可解析安全降级 false）（Rust 核心不跑 Laravel 队列，waiting/active/processes 等 worker 指标如实为 0） |
| 机器升级/重启/日志 | 已实现 | 通过 WebSocket 下发内核启停/重启/升级并回传 ack/日志；离线机器返回明确错误 |
| 礼品卡复杂规则 | 已实现 | 余额/流量/设备/有效期/套餐/重置包、盲盒、节日加成、邀请返利、使用限制 |
| Telegram 功能插件 | 已实现 | Rust 内置 webhook、命令、工单与支付通知；已实测 |
| Lua 插件系统 | 已实现 | `plugins/<code>/plugin.json` + `init.lua`；支持启停/配置/UI/action/上传；sha256、VM 超时、HTTP 域名白名单 |
| PHP 插件系统（Laravel worker） | 已实现（可选兜底，默认禁用） | 宿主文件系统目录直装（`config.json` + PHP 源码）经完整 Laravel 常驻 worker 池接入，原生 > Lua > PHP、同 `code` 冲突跳过 PHP；方法仅 v1 覆盖集（`ping`/`hook.*`/`payment.*`/`subscribe.render`/`action.execute`），明确排除 `protocol.definitions`/`server.config`/`plugin.ui` 的 PHP 路径（见基线表「PHP 插件 Laravel worker 兼容」行与 `rust/README.md`「PHP worker」节） |
| 插件隔离 | 已实现 | 受限 Lua 状态（无 os/io/package/debug）、64MB 内存上限、HTTP 权限白名单；Lua 宿主 API 边界已增 `fboard.db` 窄 API（`permissions: ["db"]` 门控）：query 仅 SELECT/WITH、execute 仅 INSERT/UPDATE/DELETE、参数绑定，保留限制为无 DDL、无多语句、拒绝注释（见基线表 Lua 插件 DB 窄能力上限行）；并列路径：存量 PHP 插件不走 Lua 沙箱，经可选 Laravel worker 池以独立子进程运行（默认禁用、同宿主、超时杀重启、禁用降级不阻断核心，见基线表 PHP worker 行），Lua 沙箱限制不变 |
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

迁移带 checksum 漂移保护：已应用版本与当前迁移 SQL 不一致时 `migrate up` 中止（不执行后续迁移），`migrate status` 显示 `DRIFT`；处置见 `rust/README.md` 生产手册第 6 节，不要手改账本 checksum。`FBOARD_AUTO_MIGRATE=1` 时 `serve` 启动自动迁移（见上表）。`migrate status` 另报告关键列缺失（仅检测、不自动改表）；生产 `serve` 启动预检不干净时失败退出（见基线表）。`/healthz`、`/readyz`、`/metrics`、`/version` 分别用于存活、就绪、Prometheus 基础指标与版本核对。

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

替换旧 Laravel 面板时按本节逐项打勾。本节与 `rust/README.md`「生产替换上线手册」第 1–8 节互补、主题不同、互见，不重复长文：本节覆盖上线当下逐项核对（备份与维护窗、密钥、迁移状态与预检、反代、多实例与共享缓存、裸机 systemd、回滚点、冒烟、不轮换 token），README 手册覆盖各步操作细节（命令、两种数据库拓扑与启动路径、反代示例、回滚步骤）；README 手册第 8 节「已知限制清单」与下节「未做项」亦主题不同——前者覆盖无内置自动备份调度（`backup.sh` 靠外部计划任务触发）、Lua 宿主 API 边界与并列的 PHP worker 可选兜底（默认禁用、同宿主、仅 v1 方法集并明确排除 `protocol.definitions`/`server.config`/`plugin.ui` 的 PHP 路径，非「PHP 插件不可运行」）、共享缓存条件（未接 Redis 时单机内存、接 Redis 后共享但错误 fail-open）、`migrate down` 删表风险，后者覆盖远程节点 TTL 指标、Lua SDK/示例、admin SPA 新增页回归，两处互见、不要混为同一清单。

- [ ] 已备份旧库并验证可恢复：外部库按第 1 节命令，上线后日常备份可用 `rust/scripts/backup.sh backup` 生成并以 `verify` 校验（无客户端时脚本明确报错，见第 7 节）；脚本不装定时器，自动备份以外部计划任务触发
- [ ] 维护窗内停旧面板写入，在途支付回调落库后再切流（第 1 节）
- [ ] 密钥就绪：`DB_PASSWORD`/`FBOARD_METRICS_TOKEN` 强口令、`APP_KEY` 沿用旧面板值；`FBOARD_ENV=production` 强校验通过；用 compose 时 `MARIADB_ROOT_PASSWORD`/`MARIADB_PASSWORD`/`REDIS_PASSWORD` 齐全；跨机连库时按需设 `FBOARD_DB_SSL_MODE` 与 `REDIS_TLS=1`；密钥也可经 `DB_PASSWORD_FILE`/`APP_KEY_FILE` 等 `*_FILE` 文件注入（直填非空优先）（第 2 节、`rust/.env.example`）
- [ ] `migrate status` 无 `DRIFT` 且无关键列缺失报告（仅检测、不自动改表，缺列须先补齐再上线）；`002_first_purchase` 已随账本登记（与 001 checksum 无耦合，幂等加列+两处回填，重跑无副作用，可随时追跑）；首次启动已二选一执行显式 `migrate` 或开 `FBOARD_AUTO_MIGRATE=1`，且知晓生产启动预检不干净时 `serve` 直接失败退出、`/readyz` 在账本不干净时返回 503（第 3 节）
- [ ] 反代已终止 TLS、`/ws` 透传 Upgrade、`/metrics` 不对公网开放（第 4 节）
- [ ] 多实例已配 `REDIS_URL` 与 `FBOARD_REQUIRE_REDIS=1`，并确认启动日志为 `cache backend: redis (shared across instances)`（共享缓存已接 Redis 后端）；未接 Redis 后端时登录限流/邮箱验证码仍为单机内存、须只跑单实例或接受限制，Redis 后端错误为 fail-open（第 5 节）
- [ ] 旧镜像已留回滚标签 + DB 备份回滚点，恢复可用 `backup.sh restore`（须 `FBOARD_ALLOW_DESTRUCTIVE=1` 且目标库名与当前库一致，见第 7 节）（第 6 节）
- [ ] 冒烟通过：`GET /healthz`、`/readyz`、`/version`、`GET /metrics`（配置 `FBOARD_METRICS_TOKEN` 时带 `Authorization: Bearer <token>` 或 `x-metrics-token: <token>`），订阅与节点 handshake 正常；`/readyz` 在账本漂移或有待执行迁移时应为 503 而非 200，`/metrics` 可见连接池与 RSS 指标（第 7 节、`rust/scripts/smoke.sh`）
- [ ] 部署形态已二选一：容器 compose，或裸机 systemd（`rust/deploy/fboard.service`，步骤见 README「裸机部署（systemd）」节）；日志接入需要时设 `FBOARD_LOG_FORMAT=json`
- [ ] 未轮换 token：Sanctum 兼容 `sha256(plain)`、节点/机器 token 沿用旧值，旧客户端无需改配置（第 1 节）

## 下一步建议（未做项）

本次已覆盖从本节删除：容器自动 `migrate` 开关、checksum 漂移检测、CI fmt/clippy/audit 门禁、Redis 重连退避、调度 panic 隔离、关键列缺失检测与启动预检、PHP 插件 Laravel worker 兼容（v1 范围，排除 `protocol.definitions`/`server.config`/`plugin.ui` 的 PHP 路径及不托管 `GrpcGateway` 独立进程，见基线表 PHP worker 行）均已完成（见上表；关键列仅检测并在生产启动时失败告警，仍不自动改表）。

1. 远程节点 TTL 监控指标——未做：`/metrics` 已有机器陈旧度（`fboard_machines_recent_total`/`fboard_machines_stale_total`，按 `v2_server_machine.last_seen_at` 300s 窗口）与连接池/RSS 指标，但无节点（`v2_server`）last_seen/TTL 类指标，本轮亦未新增。
2. Lua 插件 SDK/示例与更多订阅输出、加密兼容性测试——未做：不在本次生产基线任务范围（PHP worker v1 明确排除的 `protocol.definitions`/`server.config`/`plugin.ui` PHP 路径属已注明排除项、不属本项）。
3. admin SPA 新增页面与写操作回归——未做：既有 21 页基础回归已记录，新增页面仍需人工 Playwright 覆盖（Lua 上传/解压已补单测，启用流程未补，见上表上传解压上限行）。
