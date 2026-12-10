use std::collections::HashMap;

use async_trait::async_trait;
use serde_json::{json, Value};

use crate::plugin::{NativePlugin, PluginContext, PluginKind, PluginMeta};
use crate::util;

pub struct EpayPlugin;

fn config_fields() -> Value {
    json!({
        "url": {
            "type": "string",
            "label": "支付网关地址",
            "placeholder": "https://pay.example.com",
            "description": "请填写完整的支付网关地址，包括协议（http 或 https）",
            "required": true,
            "value": ""
        },
        "pid": {
            "type": "string",
            "label": "商户 ID",
            "placeholder": "",
            "description": "请填写商户 ID",
            "required": true,
            "value": ""
        },
        "key": {
            "type": "string",
            "label": "通信密钥",
            "placeholder": "",
            "description": "V1 通信密钥（MD5 签名）；V2 模式不使用，可留空",
            "required": false,
            "value": ""
        },
        "api_version": {
            "type": "select",
            "label": "接口版本",
            "description": "V2 改用 /api/pay/create 与 RSA 签名，须同时填写商户私钥与平台公钥",
            "required": false,
            "value": "v1",
            "options": [
                {"value": "v1", "label": "V1（mapi.php + MD5，默认）"},
                {"value": "v2", "label": "V2（/api/pay/create + RSA）"}
            ]
        },
        "private_key": {
            "type": "text",
            "label": "商户私钥（V2）",
            "description": "V2 必填：商户后台生成的 RSA 商户私钥（PEM），用于请求签名",
            "required": false,
            "value": ""
        },
        "platform_public_key": {
            "type": "text",
            "label": "平台公钥（V2）",
            "description": "V2 必填：平台公钥（PEM），用于响应与异步回调验签",
            "required": false,
            "value": ""
        },
        "type": {
            "type": "string",
            "label": "支付类型",
            "placeholder": "alipay",
            "description": "下单必填，如 alipay / wxpay / qqpay；留空可能被网关拒绝",
            "required": false,
            "value": ""
        },
        "pay_mode": {
            "type": "select",
            "label": "支付方式",
            "description": "统一调用网关 mapi.php 下单：跳转取响应 payurl，二维码取响应 qrcode（字段缺失时互为兜底）",
            "required": false,
            "value": "redirect",
            "options": [
                {"value": "redirect", "label": "跳转（默认，取 payurl 跳转）"},
                {"value": "qrcode", "label": "二维码（取 qrcode 扫码）"}
            ]
        },
        "return_url_enabled": {
            "type": "select",
            "label": "跳转通知地址（return_url）",
            "description": "mapi.php 中 return_url 为可选参数；禁用后下单请求不再携带该参数（不参与签名）",
            "required": false,
            "value": "1",
            "options": [
                {"value": "1", "label": "启用（默认，支付后跳回订单页）"},
                {"value": "0", "label": "禁用（下单不发送 return_url）"}
            ]
        }
    })
}

#[async_trait]
impl NativePlugin for EpayPlugin {
    fn meta(&self) -> PluginMeta {
        PluginMeta {
            code: "epay".into(),
            name: "EPay".into(),
            kind: PluginKind::Payment,
            version: "1.0.0".into(),
            description: "EPay 聚合支付".into(),
            author: "Fboard".into(),
            builtin: true,
            path: None,
            config_fields: config_fields(),
            readme: "# EPay\n\n配置支付网关地址、商户 ID 与通信密钥即可使用。".into(),
        }
    }

    fn payment_methods(&self) -> Vec<String> {
        vec!["EPay".into()]
    }

    async fn call(
        &self,
        method: &str,
        params: &Value,
        _ctx: &PluginContext<'_>,
    ) -> anyhow::Result<Value> {
        match method {
            "payment.methods" => Ok(json!(["EPay"])),
            "payment.form" => Ok(config_fields()),
            "payment.pay" => {
                let config = params.get("config").cloned().unwrap_or_else(|| json!({}));
                let order = params.get("order").cloned().unwrap_or_else(|| json!({}));
                let trade_no = order
                    .get("trade_no")
                    .and_then(|v| v.as_str())
                    .unwrap_or_default();
                let amount = order
                    .get("total_amount")
                    .and_then(|v| v.as_i64())
                    .unwrap_or(0);
                let notify_url = order
                    .get("notify_url")
                    .and_then(|v| v.as_str())
                    .unwrap_or_default();
                let return_url = order
                    .get("return_url")
                    .and_then(|v| v.as_str())
                    .unwrap_or_default();
                let client_ip = order
                    .get("client_ip")
                    .and_then(|v| v.as_str())
                    .unwrap_or_default();
                pay(&config, trade_no, amount, notify_url, return_url, client_ip).await
            }
            "payment.notify" => {
                let config = params.get("config").cloned().unwrap_or_else(|| json!({}));
                let values: HashMap<String, Value> = params
                    .get("params")
                    .and_then(|v| v.as_object())
                    .map(|map| map.iter().map(|(k, v)| (k.clone(), v.clone())).collect())
                    .unwrap_or_default();
                notify(&config, &values).ok_or_else(|| anyhow::anyhow!("EPay 验签失败"))
            }
            other => anyhow::bail!("unsupported method: {other}"),
        }
    }
}

/// return_url 开关：缺省启用，仅显式 "0"/"false"/0/false 时禁用。
fn return_url_enabled(config: &Value) -> bool {
    match config.get("return_url_enabled") {
        Some(Value::Bool(v)) => *v,
        Some(Value::Number(v)) => v.as_i64() != Some(0),
        Some(Value::String(v)) => !(v == "0" || v.eq_ignore_ascii_case("false")),
        _ => true,
    }
}

fn is_v2(config: &Value) -> bool {
    config.get("api_version").and_then(|v| v.as_str()) == Some("v2")
}

/// V1/V2 共用的未签名下单参数（不含 sign/sign_type）。
fn base_params(
    config: &Value,
    trade_no: &str,
    amount_cents: i64,
    notify_url: &str,
    return_url: &str,
    client_ip: &str,
) -> Option<Vec<(String, String)>> {
    let pid = config.get("pid").and_then(|v| v.as_str())?;
    let mut params: Vec<(String, String)> = vec![
        (
            "money".into(),
            format!("{:.2}", amount_cents as f64 / 100.0),
        ),
        ("name".into(), trade_no.into()),
        ("notify_url".into(), notify_url.into()),
        ("out_trade_no".into(), trade_no.into()),
        ("pid".into(), pid.into()),
    ];
    // return_url 开关（默认启用）：禁用时不发送该参数且不参与签名
    if return_url_enabled(config) {
        params.push(("return_url".into(), return_url.into()));
    }
    if let Some(ty) = config
        .get("type")
        .and_then(|v| v.as_str())
        .filter(|v| !v.is_empty())
    {
        params.push(("type".into(), ty.into()));
    }
    // 文档要求 clientip 必填（下单用户 IP），有值才带入并参与签名
    if !client_ip.is_empty() {
        params.push(("clientip".into(), client_ip.into()));
    }
    Some(params)
}

fn signed_params(
    config: &Value,
    trade_no: &str,
    amount_cents: i64,
    notify_url: &str,
    return_url: &str,
    client_ip: &str,
) -> Option<Vec<(String, String)>> {
    let key = config.get("key").and_then(|v| v.as_str())?;
    let mut params = base_params(
        config,
        trade_no,
        amount_cents,
        notify_url,
        return_url,
        client_ip,
    )?;
    params.sort_by(|a, b| a.0.cmp(&b.0));
    let query = params
        .iter()
        .map(|(k, v)| format!("{k}={}", urlencoding::encode(v)))
        .collect::<Vec<_>>()
        .join("&");
    let sign = util::md5_hex(&format!("{query}{key}"));
    params.push(("sign".into(), sign));
    params.push(("sign_type".into(), "MD5".into()));
    Some(params)
}

/// V2 待签名串：非空参数（剔除 sign/sign_type）按 key ASCII 升序拼 `k=v&...` 原值。
fn signable_string(params: &[(String, String)]) -> String {
    let mut filtered: Vec<(String, String)> = params
        .iter()
        .filter(|(k, v)| k != "sign" && k != "sign_type" && !v.is_empty())
        .cloned()
        .collect();
    filtered.sort_by(|a, b| a.0.cmp(&b.0));
    filtered
        .iter()
        .map(|(k, v)| format!("{k}={v}"))
        .collect::<Vec<_>>()
        .join("&")
}

/// 把 JSON 对象转成 (key, 标量字符串) 列表供 V2 响应验签；非标量字段跳过。
fn signable_value(resp: &Value) -> String {
    let pairs: Vec<(String, String)> = resp
        .as_object()
        .map(|obj| {
            obj.iter()
                .filter_map(|(k, v)| {
                    let s = match v {
                        Value::String(s) => Some(s.clone()),
                        Value::Number(n) => Some(n.to_string()),
                        Value::Bool(b) => Some(b.to_string()),
                        _ => None,
                    };
                    s.map(|s| (k.clone(), s))
                })
                .collect()
        })
        .unwrap_or_default();
    signable_string(&pairs)
}

/// 支付方式为硬约束：跳转只取 payurl/urlscheme，二维码只取 qrcode，类型不符返回 None
///（由调用方转成"请切换支付方式"错误），不做跨类型兜底。code 存在且非 1 视为失败。
fn mapi_result(resp: &Value, qrcode_mode: bool) -> Option<Value> {
    if let Some(code) = resp.get("code") {
        if code.as_i64() != Some(1) && code.as_str() != Some("1") {
            return None;
        }
    }
    let fields: &[(&str, i64)] = if qrcode_mode {
        &[("qrcode", 0)]
    } else {
        &[("payurl", 1), ("urlscheme", 1)]
    };
    fields.iter().find_map(|(field, ty)| {
        resp.get(field)
            .and_then(|v| v.as_str())
            .filter(|v| !v.is_empty())
            .map(|data| json!({"type": ty, "data": data}))
    })
}

/// 模式不匹配时的错误提示，区分"网关只回二维码/未回二维码"。
fn mode_mismatch_message(resp: &Value, qrcode_mode: bool) -> &'static str {
    let has_qrcode = resp
        .get("qrcode")
        .and_then(|v| v.as_str())
        .is_some_and(|v| !v.is_empty());
    let has_link = ["payurl", "urlscheme"].iter().any(|f| {
        resp.get(*f)
            .and_then(|v| v.as_str())
            .is_some_and(|v| !v.is_empty())
    });
    match (qrcode_mode, has_qrcode, has_link) {
        (true, _, true) => "网关未返回二维码，请将支付方式切换为「跳转」",
        (false, true, _) => "该通道仅返回二维码，请将支付方式切换为「二维码」",
        _ => "网关未返回支付内容",
    }
}

/// V2 响应按 pay_type 映射前端 type；模式为硬约束，类型不符返回 None。
/// 无 pay_type/pay_info 时只按当前模式回落到 payurl / qrcode 字段，不跨类型兜底。
fn v2_result(resp: &Value, qrcode_mode: bool) -> Option<Value> {
    let pay_info = resp
        .get("pay_info")
        .and_then(|v| v.as_str())
        .filter(|v| !v.is_empty());
    let Some(info) = pay_info else {
        let field = if qrcode_mode {
            ("qrcode", 0)
        } else {
            ("payurl", 1)
        };
        return resp
            .get(field.0)
            .and_then(|v| v.as_str())
            .filter(|v| !v.is_empty())
            .map(|data| json!({"type": field.1, "data": data}));
    };
    match resp.get("pay_type").and_then(|v| v.as_str()) {
        Some("qrcode") if qrcode_mode => Some(json!({"type": 0, "data": info})),
        Some("jump") | Some("urlscheme") if !qrcode_mode => Some(json!({"type": 1, "data": info})),
        Some("html") if !qrcode_mode => Some(json!({"type": 2, "data": info})),
        _ => None,
    }
}

/// V2 类型不符时的错误提示。
fn v2_mismatch_message(resp: &Value, qrcode_mode: bool) -> String {
    let pay_type = resp
        .get("pay_type")
        .and_then(|v| v.as_str())
        .filter(|v| !v.is_empty())
        .unwrap_or("");
    if qrcode_mode {
        return if pay_type.is_empty() {
            "网关未返回二维码，请将支付方式切换为「跳转」".into()
        } else {
            format!("网关未返回二维码（返回类型 {pay_type}），请将支付方式切换为「跳转」")
        };
    }
    if pay_type == "qrcode" {
        return "该通道仅返回二维码，请将支付方式切换为「二维码」".into();
    }
    if pay_type.is_empty() {
        return "网关未返回支付内容".into();
    }
    format!("网关返回不支持的支付方式：{pay_type}")
}

/// V2 统一下单：POST /api/pay/create，RSA 签名；code=0 为成功（与 V1 的 1 相反）。
async fn pay_v2(
    config: &Value,
    trade_no: &str,
    amount_cents: i64,
    notify_url: &str,
    return_url: &str,
    client_ip: &str,
    base: &str,
) -> anyhow::Result<Value> {
    use super::payment_alipay::{sign, verify};

    let private_key = config
        .get("private_key")
        .and_then(|v| v.as_str())
        .filter(|v| !v.trim().is_empty())
        .ok_or_else(|| anyhow::anyhow!("EPay V2 商户私钥未配置"))?;
    let mut params = base_params(
        config,
        trade_no,
        amount_cents,
        notify_url,
        return_url,
        client_ip,
    )
    .ok_or_else(|| anyhow::anyhow!("EPay 配置不完整"))?;
    // 跳转模式用 method=jump 只回跳转 url；二维码模式用 web 由网关按设备返回，响应以 pay_type 为准
    let qrcode_mode = config.get("pay_mode").and_then(|v| v.as_str()) == Some("qrcode");
    params.push((
        "method".into(),
        if qrcode_mode { "web" } else { "jump" }.into(),
    ));
    params.push(("timestamp".into(), util::now().to_string()));

    let sign = sign(&signable_string(&params), private_key)
        .map_err(|_| anyhow::anyhow!("EPay V2 签名失败，请检查商户私钥配置"))?;
    params.push(("sign".into(), sign));
    params.push(("sign_type".into(), "RSA".into()));

    let resp: Value = reqwest::Client::new()
        .post(format!("{base}/api/pay/create"))
        .form(&params)
        .timeout(std::time::Duration::from_secs(20))
        .send()
        .await?
        .json()
        .await?;
    let code_ok = resp
        .get("code")
        .map(|c| c.as_i64() == Some(0) || c.as_str() == Some("0"))
        == Some(true);
    if !code_ok {
        anyhow::bail!(
            "{}",
            resp.get("msg")
                .and_then(|v| v.as_str())
                .filter(|v| !v.is_empty())
                .unwrap_or("创建支付订单失败")
        );
    }

    // 响应验签：已配置平台公钥且响应带 sign 时必须验签通过
    let public_key = config
        .get("platform_public_key")
        .and_then(|v| v.as_str())
        .filter(|v| !v.trim().is_empty());
    if let (Some(public_key), Some(resp_sign)) =
        (public_key, resp.get("sign").and_then(|v| v.as_str()))
    {
        if !verify(&signable_value(&resp), resp_sign, public_key) {
            anyhow::bail!("网关响应验签失败");
        }
    }

    if let Some(result) = v2_result(&resp, qrcode_mode) {
        return Ok(result);
    }
    anyhow::bail!(
        "{}",
        resp.get("msg")
            .and_then(|v| v.as_str())
            .filter(|v| !v.is_empty())
            .unwrap_or(&v2_mismatch_message(&resp, qrcode_mode))
    )
}

async fn pay(
    config: &Value,
    trade_no: &str,
    amount_cents: i64,
    notify_url: &str,
    return_url: &str,
    client_ip: &str,
) -> anyhow::Result<Value> {
    let url = config
        .get("url")
        .and_then(|v| v.as_str())
        .ok_or_else(|| anyhow::anyhow!("EPay 配置不完整"))?;
    let base = url.trim_end_matches('/');
    if is_v2(config) {
        return pay_v2(
            config,
            trade_no,
            amount_cents,
            notify_url,
            return_url,
            client_ip,
            base,
        )
        .await;
    }
    let params = signed_params(
        config,
        trade_no,
        amount_cents,
        notify_url,
        return_url,
        client_ip,
    )
    .ok_or_else(|| anyhow::anyhow!("EPay 配置不完整"))?;

    // 统一走 mapi.php 下单；旧 submit_method/未知 pay_mode 回落跳转模式
    let qrcode_mode = config.get("pay_mode").and_then(|v| v.as_str()) == Some("qrcode");
    let resp: Value = reqwest::Client::new()
        .post(format!("{base}/mapi.php"))
        .form(&params)
        .timeout(std::time::Duration::from_secs(20))
        .send()
        .await?
        .json()
        .await?;
    mapi_result(&resp, qrcode_mode).map_or_else(
        || {
            Err(anyhow::anyhow!(
                "{}",
                resp.get("msg")
                    .and_then(|v| v.as_str())
                    .filter(|v| !v.is_empty())
                    .unwrap_or_else(|| mode_mismatch_message(&resp, qrcode_mode))
            ))
        },
        Ok,
    )
}

fn notify(config: &Value, params: &HashMap<String, Value>) -> Option<Value> {
    let sign = params.get("sign")?.as_str()?.to_string();
    let verified = if is_v2(config) {
        // V2 回调以平台公钥 RSA 验签；公钥未配置一律 fail-closed
        use super::payment_alipay::verify;
        let public_key = config
            .get("platform_public_key")
            .and_then(|v| v.as_str())
            .filter(|v| !v.trim().is_empty())?;
        let pairs: Vec<(String, String)> = params
            .iter()
            .filter_map(|(k, v)| v.as_str().map(|s| (k.clone(), s.to_string())))
            .collect();
        verify(&signable_string(&pairs), &sign, public_key)
    } else {
        let key = config.get("key").and_then(|v| v.as_str())?;
        let mut filtered: Vec<(String, String)> = params
            .iter()
            .filter(|(k, _)| k.as_str() != "sign" && k.as_str() != "sign_type")
            .filter_map(|(k, v)| v.as_str().map(|s| (k.clone(), s.to_string())))
            .collect();
        filtered.sort_by(|a, b| a.0.cmp(&b.0));
        let query = filtered
            .iter()
            .map(|(k, v)| format!("{}={}", k, urlencoding::encode(v)))
            .collect::<Vec<_>>()
            .join("&");
        util::md5_hex(&format!("{query}{key}")) == sign
    };
    if !verified {
        return None;
    }
    if params.get("trade_status")?.as_str()? != "TRADE_SUCCESS" {
        return None;
    }
    // money 缺失/非数值/负数/非有限时与验签失败同一出口，防止上层因 paid_amount 缺失跳过金额比对
    let money: f64 = params.get("money")?.as_str()?.parse().ok()?;
    if !money.is_finite() || money < 0.0 {
        return None;
    }
    Some(json!({
        "trade_no": params.get("out_trade_no")?.as_str()?,
        "callback_no": params.get("trade_no").and_then(|v| v.as_str()).unwrap_or(""),
        "paid_amount": (money * 100.0).round() as i64,
    }))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn config() -> Value {
        json!({"url": "https://pay.example.com", "pid": "1001", "key": "secret"})
    }

    #[test]
    fn signed_params_signs_clientip_when_present() {
        let params = signed_params(
            &config(),
            "T1",
            1234,
            "https://panel/notify",
            "https://panel/return",
            "203.0.113.7",
        )
        .unwrap();
        assert!(params.contains(&("clientip".to_string(), "203.0.113.7".to_string())));
        assert!(params.contains(&("money".to_string(), "12.34".to_string())));
        assert!(params.contains(&("sign_type".to_string(), "MD5".to_string())));
        // 签名覆盖 clientip（按 ASCII 排序在首位）+ URL 编码拼接 + 密钥，与回调验签规则一致
        let expected = util::md5_hex(
            "clientip=203.0.113.7&money=12.34&name=T1&notify_url=https%3A%2F%2Fpanel%2Fnotify&out_trade_no=T1&pid=1001&return_url=https%3A%2F%2Fpanel%2Freturnsecret",
        );
        assert!(params.contains(&("sign".to_string(), expected)));

        // 无 IP 时不带 clientip，避免空值参与签名
        let params = signed_params(
            &config(),
            "T1",
            1234,
            "https://panel/notify",
            "https://panel/return",
            "",
        )
        .unwrap();
        assert!(!params.iter().any(|(k, _)| k == "clientip"));
    }

    #[test]
    fn return_url_toggle_controls_param_and_signature() {
        // 缺省启用：带 return_url 且参与签名（与既有签名期望一致）
        let params = signed_params(
            &config(),
            "T1",
            1234,
            "https://panel/notify",
            "https://panel/return",
            "",
        )
        .unwrap();
        assert!(params.contains(&("return_url".to_string(), "https://panel/return".to_string())));

        // "0"/false 禁用：不带参数，签名也不覆盖该字段
        for off in [json!("0"), json!(0), json!(false), json!("false")] {
            let mut cfg = config();
            cfg["return_url_enabled"] = off;
            assert!(!return_url_enabled(&cfg));
            let params = signed_params(
                &cfg,
                "T1",
                1234,
                "https://panel/notify",
                "https://panel/return",
                "",
            )
            .unwrap();
            assert!(!params.iter().any(|(k, _)| k == "return_url"));
            let expected = util::md5_hex(
                "money=12.34&name=T1&notify_url=https%3A%2F%2Fpanel%2Fnotify&out_trade_no=T1&pid=1001secret",
            );
            assert!(params.contains(&("sign".to_string(), expected)));
        }
        assert!(return_url_enabled(&json!({"return_url_enabled": "1"})));
        assert!(return_url_enabled(&json!({})));

        let fields = config_fields();
        assert_eq!(fields["return_url_enabled"]["type"], "select");
        assert_eq!(fields["return_url_enabled"]["value"], "1");
    }

    #[test]
    fn pay_mode_field_defaults_to_redirect() {
        // 未知/旧配置在 pay() 中回落跳转：仅 pay_mode == "qrcode"（精确值）走二维码优先
        for cfg in [
            config(),
            json!({"url": "https://x", "pid": "1", "key": "k", "pay_mode": "redirect"}),
            json!({"url": "https://x", "pid": "1", "key": "k", "pay_mode": "weird"}),
            json!({"url": "https://x", "pid": "1", "key": "k", "submit_method": "post"}),
        ] {
            assert_ne!(cfg.get("pay_mode").and_then(|v| v.as_str()), Some("qrcode"));
        }
        let fields = config_fields();
        assert_eq!(fields["pay_mode"]["type"], "select");
        assert_eq!(fields["pay_mode"]["value"], "redirect");
        assert_eq!(
            fields["pay_mode"]["options"]
                .as_array()
                .unwrap()
                .iter()
                .map(|o| o["value"].as_str().unwrap())
                .collect::<Vec<_>>(),
            vec!["redirect", "qrcode"]
        );
        assert!(fields.get("submit_method").is_none());
    }

    #[test]
    fn mapi_result_is_strict_per_mode() {
        // 跳转模式：只接受 payurl/urlscheme，payurl 优先
        let r = mapi_result(&json!({"code": 1, "qrcode": "qr1", "payurl": "pu1"}), false).unwrap();
        assert_eq!(
            (r["type"].as_i64(), r["data"].as_str()),
            (Some(1), Some("pu1"))
        );
        let r = mapi_result(&json!({"code": "1", "urlscheme": "us1"}), false).unwrap();
        assert_eq!(
            (r["type"].as_i64(), r["data"].as_str()),
            (Some(1), Some("us1"))
        );
        // 跳转模式绝不把二维码当跳转链接返回
        let only_qr = json!({"code": 1, "qrcode": "qr1"});
        assert_eq!(mapi_result(&only_qr, false), None);
        assert_eq!(
            mode_mismatch_message(&only_qr, false),
            "该通道仅返回二维码，请将支付方式切换为「二维码」"
        );

        // 二维码模式：只接受 qrcode
        let r = mapi_result(&json!({"code": 1, "qrcode": "qr1", "payurl": "pu1"}), true).unwrap();
        assert_eq!(
            (r["type"].as_i64(), r["data"].as_str()),
            (Some(0), Some("qr1"))
        );
        let only_url = json!({"code": 1, "payurl": "pu1"});
        assert_eq!(mapi_result(&only_url, true), None);
        assert_eq!(
            mode_mismatch_message(&only_url, true),
            "网关未返回二维码，请将支付方式切换为「跳转」"
        );

        // 失败码 / 无支付字段
        assert_eq!(
            mapi_result(
                &json!({"code": 0, "msg": "商户不存在", "qrcode": "qr1"}),
                true
            ),
            None
        );
        assert_eq!(mapi_result(&json!({"code": 1}), false), None);
        assert_eq!(
            mode_mismatch_message(&json!({"code": 1}), false),
            "网关未返回支付内容"
        );
    }

    #[test]
    fn signable_string_excludes_sign_and_empty_and_sorts() {
        let params = vec![
            ("b".to_string(), "2".to_string()),
            ("sign".to_string(), "x".to_string()),
            ("a".to_string(), "".to_string()),
            ("sign_type".to_string(), "RSA".to_string()),
            ("c".to_string(), "3".to_string()),
        ];
        assert_eq!(signable_string(&params), "b=2&c=3");
    }

    #[test]
    fn v2_result_maps_pay_types() {
        let cases = [
            (
                json!({"pay_type": "jump", "pay_info": "https://pay/1"}),
                1,
                "https://pay/1",
            ),
            (
                json!({"pay_type": "urlscheme", "pay_info": "weixin://dl/x"}),
                1,
                "weixin://dl/x",
            ),
            (
                json!({"pay_type": "qrcode", "pay_info": "weixin://wxpay/x"}),
                0,
                "weixin://wxpay/x",
            ),
            (
                json!({"pay_type": "html", "pay_info": "<form>x</form>"}),
                2,
                "<form>x</form>",
            ),
        ];
        for (resp, ty, info) in cases {
            // 按字段对应的模式取：qrcode 走二维码模式，其余走跳转模式
            let r = v2_result(&resp, ty == 0).unwrap();
            assert_eq!(
                (r["type"].as_i64(), r["data"].as_str()),
                (Some(ty), Some(info))
            );
        }
        // jsapi 等网页端不支持的类型返回 None（由 pay_v2 报不支持）
        assert!(v2_result(&json!({"pay_type": "jsapi", "pay_info": "{}"}), false).is_none());
        // 模式硬约束：跳转模式拿到 qrcode / 二维码模式拿到 jump 都返回 None
        let qr = json!({"pay_type": "qrcode", "pay_info": "weixin://wxpay/x"});
        assert!(v2_result(&qr, false).is_none());
        assert_eq!(
            v2_mismatch_message(&qr, false),
            "该通道仅返回二维码，请将支付方式切换为「二维码」"
        );
        let jump = json!({"pay_type": "jump", "pay_info": "https://pay/1"});
        assert!(v2_result(&jump, true).is_none());
        assert_eq!(
            v2_mismatch_message(&jump, true),
            "网关未返回二维码（返回类型 jump），请将支付方式切换为「跳转」"
        );
        // 无 pay_type 时只按模式回落对应字段
        let r = v2_result(&json!({"payurl": "https://pay/9"}), false).unwrap();
        assert_eq!(
            (r["type"].as_i64(), r["data"].as_str()),
            (Some(1), Some("https://pay/9"))
        );
        assert!(v2_result(&json!({"payurl": "https://pay/9"}), true).is_none());
        assert!(v2_result(&json!({"pay_type": "jump"}), false).is_none());
    }

    fn test_keypair() -> (String, String) {
        use rsa::pkcs1::EncodeRsaPrivateKey;
        use rsa::pkcs8::{EncodePublicKey, LineEnding};
        let mut rng = rand::thread_rng();
        let private = rsa::RsaPrivateKey::new(&mut rng, 2048).unwrap();
        let public = rsa::RsaPublicKey::from(&private);
        (
            private.to_pkcs1_pem(LineEnding::LF).unwrap().to_string(),
            public
                .to_public_key_pem(LineEnding::LF)
                .unwrap()
                .to_string(),
        )
    }

    #[test]
    fn notify_v2_verifies_rsa_with_platform_public_key() {
        use super::super::payment_alipay::sign;
        let (private_pem, public_pem) = test_keypair();
        let config = json!({"api_version": "v2", "platform_public_key": public_pem});

        let build = |sign_pem: &str| {
            let mut params: HashMap<String, Value> = HashMap::new();
            params.insert("pid".into(), json!("1001"));
            params.insert("trade_no".into(), json!("gw-v2"));
            params.insert("out_trade_no".into(), json!("T2"));
            params.insert("money".into(), json!("12.34"));
            params.insert("trade_status".into(), json!("TRADE_SUCCESS"));
            params.insert("timestamp".into(), json!("1721206072"));
            let pairs: Vec<(String, String)> = params
                .iter()
                .map(|(k, v)| (k.clone(), v.as_str().unwrap().to_string()))
                .collect();
            params.insert(
                "sign".into(),
                json!(sign(&signable_string(&pairs), sign_pem).unwrap()),
            );
            params.insert("sign_type".into(), json!("RSA"));
            params
        };

        let verified = notify(&config, &build(&private_pem)).unwrap();
        assert_eq!(verified["trade_no"], "T2");
        assert_eq!(verified["callback_no"], "gw-v2");
        assert_eq!(verified["paid_amount"], 1234);

        // 篡改金额后验签失败
        let mut tampered = build(&private_pem);
        tampered.insert("money".into(), json!("0.01"));
        assert!(notify(&config, &tampered).is_none());

        // 公钥缺失 fail-closed
        assert!(notify(&json!({"api_version": "v2"}), &build(&private_pem)).is_none());
    }

    #[test]
    fn config_fields_default_api_version_v1() {
        let fields = config_fields();
        assert_eq!(fields["api_version"]["type"], "select");
        assert_eq!(fields["api_version"]["value"], "v1");
        assert_eq!(
            fields["api_version"]["options"]
                .as_array()
                .unwrap()
                .iter()
                .map(|o| o["value"].as_str().unwrap())
                .collect::<Vec<_>>(),
            vec!["v1", "v2"]
        );
        assert!(fields.get("private_key").is_some());
        assert!(fields.get("platform_public_key").is_some());
        assert!(!is_v2(&json!({})));
        assert!(is_v2(&json!({"api_version": "v2"})));
    }

    #[test]
    fn notify_verifies_signature() {
        let config = config();
        let mut params: HashMap<String, Value> = HashMap::new();
        params.insert("pid".into(), json!("1001"));
        params.insert("out_trade_no".into(), json!("T1"));
        params.insert("trade_no".into(), json!("C1"));
        params.insert("trade_status".into(), json!("TRADE_SUCCESS"));
        params.insert("money".into(), json!("12.34"));
        let mut filtered: Vec<(String, String)> = params
            .iter()
            .filter_map(|(k, v)| v.as_str().map(|s| (k.clone(), s.to_string())))
            .collect();
        filtered.sort_by(|a, b| a.0.cmp(&b.0));
        let query = filtered
            .iter()
            .map(|(k, v)| format!("{}={}", k, urlencoding::encode(v)))
            .collect::<Vec<_>>()
            .join("&");
        params.insert(
            "sign".into(),
            json!(util::md5_hex(&format!("{query}secret"))),
        );
        let verified = notify(&config, &params).unwrap();
        assert_eq!(verified["trade_no"], "T1");
        assert_eq!(verified["callback_no"], "C1");
        assert_eq!(verified["paid_amount"], 1234);

        params.insert("sign".into(), json!("bad"));
        assert!(notify(&config, &params).is_none());
    }

    fn signed_v1_notify_params(money: Option<&str>) -> HashMap<String, Value> {
        let mut params: HashMap<String, Value> = HashMap::new();
        params.insert("pid".into(), json!("1001"));
        params.insert("out_trade_no".into(), json!("T1"));
        params.insert("trade_no".into(), json!("C1"));
        params.insert("trade_status".into(), json!("TRADE_SUCCESS"));
        if let Some(money) = money {
            params.insert("money".into(), json!(money));
        }
        let mut filtered: Vec<(String, String)> = params
            .iter()
            .filter_map(|(k, v)| v.as_str().map(|s| (k.clone(), s.to_string())))
            .collect();
        filtered.sort_by(|a, b| a.0.cmp(&b.0));
        let query = filtered
            .iter()
            .map(|(k, v)| format!("{}={}", k, urlencoding::encode(v)))
            .collect::<Vec<_>>()
            .join("&");
        params.insert(
            "sign".into(),
            json!(util::md5_hex(&format!("{query}secret"))),
        );
        params
    }

    #[test]
    fn notify_rejects_missing_or_non_numeric_money() {
        // 签名正确但 money 缺失/非数值时 fail-closed，不得返回 verified 结果
        assert!(notify(&config(), &signed_v1_notify_params(None)).is_none());
        for bad in ["abc", "", "-1.00", "NaN", "inf"] {
            assert!(
                notify(&config(), &signed_v1_notify_params(Some(bad))).is_none(),
                "money={bad:?} 应被拒"
            );
        }
        // 合法 money 仍按 (money*100).round() 换算
        let verified = notify(&config(), &signed_v1_notify_params(Some("12.34"))).unwrap();
        assert_eq!(verified["paid_amount"], 1234);
    }
}
