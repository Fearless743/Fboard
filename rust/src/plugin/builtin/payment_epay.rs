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
            "description": "请填写通信密钥",
            "required": true,
            "value": ""
        },
        "type": {
            "type": "string",
            "label": "支付类型",
            "placeholder": "alipay",
            "description": "mapi.php 下单必填，如 alipay / wxpay / qqpay；留空可能被网关拒绝",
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

fn signed_params(
    config: &Value,
    trade_no: &str,
    amount_cents: i64,
    notify_url: &str,
    return_url: &str,
    client_ip: &str,
) -> Option<Vec<(String, String)>> {
    let pid = config.get("pid").and_then(|v| v.as_str())?;
    let key = config.get("key").and_then(|v| v.as_str())?;
    let mut params: Vec<(String, String)> = vec![
        ("money".into(), format!("{:.2}", amount_cents as f64 / 100.0)),
        ("name".into(), trade_no.into()),
        ("notify_url".into(), notify_url.into()),
        ("return_url".into(), return_url.into()),
        ("out_trade_no".into(), trade_no.into()),
        ("pid".into(), pid.into()),
    ];
    if let Some(ty) = config
        .get("type")
        .and_then(|v| v.as_str())
        .filter(|v| !v.is_empty())
    {
        params.push(("type".into(), ty.into()));
    }
    // mapi.php 文档要求 clientip 必填（下单用户 IP），有值才带入并参与签名
    if !client_ip.is_empty() {
        params.push(("clientip".into(), client_ip.into()));
    }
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

/// mapi.php 文档约定 payurl/qrcode/urlscheme 只返回其一：跳转模式优先 payurl，
/// 二维码模式优先 qrcode，缺失时按其余字段兜底并匹配返回 type；code 存在且非 1 视为失败。
fn mapi_result(resp: &Value, qrcode_mode: bool) -> Option<Value> {
    if let Some(code) = resp.get("code") {
        if code.as_i64() != Some(1) && code.as_str() != Some("1") {
            return None;
        }
    }
    let fields: [(&str, i64); 3] = if qrcode_mode {
        [("qrcode", 0), ("payurl", 1), ("urlscheme", 1)]
    } else {
        [("payurl", 1), ("urlscheme", 1), ("qrcode", 0)]
    };
    fields.iter().find_map(|(field, ty)| {
        resp.get(field)
            .and_then(|v| v.as_str())
            .filter(|v| !v.is_empty())
            .map(|data| json!({"type": ty, "data": data}))
    })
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
    let params = signed_params(config, trade_no, amount_cents, notify_url, return_url, client_ip)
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
    mapi_result(&resp, qrcode_mode).ok_or_else(|| {
        anyhow::anyhow!(
            "{}",
            resp.get("msg")
                .and_then(|v| v.as_str())
                .filter(|v| !v.is_empty())
                .unwrap_or("创建支付订单失败")
        )
    })
}

fn notify(config: &Value, params: &HashMap<String, Value>) -> Option<Value> {
    let key = config.get("key").and_then(|v| v.as_str())?;
    let sign = params.get("sign")?.as_str()?.to_string();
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
    let expected = util::md5_hex(&format!("{query}{key}"));
    if expected != sign {
        return None;
    }
    if params.get("trade_status")?.as_str()? != "TRADE_SUCCESS" {
        return None;
    }
    Some(json!({
        "trade_no": params.get("out_trade_no")?.as_str()?,
        "callback_no": params.get("trade_no").and_then(|v| v.as_str()).unwrap_or(""),
        "paid_amount": params.get("money").and_then(|v| v.as_str()).and_then(|v| v.parse::<f64>().ok()).map(|v| (v * 100.0).round() as i64),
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
        let params = signed_params(&config(), "T1", 1234, "https://panel/notify", "https://panel/return", "203.0.113.7").unwrap();
        assert!(params.contains(&("clientip".to_string(), "203.0.113.7".to_string())));
        assert!(params.contains(&("money".to_string(), "12.34".to_string())));
        assert!(params.contains(&("sign_type".to_string(), "MD5".to_string())));
        // 签名覆盖 clientip（按 ASCII 排序在首位）+ URL 编码拼接 + 密钥，与回调验签规则一致
        let expected = util::md5_hex(
            "clientip=203.0.113.7&money=12.34&name=T1&notify_url=https%3A%2F%2Fpanel%2Fnotify&out_trade_no=T1&pid=1001&return_url=https%3A%2F%2Fpanel%2Freturnsecret",
        );
        assert!(params.contains(&("sign".to_string(), expected)));

        // 无 IP 时不带 clientip，避免空值参与签名
        let params = signed_params(&config(), "T1", 1234, "https://panel/notify", "https://panel/return", "").unwrap();
        assert!(!params.iter().any(|(k, _)| k == "clientip"));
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
    fn mapi_result_selects_field_by_mode_with_fallback() {
        // 跳转模式：payurl > urlscheme > qrcode
        let r = mapi_result(&json!({"code": 1, "qrcode": "qr1", "payurl": "pu1"}), false).unwrap();
        assert_eq!((r["type"].as_i64(), r["data"].as_str()), (Some(1), Some("pu1")));
        let r = mapi_result(&json!({"code": "1", "urlscheme": "us1", "qrcode": "qr1"}), false).unwrap();
        assert_eq!((r["type"].as_i64(), r["data"].as_str()), (Some(1), Some("us1")));
        let r = mapi_result(&json!({"code": 1, "qrcode": "qr1"}), false).unwrap();
        assert_eq!((r["type"].as_i64(), r["data"].as_str()), (Some(0), Some("qr1")));

        // 二维码模式：qrcode > payurl > urlscheme
        let r = mapi_result(&json!({"code": 1, "qrcode": "qr1", "payurl": "pu1"}), true).unwrap();
        assert_eq!((r["type"].as_i64(), r["data"].as_str()), (Some(0), Some("qr1")));
        let r = mapi_result(&json!({"code": 1, "payurl": "pu1"}), true).unwrap();
        assert_eq!((r["type"].as_i64(), r["data"].as_str()), (Some(1), Some("pu1")));

        // 失败码 / 无支付字段
        assert_eq!(mapi_result(&json!({"code": 0, "msg": "商户不存在", "qrcode": "qr1"}), true), None);
        assert_eq!(mapi_result(&json!({"code": 1}), false), None);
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
        params.insert("sign".into(), json!(util::md5_hex(&format!("{query}secret"))));
        let verified = notify(&config, &params).unwrap();
        assert_eq!(verified["trade_no"], "T1");
        assert_eq!(verified["callback_no"], "C1");
        assert_eq!(verified["paid_amount"], 1234);

        params.insert("sign".into(), json!("bad"));
        assert!(notify(&config, &params).is_none());
    }
}
