<?php

namespace Tests\Unit\Plugins;

/**
 * Epay V2 测试专用固定密钥对（仅供单测，勿用于生产）。
 * 本机默认 openssl.cnf 损坏导致 openssl_pkey_new 不可用，故嵌入静态密钥对。
 */
final class EpayTestKeys
{
    public const PRIVATE_KEY = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQDPWC30e04JiiAs
Iw+EgY1+TuxVJo/FysJChx2mRrAsLuBRfzlJxbXwg1H18kSziWYT6YWybrvSf230
M2hF3ZYKylADqqCNAup/nfcmEW1kJ0Uefn/KMd0DCX9kdbPp6ZOT5t1ej/hGZNio
Hwpvq3bYlaN4Qd2gzeBohZaZo06GklVB9jmr7rhKHm68GCet1Ydgduf64hoIZrAO
TL2C2aTxmhXpSvsQilEu0CsX/TzL6gmG+PjA0Ramj/kIx9AgITD9DB8XXzdulrjz
2Gf4ImmGsXL/7AQcSUurvdMM7r36q2b7HiROMAqVxHL7RiwO2U9Q6ld18TScLAGV
69pX53pbAgMBAAECggEAB8YnAvGhY84syQepGOJano++LXsipnULT4wNWolv9YtU
ZPnZX6C5r5wQDwg99y7oB65LxJYbFX6Q1GuENb2XI8ehTft8+L+3o+biUcHf6uj/
ntZGjrT/Gl8/lx6qpJ/AJSpH+bgTXca0l0K14dxfhym+u7WMf7wrjv+wCj0LQEeO
7yMrXk9ngVf70ETZF4H/gUDw1Osl3wPYbJS7U2vKjHcagITPv2Nl2VfW3UUmmP/A
CdD4QM8fu/we71HEN+Eo91ozj9I/zSA3IsC6MADa7ivOc+Wrc616y6sAKV471cxb
cK8Ehsd4O6prbVfPZ2DAuw+HGQuHO7JJSteamC9EkQKBgQD9ZgkcdxX7zOZxXHI8
TjUF3cjAUmd4UoDsfuR67mXrJTx6Lcum65QrUCn2+oI+wbKfluWEIjeL/uvMsxId
k5TcsV4MQIsPFAO+/R8qIk8j6hPOH1Uyj72eDYtb24EDKPvhG9PPsfoX0P5hiW9+
OZrvtaK/m6PHcZYErBny9aMuLwKBgQDReRuRp5OT3OmbP32avXIEkW2NWyKeUWki
p//LYL5zDT7rU41Nn1yz0M3wPRE9KNoVDW8hQQZAsahz/PShf/G3TM771UPMZ2hm
jBhzZJK/W6dJ+gnyX1Dz4oVp3F+kz+pR9rRuGAXgcGZ6/JDMVtTtpivSeCNOqKgN
9xqOxDa3lQKBgQC+gpAnDoFApnQ6lj5siH/kwTHFJi8UjzLOmzg8FDAb8grd8MBD
5qmnRsXGIeD6PbaFtXUpOnB4mFe/toHQKryoj9EddQkXdPy8AqIDk3fckIgDWBs9
wEPXKGe1z/nW3mFAhSNh63UTotUdj657P+P0hKKvW9xufj9DlACOYY8lkQKBgBp1
Z6wQNK3am49Gh8EB6OL205WlS0wgEF2WRtMTlzrFE4t59EE3vefgmgKcVA8bl+BM
4BqdMgL97b8o1mWH2apDg2l/2J56+U7qpzP8IiUVmJ3ZfWQl8f28QQnMEjCpKnnL
5aJ6WlOtHuSt/kQxO5gBA0wEbMFEwGVzLuGVmyu5AoGAf0rvqUopEDf8Do3uouj2
FjT3Jdlgd9JujYZGx7UC2phvtMVP/bynNt3QJp0S01PUUQod7ROfRRKcWHDiIVxj
dNNW2jYvG/8+KW+lw8/nt1mCb2OoBFTzBybjgdbeUdAWRh9I/zcyAZKnnFgmeIYM
ZLZEZhS8Q4F8Uf08hBBJfBk=
-----END PRIVATE KEY-----
PEM;

    public const PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAz1gt9HtOCYogLCMPhIGN
fk7sVSaPxcrCQocdpkawLC7gUX85ScW18INR9fJEs4lmE+mFsm670n9t9DNoRd2W
CspQA6qgjQLqf533JhFtZCdFHn5/yjHdAwl/ZHWz6emTk+bdXo/4RmTYqB8Kb6t2
2JWjeEHdoM3gaIWWmaNOhpJVQfY5q+64Sh5uvBgnrdWHYHbn+uIaCGawDky9gtmk
8ZoV6Ur7EIpRLtArF/08y+oJhvj4wNEWpo/5CMfQICEw/QwfF183bpa489hn+CJp
hrFy/+wEHElLq73TDO69+qtm+x4kTjAKlcRy+0YsDtlPUOpXdfE0nCwBlevaV+d6
WwIDAQAB
-----END PUBLIC KEY-----
PEM;

    /** V2 待签名串：非空参数剔除 sign/sign_type 后按 key 升序拼 `k=v&...`。 */
    public static function signable(array $params): string
    {
        unset($params['sign'], $params['sign_type']);
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        ksort($params);
        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        return implode('&', $pairs);
    }

    public static function sign(array $params): string
    {
        openssl_sign(self::signable($params), $signature, self::PRIVATE_KEY, OPENSSL_ALGO_SHA256);
        return base64_encode($signature);
    }
}
