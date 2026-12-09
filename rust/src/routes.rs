use std::time::Duration;

use axum::extract::{DefaultBodyLimit, Path, State};
use axum::http::{HeaderMap, HeaderName, HeaderValue, Method, StatusCode, Uri};
use axum::response::{Html, IntoResponse, Response};
use axum::routing::{any, get, post};
use axum::Router;
use serde_json::json;
use tower_http::catch_panic::CatchPanicLayer;
use tower_http::compression::CompressionLayer;
use tower_http::cors::{AllowOrigin, Any, CorsLayer};
use tower_http::request_id::{MakeRequestUuid, PropagateRequestIdLayer, SetRequestIdLayer};
use tower_http::services::ServeDir;
use tower_http::set_header::SetResponseHeaderLayer;
use tower_http::timeout::TimeoutLayer;
use tower_http::trace::TraceLayer;

use crate::api::{admin, admin_content, admin_user, auth, guest, order, server, subscribe, user};
use crate::state::SharedState;

/// 生产环境判定：与 `Config::from_env` 对 `FBOARD_ENV` 的归一口径一致（trim + 小写），
/// 且与 `validate_production` 的 eq_ignore_ascii_case 对齐。
fn is_production_env(env: &str) -> bool {
    env.trim().eq_ignore_ascii_case("production")
}

pub fn build(state: SharedState) -> Router {
    let secure_path = state.secure_path();
    let subscribe_path = state.subscribe_path();
    let admin = Router::new().nest(&format!("/api/v2/{secure_path}"), admin_router());

    let admin_root = format!("/{secure_path}");
    let mut app = Router::new()
        .route("/healthz", get(healthz))
        .route("/readyz", get(readyz))
        .route("/version", get(version))
        .route("/metrics", get(metrics))
        // ---- passport (v1 + v2 are aliases) ----
        .route("/api/v1/passport/auth/register", post(auth::register))
        .route("/api/v1/passport/auth/login", post(auth::login))
        .route("/api/v1/passport/auth/forget", post(auth::forget))
        .route(
            "/api/v1/passport/auth/getQuickLoginUrl",
            post(auth::quick_login_url),
        )
        .route(
            "/api/v1/passport/auth/loginWithMailLink",
            post(auth::mail_link),
        )
        .route("/api/v1/passport/auth/token2Login", get(auth::token2login))
        .route(
            "/api/v1/passport/comm/sendEmailVerify",
            post(auth::send_email_verify),
        )
        .route("/api/v1/passport/comm/pv", post(auth::pv))
        .route("/api/v2/passport/auth/register", post(auth::register))
        .route("/api/v2/passport/auth/login", post(auth::login))
        .route("/api/v2/passport/auth/forget", post(auth::forget))
        .route(
            "/api/v2/passport/auth/getQuickLoginUrl",
            post(auth::quick_login_url),
        )
        .route(
            "/api/v2/passport/auth/loginWithMailLink",
            post(auth::mail_link),
        )
        .route("/api/v2/passport/auth/token2Login", get(auth::token2login))
        .route(
            "/api/v2/passport/comm/sendEmailVerify",
            post(auth::send_email_verify),
        )
        .route("/api/v2/passport/comm/pv", post(auth::pv))
        // ---- guest ----
        .route("/api/v1/guest/plan/fetch", get(guest::plans))
        .route("/api/v1/guest/comm/config", get(guest::comm_config))
        .route(
            "/api/v1/guest/payment/notify/{uuid}",
            any(guest::payment_notify),
        )
        .route(
            "/api/v1/guest/telegram/webhook",
            post(guest::telegram_webhook),
        )
        // ---- client ----
        .route(
            "/api/v1/client/subscribe",
            get(subscribe::client_subscribe_query),
        )
        .route(
            "/api/{version}/client/app/getConfig",
            get(subscribe::app_config),
        )
        .route(
            "/api/{version}/client/app/getVersion",
            get(guest::app_version),
        )
        .route(
            &format!("/{subscribe_path}/{{token}}"),
            get(subscribe::client_subscribe),
        )
        // ---- user ----
        .route("/api/v2/user/info", get(user::info))
        .route("/api/v2/user/resetSecurity", get(user::reset_security))
        .route("/api/v1/user/info", get(user::info))
        .route("/api/v1/user/update", post(user::update))
        .route("/api/v1/user/changePassword", post(user::change_password))
        .route("/api/v1/user/resetSecurity", get(user::reset_security))
        .route("/api/v1/user/getSubscribe", get(user::get_subscribe))
        .route("/api/v1/user/getStat", get(user::get_stat))
        .route("/api/v1/user/checkLogin", get(user::check_login))
        .route("/api/v1/user/transfer", post(user::transfer))
        .route("/api/v1/user/getActiveSession", get(user::active_sessions))
        .route(
            "/api/v1/user/removeActiveSession",
            post(user::remove_session),
        )
        .route("/api/v1/user/plan/fetch", get(user::plans))
        .route("/api/v1/user/server/fetch", get(user::servers))
        .route("/api/v1/user/notice/fetch", get(user::notices))
        .route("/api/v1/user/invite/fetch", get(user::invite_fetch))
        .route("/api/v1/user/invite/save", get(user::invite_save))
        .route("/api/v1/user/invite/details", get(user::invite_details))
        .route("/api/v1/user/knowledge/fetch", get(user::knowledge))
        .route(
            "/api/v1/user/knowledge/getCategory",
            get(user::knowledge_categories),
        )
        .route("/api/v1/user/comm/config", get(user::comm_config))
        .route(
            "/api/v1/user/comm/getStripePublicKey",
            post(guest::stripe_public_key),
        )
        .route("/api/v1/user/stat/getTrafficLog", get(user::traffic_log))
        .route("/api/v1/user/gift-card/types", get(user::gift_card_types))
        .route("/api/v1/user/gift-card/check", post(user::gift_card_check))
        .route(
            "/api/v1/user/gift-card/redeem",
            post(user::gift_card_redeem),
        )
        .route(
            "/api/v1/user/gift-card/history",
            get(user::gift_card_history),
        )
        .route("/api/v1/user/gift-card/detail", get(user::gift_card_detail))
        .route(
            "/api/v1/user/telegram/getBotInfo",
            get(user::telegram_bot_info),
        )
        .route("/api/v1/user/ticket/fetch", get(user::ticket_fetch))
        .route("/api/v1/user/ticket/save", post(user::ticket_save))
        .route("/api/v1/user/ticket/reply", post(user::ticket_reply))
        .route("/api/v1/user/ticket/close", post(user::ticket_close))
        .route(
            "/api/v1/user/ticket/withdraw",
            post(user::withdrawal_create),
        )
        .route("/api/v1/user/withdrawal/fetch", get(user::withdrawal_fetch))
        .route(
            "/api/v1/user/withdrawal/detail",
            post(user::withdrawal_detail),
        )
        .route(
            "/api/v1/user/withdrawal/reply",
            post(user::withdrawal_reply),
        )
        .route("/api/v1/user/withdrawal/close", post(user::ticket_close))
        .route("/api/v1/user/order/save", post(order::save))
        .route("/api/v1/user/order/checkout", post(order::checkout))
        .route("/api/v1/user/order/check", get(order::check))
        .route("/api/v1/user/order/detail", get(order::detail))
        .route("/api/v1/user/order/fetch", get(order::fetch))
        .route(
            "/api/v1/user/order/getPaymentMethod",
            get(order::payment_methods),
        )
        .route("/api/v1/user/order/cancel", post(order::cancel))
        .route("/api/v1/user/coupon/check", post(order::coupon_check))
        .route(
            "/api/v1/user/balance_deposit/create",
            post(order::balance_deposit_create),
        )
        .route(
            "/api/v1/user/balance_deposit/detail",
            get(order::balance_deposit_detail),
        )
        .route(
            "/api/v1/balance_deposit/create",
            post(order::balance_deposit_create),
        )
        .route(
            "/api/v1/balance_deposit/detail",
            get(order::balance_deposit_detail),
        )
        .route(
            "/api/v1/balance_recharge/create",
            post(order::balance_deposit_create),
        )
        .route(
            "/api/v1/balance_recharge/detail",
            get(order::balance_deposit_detail),
        )
        // ---- server (v1 legacy + v2 machine) ----
        .route("/api/v1/server/UniProxy/config", get(server::config))
        .route("/api/v1/server/UniProxy/user", get(server::users))
        .route("/api/v1/server/UniProxy/push", post(server::push))
        .route("/api/v1/server/UniProxy/alive", post(server::alive))
        .route("/api/v1/server/UniProxy/alivelist", get(server::alive_list))
        .route("/api/v1/server/UniProxy/status", post(server::status))
        .route("/api/v1/server/ShadowsocksTidalab/user", get(server::users))
        .route(
            "/api/v1/server/ShadowsocksTidalab/submit",
            post(server::push),
        )
        .route("/api/v1/server/TrojanTidalab/config", get(server::config))
        .route("/api/v1/server/TrojanTidalab/user", get(server::users))
        .route("/api/v1/server/TrojanTidalab/submit", post(server::push))
        .route("/api/v2/server/handshake", any(server::handshake))
        .route("/api/v2/server/report", post(server::report))
        .route("/api/v2/server/config", get(server::config))
        .route("/api/v2/server/user", get(server::users))
        .route("/api/v2/server/push", post(server::push))
        .route("/api/v2/server/alive", post(server::alive))
        .route("/api/v2/server/alivelist", get(server::alive_list))
        .route("/api/v2/server/status", post(server::status))
        .route("/api/v2/server/machine/nodes", post(server::machine_nodes))
        .route(
            "/api/v2/server/machine/status",
            post(server::machine_status),
        )
        .merge(admin)
        .route("/", get(spa_index))
        .route(&admin_root, get(spa_index))
        .route("/settings.js", get(settings_js))
        .route("/settings.local.js", get(settings_local_js))
        .route("/images/{*path}", get(public_image))
        .route("/locales/{*path}", get(admin_locale))
        .route("/plugins/{code}/{*path}", get(plugin_static))
        .fallback(spa_index);

    // /assets/admin 静态资源必须在层栈之前注册：Router::layer 只作用于已注册路由，
    // 否则 ServeDir 会绕过超时/限额/压缩/安全头/CORS/x-request-id 等中间件。
    if state.cfg.admin_dist.exists() {
        app = app.nest_service("/assets/admin", ServeDir::new(&state.cfg.admin_dist));
    }

    app = app
        // TimeoutLayer 只覆盖当前已注册路由；/ws 在其后 merge，故豁免 30s 超时
        //（WebSocket 为长连接，整体超时会中断握手后的长连接）。
        .layer(TimeoutLayer::with_status_code(
            StatusCode::REQUEST_TIMEOUT,
            Duration::from_secs(30),
        ))
        .merge(Router::new().route("/ws", get(crate::ws::ws_handler)))
        .layer(DefaultBodyLimit::max(state.cfg.body_limit_bytes))
        .layer(CompressionLayer::new())
        .layer(CatchPanicLayer::custom(handle_panic))
        .layer(SetResponseHeaderLayer::overriding(
            HeaderName::from_static("content-security-policy"),
            HeaderValue::from_static(
                "default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; connect-src 'self' wss: https:; frame-ancestors 'none'; base-uri 'self'",
            ),
        ))
        .layer(SetResponseHeaderLayer::overriding(
            HeaderName::from_static("x-content-type-options"),
            HeaderValue::from_static("nosniff"),
        ))
        .layer(SetResponseHeaderLayer::overriding(
            HeaderName::from_static("referrer-policy"),
            HeaderValue::from_static("strict-origin-when-cross-origin"),
        ))
        .layer(SetResponseHeaderLayer::overriding(
            HeaderName::from_static("permissions-policy"),
            HeaderValue::from_static("camera=(), microphone=(), geolocation=()"),
        ))
        .layer(SetResponseHeaderLayer::overriding(
            HeaderName::from_static("x-frame-options"),
            HeaderValue::from_static("DENY"),
        ))
        .layer(TraceLayer::new_for_http());

    // HSTS 仅生产环境输出：build 时按 state.cfg.env 定格（与 W18 的 FBOARD_ENV 口径一致）。
    if is_production_env(&state.cfg.env) {
        app = app.layer(SetResponseHeaderLayer::overriding(
            HeaderName::from_static("strict-transport-security"),
            HeaderValue::from_static("max-age=31536000; includeSubDomains"),
        ));
    }

    // CORS 仅在显式配置 origins 时启用；为空时不加任何 CORS 层（禁止 Allow-Origin: *）。
    if !state.cfg.cors_origins.is_empty() {
        let origins: Vec<HeaderValue> = state
            .cfg
            .cors_origins
            .iter()
            .filter(|origin| origin.trim() != "*")
            .filter_map(|origin| origin.trim().parse::<HeaderValue>().ok())
            .collect();
        if !origins.is_empty() {
            app = app.layer(
                CorsLayer::new()
                    .allow_origin(AllowOrigin::list(origins))
                    .allow_methods([
                        Method::GET,
                        Method::POST,
                        Method::PUT,
                        Method::DELETE,
                        Method::OPTIONS,
                    ])
                    .allow_headers(Any)
                    .max_age(Duration::from_secs(3600)),
            );
        }
    }

    app.layer(PropagateRequestIdLayer::x_request_id())
        .layer(SetRequestIdLayer::x_request_id(MakeRequestUuid))
        .with_state(state.clone())
}

fn admin_router() -> Router<SharedState> {
    Router::new()
        // config & mail
        .route("/config/fetch", get(admin::config_fetch))
        .route("/config/save", post(admin::config_save))
        .route(
            "/config/getEmailTemplate",
            get(admin::config_email_template),
        )
        .route(
            "/config/setTelegramWebhook",
            post(admin::config_set_telegram_webhook),
        )
        .route("/config/testSendMail", post(admin::config_test_mail))
        .route("/mail/template/list", get(admin::mail_templates))
        .route("/mail/template/get", get(admin::mail_templates))
        .route("/mail/template/save", post(admin::mail_template_save))
        .route("/mail/template/reset", post(admin::mail_template_reset))
        .route("/mail/template/test", post(admin::mail_template_test))
        // plans
        .route("/plan/fetch", get(admin::plan_fetch))
        .route("/plan/save", post(admin::plan_save))
        .route("/plan/update", post(admin::plan_update))
        .route("/plan/drop", post(admin::plan_drop))
        .route("/plan/sort", post(admin::plan_sort))
        // server metadata
        .route("/server/group/fetch", get(admin::groups_fetch))
        .route("/server/group/save", post(admin::group_save))
        .route("/server/group/drop", post(admin::group_drop))
        .route("/server/route/fetch", get(admin::routes_fetch))
        .route("/server/route/save", post(admin::route_save))
        .route("/server/route/drop", post(admin::route_drop))
        .route(
            "/server/network-settings-template/fetch",
            get(admin::network_templates_fetch),
        )
        .route(
            "/server/network-settings-template/save",
            post(admin::network_template_save),
        )
        .route(
            "/server/network-settings-template/drop",
            post(admin::network_template_drop),
        )
        .route(
            "/server/cert-template/fetch",
            get(admin::cert_templates_fetch),
        )
        .route(
            "/server/cert-template/save",
            post(admin::cert_template_save),
        )
        .route(
            "/server/cert-template/drop",
            post(admin::cert_template_drop),
        )
        // nodes
        .route("/server/manage/getNodes", get(admin::servers_get_nodes))
        .route(
            "/server/manage/get-sort-nodes",
            get(admin::server_sort_nodes),
        )
        .route("/server/manage/save", post(admin::server_save))
        .route("/server/manage/update", post(admin::server_update))
        .route("/server/manage/drop", post(admin::server_drop))
        .route("/server/manage/copy", post(admin::server_copy))
        .route("/server/manage/sort", post(admin::server_sort))
        .route(
            "/server/manage/batchDelete",
            post(admin::server_batch_delete),
        )
        .route(
            "/server/manage/batchUpdate",
            post(admin::server_batch_update),
        )
        .route(
            "/server/manage/batchReplace",
            post(admin::server_batch_replace),
        )
        .route(
            "/server/manage/resetTraffic",
            post(admin::server_reset_traffic),
        )
        .route(
            "/server/manage/batchResetTraffic",
            post(admin::server_batch),
        )
        .route("/server/manage/restart", post(admin::server_restart))
        .route("/server/manage/upgrade", post(admin::server_upgrade))
        .route("/server/manage/batchUpgrade", post(admin::server_upgrade))
        .route(
            "/server/manage/get-virtual-nodes/{id}",
            get(admin::server_get_virtual_nodes),
        )
        .route(
            "/server/manage/save-virtual-nodes/{id}",
            post(admin::server_save_virtual_nodes),
        )
        .route(
            "/server/manage/get-children/{id}",
            get(admin::server_children),
        )
        .route(
            "/server/manage/create-child-node",
            post(admin::server_create_child),
        )
        .route(
            "/server/manage/update-child-node",
            post(admin::server_update_child),
        )
        // protocol definitions
        .route(
            "/server/protocols/definitions",
            get(admin::protocol_definitions),
        )
        .route("/server/protocols/types", get(admin::protocol_types))
        .route(
            "/server/protocols/definition/{type}",
            get(admin::protocol_definition),
        )
        .route(
            "/server/protocols/definition/{type}/fields",
            get(admin::protocol_fields),
        )
        .route(
            "/server/protocols/definition/{type}/validation",
            get(admin::protocol_validation),
        )
        // machines
        .route("/server/machine/fetch", get(admin::machines_fetch))
        .route("/server/machine/save", post(admin::machine_save))
        .route("/server/machine/drop", post(admin::machine_drop))
        .route(
            "/server/machine/resetToken",
            post(admin::machine_reset_token),
        )
        .route("/server/machine/getToken", get(admin::machine_get_token))
        .route(
            "/server/machine/installCommand",
            get(admin::machine_install_command),
        )
        .route("/server/machine/nodes", get(admin::machine_nodes))
        .route(
            "/server/machine/available-nodes",
            get(admin::machine_available_nodes),
        )
        .route(
            "/server/machine/bind-nodes",
            post(admin::machine_bind_nodes),
        )
        .route(
            "/server/machine/unbind-node",
            post(admin::machine_unbind_node),
        )
        .route("/server/machine/history", get(admin::machine_history))
        .route("/server/machine/upgrade", post(admin::machine_upgrade))
        .route("/server/machine/restart", post(admin::machine_restart))
        .route("/server/machine/stop", post(admin::machine_stop))
        .route("/server/machine/start", post(admin::machine_start))
        .route("/server/machine/reload", post(admin::machine_reload))
        .route(
            "/server/machine/batchUpgrade",
            post(admin::machine_batch_upgrade),
        )
        .route("/server/machine/ops-ack", get(admin::machine_ops_ack))
        // users
        .route("/user/fetch", post(admin_user::users_fetch))
        .route("/user/update", post(admin_user::user_update))
        .route("/user/getUserInfoById", get(admin_user::user_info_by_id))
        .route("/user/generate", post(admin_user::user_generate))
        .route("/user/dumpCSV", post(admin_user::user_dump_csv))
        .route("/user/sendMail", post(admin_user::user_send_mail))
        .route("/user/ban", post(admin_user::user_ban))
        .route("/user/resetSecret", post(admin_user::user_reset_secret))
        .route("/user/setInviteUser", post(admin_user::user_set_invite))
        .route("/user/inviteList", get(admin_user::user_invite_list))
        .route("/user/loginLogs", get(admin_user::user_login_logs))
        .route("/user/destroy", post(admin_user::user_destroy))
        // orders
        .route("/order/fetch", any(admin_user::orders_fetch))
        .route("/order/update", post(admin_user::order_update))
        .route("/order/assign", post(admin_user::order_assign))
        .route("/order/paid", post(admin_user::order_paid))
        .route("/order/cancel", post(admin_user::order_cancel))
        .route("/order/detail", post(admin_user::order_detail))
        .route(
            "/order/bulk-confirm-commission",
            post(admin_user::order_bulk_commission),
        )
        // stats
        .route("/stat/getStats", get(admin_content::stat_stats))
        .route("/stat/getOverride", get(admin_content::stat_override))
        .route(
            "/stat/getServerLastRank",
            get(admin_content::stat_last_rank),
        )
        .route(
            "/stat/getServerYesterdayRank",
            get(admin_content::stat_last_rank),
        )
        .route("/stat/getOrder", get(admin_content::stat_order))
        .route("/stat/getStatUser", any(admin_content::stat_user))
        .route("/stat/getRanking", get(admin_content::stat_ranking))
        .route("/stat/getStatRecord", get(admin_content::stat_record))
        .route("/stat/getTrafficRank", get(admin_content::stat_ranking))
        // notices
        .route("/notice/fetch", get(admin_content::notices_fetch))
        .route("/notice/detail", get(admin_content::notice_detail))
        .route("/notice/save", post(admin_content::notice_save))
        .route("/notice/update", post(admin_content::notice_save))
        .route("/notice/drop", post(admin_content::notice_drop))
        .route("/notice/show", post(admin_content::notice_show))
        .route("/notice/sort", post(admin_content::notice_sort))
        // tickets
        .route("/ticket/fetch", any(admin_content::tickets_fetch))
        .route("/ticket/reply", post(admin_content::ticket_reply))
        .route(
            "/ticket/message/update",
            post(admin_content::ticket_message_update),
        )
        .route(
            "/ticket/message/recall",
            post(admin_content::ticket_message_recall),
        )
        .route("/ticket/close", post(admin_content::ticket_close))
        .route("/ticket/bulk-close", post(admin_content::ticket_close))
        // withdrawals
        .route("/withdrawal/fetch", any(admin_content::withdrawals_fetch))
        .route(
            "/withdrawal/confirm",
            post(admin_content::withdrawal_confirm),
        )
        .route("/withdrawal/close", post(admin_content::withdrawal_close))
        .route(
            "/withdrawal/{id}/messages",
            get(admin_content::withdrawal_messages),
        )
        .route(
            "/withdrawal/{id}/reply",
            post(admin_content::withdrawal_reply),
        )
        // coupons
        .route("/coupon/fetch", any(admin_content::coupons_fetch))
        .route("/coupon/generate", post(admin_content::coupon_generate))
        .route("/coupon/drop", post(admin_content::coupon_drop))
        .route("/coupon/show", post(admin_content::coupon_show))
        .route("/coupon/update", post(admin_content::coupon_update))
        .route("/coupon/batchDrop", post(admin_content::coupon_batch_drop))
        .route(
            "/coupon/dropExpired",
            post(admin_content::coupon_drop_expired),
        )
        .route(
            "/coupon/dropDepleted",
            post(admin_content::coupon_drop_depleted),
        )
        // gift cards
        .route("/gift-card/templates", any(admin_content::gift_templates))
        .route(
            "/gift-card/create-template",
            post(admin_content::gift_template_save),
        )
        .route(
            "/gift-card/update-template",
            post(admin_content::gift_template_save),
        )
        .route(
            "/gift-card/delete-template",
            post(admin_content::gift_template_delete),
        )
        .route(
            "/gift-card/sort-templates",
            post(admin_content::gift_template_sort),
        )
        .route(
            "/gift-card/generate-codes",
            post(admin_content::gift_generate_codes),
        )
        .route("/gift-card/codes", any(admin_content::gift_codes))
        .route(
            "/gift-card/toggle-code",
            post(admin_content::gift_code_toggle),
        )
        .route(
            "/gift-card/export-codes",
            get(admin_content::gift_codes_export),
        )
        .route(
            "/gift-card/update-code",
            post(admin_content::gift_code_toggle),
        )
        .route(
            "/gift-card/delete-code",
            post(admin_content::gift_code_toggle),
        )
        .route("/gift-card/usages", any(admin_content::gift_usages))
        .route("/gift-card/statistics", any(admin_content::gift_statistics))
        .route("/gift-card/types", get(admin_content::gift_types))
        // knowledge
        .route("/knowledge/fetch", get(admin_content::knowledge_fetch))
        .route(
            "/knowledge/getCategory",
            get(admin_content::knowledge_categories),
        )
        .route("/knowledge/save", post(admin_content::knowledge_save))
        .route("/knowledge/show", post(admin_content::knowledge_show))
        .route("/knowledge/drop", post(admin_content::knowledge_drop))
        .route("/knowledge/sort", post(admin_content::knowledge_sort))
        // payments
        .route("/payment/fetch", get(admin_user::payments_fetch))
        .route(
            "/payment/getPaymentMethods",
            get(admin_user::payment_methods),
        )
        .route("/payment/getPaymentForm", post(admin_user::payment_form))
        .route("/payment/save", post(admin_user::payment_save))
        .route("/payment/drop", post(admin_user::payment_drop))
        .route("/payment/copy", post(admin_user::payment_copy))
        .route("/payment/show", post(admin_user::payment_show))
        .route("/payment/sort", post(admin_user::payment_sort))
        .route("/payment/resetUuid", post(admin_user::payment_reset_uuid))
        // system
        .route("/system/getSystemStatus", get(admin_content::system_status))
        .route(
            "/system/getQueueStats",
            get(admin_content::system_queue_stats),
        )
        .route(
            "/system/getQueueWorkload",
            get(admin_content::system_queue_workload),
        )
        .route(
            "/system/getHorizonFailedJobs",
            get(admin_content::system_failed_jobs),
        )
        .route("/system/getAuditLog", any(admin_content::system_audit_log))
        // plugins
        .route("/plugin/types", get(admin_content::plugin_types))
        .route("/plugin/getPlugins", get(admin_content::plugins_list))
        .route(
            "/plugin/upload",
            post(admin_content::plugin_upload).layer(DefaultBodyLimit::max(32 * 1024 * 1024)),
        )
        .route("/plugin/delete", post(admin_content::plugin_delete))
        .route("/plugin/install", post(admin_content::plugin_install))
        .route("/plugin/uninstall", post(admin_content::plugin_uninstall))
        .route("/plugin/enable", post(admin_content::plugin_enable))
        .route("/plugin/disable", post(admin_content::plugin_disable))
        .route("/plugin/config", get(admin_content::plugin_config_get))
        .route("/plugin/config", post(admin_content::plugin_config_update))
        .route("/plugin/upgrade", post(admin_content::plugin_upgrade))
        .route("/plugin/readme", get(admin_content::plugin_readme))
        .route(
            "/plugin/staticFiles",
            get(admin_content::plugin_static_files),
        )
        .route("/plugin/ui", get(admin_content::plugin_ui))
        .route("/plugin/ui/nav", get(admin_content::plugin_ui_nav))
        .route("/plugin/action", post(admin_content::plugin_action))
        // traffic reset
        .route(
            "/traffic-reset/logs",
            get(admin_content::traffic_reset_logs),
        )
        .route(
            "/traffic-reset/stats",
            get(admin_content::traffic_reset_stats),
        )
        .route(
            "/traffic-reset/user/{userId}/history",
            get(admin_content::traffic_reset_user_history),
        )
        .route(
            "/traffic-reset/reset-user",
            post(admin_content::traffic_reset_user),
        )
}

async fn settings_js(State(state): State<SharedState>) -> Response {
    let settings = state.settings().await;
    let secure_path = settings.secure_path(&state.cfg.app_key);
    let payload = serde_json::json!({
        "base_url": "/",
        "title": settings.str("app_name", "Fboard"),
        "version": env!("CARGO_PKG_VERSION"),
        "logo": settings.str("logo", ""),
        "secure_path": secure_path,
    });
    (
        StatusCode::OK,
        [(
            axum::http::header::CONTENT_TYPE,
            "application/javascript; charset=utf-8",
        )],
        format!(
            "window.settings = Object.assign({{}}, window.settings || {{}}, {});",
            payload
        ),
    )
        .into_response()
}

async fn settings_local_js() -> Response {
    (
        StatusCode::OK,
        [(
            axum::http::header::CONTENT_TYPE,
            "application/javascript; charset=utf-8",
        )],
        "/* Fboard: local overrides (none) */",
    )
        .into_response()
}

async fn public_image(State(state): State<SharedState>, Path(path): Path<String>) -> Response {
    if path.contains("..") {
        return (StatusCode::NOT_FOUND, "Not Found").into_response();
    }
    let mut roots = vec![std::path::PathBuf::from("public/images")];
    roots.push(state.cfg.admin_dist.join("images"));
    for root in roots {
        let candidate = root.join(&path);
        match tokio::fs::read(&candidate).await {
            Ok(bytes) => {
                let mime = match candidate
                    .extension()
                    .and_then(|v| v.to_str())
                    .unwrap_or("")
                    .to_ascii_lowercase()
                    .as_str()
                {
                    "svg" => "image/svg+xml",
                    "png" => "image/png",
                    "jpg" | "jpeg" => "image/jpeg",
                    "gif" => "image/gif",
                    "webp" => "image/webp",
                    "ico" => "image/x-icon",
                    _ => "application/octet-stream",
                };
                return (StatusCode::OK, [("content-type", mime)], bytes).into_response();
            }
            Err(_) => continue,
        }
    }
    if path == "favicon.svg" {
        const FAVICON: &str = "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 64 64\"><rect width=\"64\" height=\"64\" rx=\"14\" fill=\"#18181b\"/><path d=\"M18 44V20h12a8 8 0 0 1 0 16h-6v8zm6-14h6a2 2 0 0 0 0-4h-6z\" fill=\"#fff\"/></svg>";
        return (StatusCode::OK, [("content-type", "image/svg+xml")], FAVICON).into_response();
    }
    (StatusCode::NOT_FOUND, "Not Found").into_response()
}

async fn admin_locale(State(state): State<SharedState>, Path(path): Path<String>) -> Response {
    if path.contains("..") || !path.ends_with(".js") {
        return (StatusCode::NOT_FOUND, "Not Found").into_response();
    }
    let candidate = state.cfg.admin_dist.join("locales").join(&path);
    match tokio::fs::read(&candidate).await {
        Ok(bytes) => (
            StatusCode::OK,
            [("content-type", "application/javascript; charset=utf-8")],
            bytes,
        )
            .into_response(),
        Err(_) => (StatusCode::NOT_FOUND, "Not Found").into_response(),
    }
}

async fn spa_index(State(state): State<SharedState>, uri: Uri) -> Response {
    let path = uri.path();
    if path.starts_with("/api/") || path.starts_with("/assets/") || path.starts_with("/plugins/") {
        return (StatusCode::NOT_FOUND, "Not Found").into_response();
    }
    let settings = state.settings().await;
    let secure_path = settings.secure_path(&state.cfg.app_key);
    let title = settings.str("app_name", "Fboard");
    let logo = settings.str("logo", "");
    let version = env!("CARGO_PKG_VERSION");
    let injection = format!(
        "<script>window.settings = {{ base_url: \"/\", title: {}, version: {}, logo: {}, secure_path: {} }};</script>",
        serde_json::to_string(&title).unwrap_or_else(|_| "\"Fboard\"".into()),
        serde_json::to_string(version).unwrap_or_else(|_| "\"0.1.0\"".into()),
        serde_json::to_string(&logo).unwrap_or_else(|_| "\"\"".into()),
        serde_json::to_string(&secure_path).unwrap_or_else(|_| "\"admin\"".into()),
    );

    let mut locale_tags = String::new();
    if let Ok(mut entries) = tokio::fs::read_dir(state.cfg.admin_dist.join("locales")).await {
        let mut files = Vec::new();
        while let Ok(Some(entry)) = entries.next_entry().await {
            if let Some(name) = entry.file_name().to_str() {
                if name.ends_with(".js") {
                    files.push(name.to_string());
                }
            }
        }
        files.sort();
        for file in files {
            locale_tags.push_str(&format!(
                "<script src=\"/assets/admin/locales/{file}\"></script>"
            ));
        }
    }

    let index = state.cfg.admin_dist.join("index.html");
    if let Ok(html) = tokio::fs::read_to_string(&index).await {
        if let Some(pos) = html.find("</head>") {
            let mut out = String::with_capacity(html.len() + injection.len() + locale_tags.len());
            out.push_str(&html[..pos]);
            out.push_str(&injection);
            out.push_str(&locale_tags);
            out.push_str(&html[pos..]);
            return Html(out).into_response();
        }
        return Html(html).into_response();
    }

    let placeholder = format!(
        "<!doctype html><html><head><meta charset=\"utf-8\"><title>{title}</title>{injection}</head><body style=\"font-family:sans-serif;padding:40px\"><h1>{title} · Rust core</h1><p>管理后台静态资源尚未构建。</p><p>请在此工作树中执行 <code>bun install && bun run build</code>（或设置 <code>FBOARD_ADMIN_DIST</code> 指向已构建的 admin 产物）。</p><p>API 基址：<code>/api/v2/{secure_path}</code></p></body></html>"
    );
    Html(placeholder).into_response()
}

async fn plugin_static(
    State(state): State<SharedState>,
    Path((code, path)): Path<(String, String)>,
) -> Response {
    if !code
        .chars()
        .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '_' || c == '-')
    {
        return (StatusCode::NOT_FOUND, "Not Found").into_response();
    }
    if path.contains("..") {
        return (StatusCode::NOT_FOUND, "Not Found").into_response();
    }
    let allowed = [
        ".html", ".htm", ".css", ".js", ".mjs", ".jsx", ".ts", ".json", ".xml", ".svg", ".png",
        ".jpg", ".jpeg", ".gif", ".webp", ".bmp", ".ico", ".avif", ".woff", ".woff2", ".ttf",
        ".eot", ".otf", ".wasm", ".pdf", ".txt", ".md", ".map",
    ];
    let lower = path.to_lowercase();
    if !allowed.iter().any(|ext| lower.ends_with(ext)) {
        return (StatusCode::NOT_FOUND, "Not Found").into_response();
    }
    for dir in &state.cfg.plugin_dirs {
        let candidate = dir.join(&code).join("public").join(&path);
        if candidate.is_file() {
            return match tokio::fs::read(&candidate).await {
                Ok(bytes) => {
                    let mime = mime_for(&candidate);
                    ([(axum::http::header::CONTENT_TYPE, mime)], bytes).into_response()
                }
                Err(_) => (StatusCode::NOT_FOUND, "Not Found").into_response(),
            };
        }
    }
    (StatusCode::NOT_FOUND, "Not Found").into_response()
}

fn mime_for(path: &std::path::Path) -> &'static str {
    match path
        .extension()
        .and_then(|e| e.to_str())
        .unwrap_or("")
        .to_ascii_lowercase()
        .as_str()
    {
        "js" | "mjs" => "application/javascript",
        "css" => "text/css",
        "json" => "application/json",
        "svg" => "image/svg+xml",
        "png" => "image/png",
        "jpg" | "jpeg" => "image/jpeg",
        "gif" => "image/gif",
        "webp" => "image/webp",
        "ico" => "image/x-icon",
        "woff2" => "font/woff2",
        "woff" => "font/woff",
        "ttf" => "font/ttf",
        "wasm" => "application/wasm",
        "html" | "htm" => "text/html; charset=utf-8",
        _ => "application/octet-stream",
    }
}

async fn healthz() -> Response {
    (StatusCode::OK, "ok\n").into_response()
}

async fn version() -> axum::Json<serde_json::Value> {
    axum::Json(json!({
        "name": "fboard",
        "version": env!("CARGO_PKG_VERSION"),
        "git_sha": option_env!("FBOARD_GIT_SHA").unwrap_or("unknown"),
    }))
}

fn handle_panic(err: Box<dyn std::any::Any + Send + 'static>) -> Response {
    if let Some(msg) = err.downcast_ref::<String>() {
        tracing::error!(panic = %msg, "request handler panicked");
    } else if let Some(msg) = err.downcast_ref::<&str>() {
        tracing::error!(panic = %msg, "request handler panicked");
    } else {
        tracing::error!(panic = ?err, "request handler panicked");
    }
    (
        StatusCode::INTERNAL_SERVER_ERROR,
        axum::Json(json!({
            "status": "fail",
            "message": "服务器内部错误",
            "data": null,
            "error": null,
        })),
    )
        .into_response()
}

/// readyz 的纯状态映射：ledger 为 None 表示账本查询失败或超时。
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum ReadyzState {
    Ready,
    DatabaseUnavailable,
    /// 账本不干净：存在 drift 或 pending（ledger_clean 只查账本，不查 information_schema）。
    MigrationLedgerNotClean,
    MigrationLedgerUnavailable,
}

fn readyz_state(db_ok: bool, ledger_clean: Option<bool>) -> ReadyzState {
    if !db_ok {
        return ReadyzState::DatabaseUnavailable;
    }
    match ledger_clean {
        Some(true) => ReadyzState::Ready,
        Some(false) => ReadyzState::MigrationLedgerNotClean,
        None => ReadyzState::MigrationLedgerUnavailable,
    }
}

fn readyz_response(state: ReadyzState) -> (StatusCode, &'static str) {
    match state {
        ReadyzState::Ready => (StatusCode::OK, "ready\n"),
        ReadyzState::DatabaseUnavailable => {
            (StatusCode::SERVICE_UNAVAILABLE, "database unavailable\n")
        }
        ReadyzState::MigrationLedgerNotClean => (
            StatusCode::SERVICE_UNAVAILABLE,
            "migration ledger not clean: drift or pending\n",
        ),
        ReadyzState::MigrationLedgerUnavailable => (
            StatusCode::SERVICE_UNAVAILABLE,
            "migration ledger unavailable\n",
        ),
    }
}

async fn readyz(State(state): State<SharedState>) -> Response {
    let db_ok = matches!(
        tokio::time::timeout(
            Duration::from_secs(2),
            sqlx::query("SELECT 1").execute(&state.db),
        )
        .await,
        Ok(Ok(_))
    );
    // DB 不可达时短路不查账本；可达后才查账本（轻量查询，不碰 information_schema）。
    let ledger_clean = if db_ok {
        match tokio::time::timeout(
            Duration::from_secs(2),
            crate::migrate::ledger_clean(&state.db),
        )
        .await
        {
            Ok(Ok(clean)) => Some(clean),
            _ => None,
        }
    } else {
        None
    };
    let (status, body) = readyz_response(readyz_state(db_ok, ledger_clean));
    (status, body).into_response()
}

const MACHINE_RECENT_WINDOW_SECS: i64 = 300;

/// 纯函数：窗口内（含边界）算新近；未来时间戳（时钟偏差）算新近；从未上报算陈旧。
fn is_machine_recent(last_seen_at: Option<i64>, now_ts: i64) -> bool {
    last_seen_at.is_some_and(|ts| now_ts.saturating_sub(ts) <= MACHINE_RECENT_WINDOW_SECS)
}

fn classify_machines(last_seen: &[Option<i64>], now_ts: i64) -> (i64, i64) {
    let recent = last_seen
        .iter()
        .filter(|ts| is_machine_recent(**ts, now_ts))
        .count() as i64;
    (recent, last_seen.len() as i64 - recent)
}

/// 常量时间字节比较：长度不同预置 diff，异长也走完 max(len) 循环，不短路泄露长度外信息。
fn ct_eq(a: &[u8], b: &[u8]) -> bool {
    let mut diff: u8 = u8::from(a.len() != b.len());
    for i in 0..a.len().max(b.len()) {
        diff |= a.get(i).copied().unwrap_or(0) ^ b.get(i).copied().unwrap_or(0);
    }
    diff == 0
}

/// 解析 `/proc/self/status` 的 `VmRSS` 行（单位 kB）为字节；缺行/格式异常/溢出返回 None。
fn parse_rss_bytes(status_text: &str) -> Option<u64> {
    let line = status_text.lines().find(|l| l.starts_with("VmRSS:"))?;
    let mut fields = line["VmRSS:".len()..].split_whitespace();
    let kb: u64 = fields.next()?.parse().ok()?;
    if let Some(unit) = fields.next() {
        if unit != "kB" {
            return None;
        }
    }
    kb.checked_mul(1024)
}

/// 当前进程 RSS 字节数；非 Linux 或读不到 `/proc/self/status` 时为 0。
fn current_rss_bytes() -> u64 {
    #[cfg(target_os = "linux")]
    {
        std::fs::read_to_string("/proc/self/status")
            .ok()
            .and_then(|s| parse_rss_bytes(&s))
            .unwrap_or(0)
    }
    #[cfg(not(target_os = "linux"))]
    {
        0
    }
}

async fn metrics(State(state): State<SharedState>, headers: HeaderMap) -> Response {
    // 警告：未配置 metrics_token 时 /metrics 无鉴权公开暴露，生产环境应配置 token
    // 并仅通过内网/反向代理限制访问。
    if let Some(token) = &state.cfg.metrics_token {
        let bearer_ok = headers
            .get(axum::http::header::AUTHORIZATION)
            .and_then(|value| value.to_str().ok())
            .and_then(|value| value.strip_prefix("Bearer "))
            .is_some_and(|candidate| ct_eq(candidate.as_bytes(), token.as_bytes()));
        let header_ok = headers
            .get("x-metrics-token")
            .and_then(|value| value.to_str().ok())
            .is_some_and(|candidate| ct_eq(candidate.as_bytes(), token.as_bytes()));
        if !bearer_ok && !header_ok {
            return (StatusCode::UNAUTHORIZED, "unauthorized\n").into_response();
        }
    }
    let users: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM v2_user")
        .fetch_one(&state.db)
        .await
        .unwrap_or(0);
    let now_ts = crate::util::now();
    // DB 失败回退空表 → 两项计数均为 0，不影响其他指标输出。
    let machine_seen: Vec<Option<i64>> =
        sqlx::query_scalar("SELECT CAST(last_seen_at AS SIGNED) FROM v2_server_machine")
            .fetch_all(&state.db)
            .await
            .unwrap_or_default();
    let (machines_recent, machines_stale) = classify_machines(&machine_seen, now_ts);
    let body = format!(
        "fboard_up 1\n\
fboard_uptime_seconds {}\n\
fboard_database_up {}\n\
fboard_users_total {}\n\
fboard_plugins_total {}\n\
fboard_ws_connections {}\n\
fboard_machines_recent_total {}\n\
fboard_machines_stale_total {}\n\
fboard_redis_enabled {}\n\
# HELP fboard_db_pool_size Current size of the MySQL connection pool.\n\
# TYPE fboard_db_pool_size gauge\n\
fboard_db_pool_size {}\n\
# HELP fboard_db_pool_idle Idle connections in the MySQL connection pool.\n\
# TYPE fboard_db_pool_idle gauge\n\
fboard_db_pool_idle {}\n\
# HELP fboard_process_rss_bytes Resident set size of the current process in bytes.\n\
# TYPE fboard_process_rss_bytes gauge\n\
fboard_process_rss_bytes {}\n",
        now_ts - state.started_at,
        if sqlx::query("SELECT 1").execute(&state.db).await.is_ok() {
            1
        } else {
            0
        },
        users,
        state.plugin.all().len(),
        state.ws.connection_count(),
        machines_recent,
        machines_stale,
        if state.redis.is_some() { 1 } else { 0 },
        state.db.size(),
        state.db.num_idle(),
        current_rss_bytes(),
    );
    (
        [(
            axum::http::header::CONTENT_TYPE,
            "text/plain; version=0.0.4",
        )],
        body,
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::{classify_machines, ct_eq, is_machine_recent, is_production_env, parse_rss_bytes};

    const NOW: i64 = 1_700_000_000;

    #[test]
    fn machine_recent_at_exact_window_boundary() {
        assert!(is_machine_recent(Some(NOW - 300), NOW));
        assert!(is_machine_recent(Some(NOW), NOW));
    }

    #[test]
    fn machine_stale_just_beyond_window() {
        assert!(!is_machine_recent(Some(NOW - 301), NOW));
    }

    #[test]
    fn machine_future_last_seen_is_recent() {
        assert!(is_machine_recent(Some(NOW + 60), NOW));
    }

    #[test]
    fn machine_never_seen_is_stale() {
        assert!(!is_machine_recent(None, NOW));
    }

    #[test]
    fn machine_extreme_timestamps_do_not_overflow() {
        assert!(!is_machine_recent(Some(i64::MIN), 0));
        assert!(is_machine_recent(Some(i64::MAX), 0));
        assert!(!is_machine_recent(Some(i64::MIN), i64::MAX));
        assert!(is_machine_recent(Some(i64::MAX), i64::MIN));
    }

    #[test]
    fn classify_machines_counts_recent_and_stale() {
        let seen = [Some(NOW), Some(NOW - 300), Some(NOW - 301), None];
        assert_eq!(classify_machines(&seen, NOW), (2, 2));
        assert_eq!(classify_machines(&[], NOW), (0, 0));
    }

    #[test]
    fn readyz_clean_ledger_is_200_ready() {
        let state = super::readyz_state(true, Some(true));
        assert_eq!(state, super::ReadyzState::Ready);
        assert_eq!(
            super::readyz_response(state),
            (axum::http::StatusCode::OK, "ready\n")
        );
    }

    #[test]
    fn readyz_drift_or_pending_ledger_is_503_with_reason() {
        let state = super::readyz_state(true, Some(false));
        assert_eq!(state, super::ReadyzState::MigrationLedgerNotClean);
        let (status, body) = super::readyz_response(state);
        assert_eq!(status, axum::http::StatusCode::SERVICE_UNAVAILABLE);
        assert!(body.contains("drift"), "body missing drift: {body}");
        assert!(body.contains("pending"), "body missing pending: {body}");
    }

    #[test]
    fn readyz_ledger_error_is_503() {
        let state = super::readyz_state(true, None);
        assert_eq!(state, super::ReadyzState::MigrationLedgerUnavailable);
        assert_eq!(
            super::readyz_response(state).0,
            axum::http::StatusCode::SERVICE_UNAVAILABLE
        );
    }

    #[test]
    fn readyz_database_unavailable_is_503_regardless_of_ledger() {
        for ledger in [Some(true), Some(false), None] {
            let state = super::readyz_state(false, ledger);
            assert_eq!(state, super::ReadyzState::DatabaseUnavailable);
            assert_eq!(
                super::readyz_response(state),
                (
                    axum::http::StatusCode::SERVICE_UNAVAILABLE,
                    "database unavailable\n"
                )
            );
        }
    }

    #[test]
    fn parse_rss_normal_line() {
        let status = "Name:\tfboard\nVmRSS:\t   20480 kB\nVmSize:\t 99999 kB\n";
        assert_eq!(parse_rss_bytes(status), Some(20480 * 1024));
    }

    #[test]
    fn parse_rss_missing_line_and_empty() {
        assert_eq!(parse_rss_bytes("Name:\tfboard\nVmSize:\t 1024 kB\n"), None);
        assert_eq!(parse_rss_bytes(""), None);
    }

    #[test]
    fn parse_rss_abnormal_format() {
        assert_eq!(parse_rss_bytes("VmRSS: abc kB\n"), None);
        assert_eq!(parse_rss_bytes("VmRSS: -1 kB\n"), None);
        assert_eq!(parse_rss_bytes("VmRSS:\n"), None);
        assert_eq!(parse_rss_bytes("VmRSS: 1024 MB\n"), None);
    }

    #[test]
    fn parse_rss_overflow() {
        assert_eq!(parse_rss_bytes("VmRSS: 18446744073709551615 kB\n"), None);
        assert_eq!(parse_rss_bytes("VmRSS: 99999999999999999999999 kB\n"), None);
    }

    #[test]
    fn ct_eq_equal_and_empty() {
        assert!(ct_eq(b"secret-token", b"secret-token"));
        assert!(ct_eq(b"", b""));
        assert!(ct_eq(b"x", b"x"));
    }

    #[test]
    fn ct_eq_unequal_same_length() {
        assert!(!ct_eq(b"secret-token", b"secret-tokeX"));
        assert!(!ct_eq(b"a", b"b"));
    }

    #[test]
    fn ct_eq_different_lengths() {
        assert!(!ct_eq(b"secret", b"secret-token"));
        assert!(!ct_eq(b"secret-token", b"secret"));
        assert!(!ct_eq(b"", b"x"));
        assert!(!ct_eq(b"x", b""));
        // 前缀相等但长度不同也必须 false
        assert!(!ct_eq(b"abc", b"abcd"));
    }

    #[test]
    fn production_env_only_matches_production() {
        assert!(is_production_env("production"));
        assert!(is_production_env("Production"));
        assert!(is_production_env(" PRODUCTION "));
        assert!(!is_production_env("development"));
        assert!(!is_production_env("prod"));
        assert!(!is_production_env(""));
    }
}
