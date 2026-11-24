<?php

namespace Plugin\CoreProtocols;

use App\Models\Server;
use App\Services\ServerService;
use App\Support\SudokuKey;
use App\Utils\Helper;

/**
 * 各协议节点下发配置构建器（供 ProtocolDefinition.serverConfigBuilder 使用）。
 *
 * 签名统一为：fn(Server $node, array $baseConfig): array
 * $baseConfig 已含 protocol / listen_ip / server_port / network / networkSettings / maintenance_mode。
 */
class NodeConfigBuilders
{
    /**
     * 将通用多路复用对象归一为 mihomo 字符串开关（on/off）。
     * 保留旧字段单值（'off'/'auto'/'on'）透传。
     */
    private static function mapMultiplexString(mixed $multiplex): string
    {
        if (is_array($multiplex)) {
            return !empty($multiplex['enabled']) ? 'on' : 'off';
        }
        $value = (string) $multiplex;
        return $value === 'auto' ? 'auto' : ($value === 'on' ? 'on' : 'off');
    }

    public static function shadowsocks(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'cipher' => $protocolSettings['cipher'],
            'plugin' => $protocolSettings['plugin'],
            'plugin_opts' => $protocolSettings['plugin_opts'],
            'server_key' => match ($protocolSettings['cipher']) {
                '2022-blake3-aes-128-gcm' => Helper::getServerKey($node->created_at, 16),
                '2022-blake3-aes-256-gcm' => Helper::getServerKey($node->created_at, 32),
                default => null,
            },
            'multiplex' => data_get($protocolSettings, 'multiplex'),
        ];
    }

    public static function vmess(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'tls' => (int) $protocolSettings['tls'],
            'tls_settings' => $protocolSettings['tls_settings'],
            'multiplex' => data_get($protocolSettings, 'multiplex'),
        ];
    }

    public static function trojan(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'host' => $node->host,
            'server_name' => data_get($protocolSettings, 'tls_settings.server_name'),
            'multiplex' => data_get($protocolSettings, 'multiplex'),
            'tls' => (int) $protocolSettings['tls'],
            'tls_settings' => match ((int) $protocolSettings['tls']) {
                2 => Helper::normalizeRealitySettings($protocolSettings['reality_settings'] ?? null),
                default => $protocolSettings['tls_settings'],
            },
        ];
    }

    public static function vless(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'tls' => (int) $protocolSettings['tls'],
            'flow' => $protocolSettings['flow'],
            'decryption' => match (data_get($protocolSettings, 'encryption.enabled')) {
                true => data_get($protocolSettings, 'encryption.decryption'),
                default => null,
            },
            'tls_settings' => match ((int) $protocolSettings['tls']) {
                2 => Helper::normalizeRealitySettings($protocolSettings['reality_settings'] ?? null),
                default => $protocolSettings['tls_settings'],
            },
            'multiplex' => data_get($protocolSettings, 'multiplex'),
        ];
    }

    public static function hysteria(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;
        $serverPort = $node->server_port;
        // Hy2 multi-port listen for client UDP hopping (null when single port / invalid).
        $hysteriaListenPorts = ServerService::hysteriaListenPorts($node);

        return [
            ...$baseConfig,
            'server_port' => (int) $serverPort,
            // Client port range (e.g. 10000-20000) → node multi-port listen for Hy2 hopping.
            // Subscription already exposes the same range via $server->ports; hop_interval is client-only.
            ...($hysteriaListenPorts !== null ? ['listen_ports' => $hysteriaListenPorts] : []),
            'version' => (int) ($protocolSettings['version'] ?? 2),
            'host' => $node->host,
            'server_name' => data_get($protocolSettings, 'tls.server_name', $node->host ?? ''),
            'tls_settings' => $protocolSettings['tls'] ?? [],
            'up_mbps' => (int) ($protocolSettings['bandwidth']['up'] ?? 100),
            'down_mbps' => (int) ($protocolSettings['bandwidth']['down'] ?? 100),
            // Hysteria Realms URI (realm://token@host/name); empty = ordinary Hy2.
            'realm' => filled(data_get($protocolSettings, 'realm'))
                ? trim((string) data_get($protocolSettings, 'realm'))
                : null,
            'realm_insecure' => (bool) data_get($protocolSettings, 'realm_insecure', false),
            ...match ((int) ($protocolSettings['version'] ?? 2)) {
                1 => ['obfs' => $protocolSettings['obfs']['password'] ?? null],
                2 => [
                    'obfs' => $protocolSettings['obfs']['open'] ? $protocolSettings['obfs']['type'] : null,
                    'obfs-password' => $protocolSettings['obfs']['password'] ?? null,
                ],
                default => [],
            },
        ];
    }

    public static function tuic(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'version' => (int) ($protocolSettings['version'] ?? 2),
            'server_port' => (int) $node->server_port,
            'server_name' => data_get($protocolSettings, 'tls.server_name', $node->host ?? ''),
            'congestion_control' => $protocolSettings['congestion_control'] ?? 'bbr',
            'tls_settings' => $protocolSettings['tls'] ?? [],
            'auth_timeout' => '3s',
            'zero_rtt_handshake' => false,
            'heartbeat' => '3s',
        ];
    }

    public static function anytls(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'server_port' => (int) $node->server_port,
            // AnyTLS always requires TLS; expose tls=1 so node kernels enable stream TLS.
            'tls' => 1,
            'server_name' => data_get($protocolSettings, 'tls.server_name', $node->host ?? ''),
            'tls_settings' => $protocolSettings['tls'] ?? [],
            'padding_scheme' => $protocolSettings['padding_scheme'] ?? false,
        ];
    }

    public static function socks(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'server_port' => (int) $node->server_port,
            'tls' => (int) data_get($protocolSettings, 'tls', 0),
            'tls_settings' => data_get($protocolSettings, 'tls_settings'),
        ];
    }

    public static function naive(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'server_port' => (int) $node->server_port,
            'tls' => (int) $protocolSettings['tls'],
            'tls_settings' => $protocolSettings['tls_settings'],
        ];
    }

    public static function http(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'server_port' => (int) $node->server_port,
            'tls' => (int) $protocolSettings['tls'],
            'tls_settings' => $protocolSettings['tls_settings'],
        ];
    }

    public static function mieru(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'server_port' => (int) $node->server_port,
            'transport' => data_get($protocolSettings, 'transport', 'TCP'),
            'traffic_pattern' => data_get($protocolSettings, 'traffic_pattern'),
            'multiplex' => data_get($protocolSettings, 'multiplex'),
            'multiplexing' => data_get($protocolSettings, 'multiplexing'),
        ];
    }

    public static function shadowquic(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'server_port' => (int) $node->server_port,
            'jls_upstream' => data_get($protocolSettings, 'jls_upstream'),
            'server_name' => data_get($protocolSettings, 'server_name'),
            'congestion_control' => data_get($protocolSettings, 'congestion_control', 'bbr'),
            'zero_rtt' => (bool) data_get($protocolSettings, 'zero_rtt', true),
            'alpn' => data_get($protocolSettings, 'alpn', ['h3']),
            'multiplex' => data_get($protocolSettings, 'multiplex'),
        ];
    }

    public static function sudoku(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;
        // 未开启高级模式时不下发高级参数，由 Xray/内核侧默认值接管
        $advanced = (bool) data_get($protocolSettings, 'advanced', false);

        $sudokuConfig = [
            'aead_method' => data_get($protocolSettings, 'aead_method', 'chacha20-poly1305'),
            'disable_http_mask' => (bool) data_get($protocolSettings, 'httpmask.disable', false),
            'http_mask_mode' => data_get($protocolSettings, 'httpmask.mode', 'legacy'),
            'http_mask_tls' => data_get($protocolSettings, 'httpmask.tls'),
            'http_mask_host' => data_get($protocolSettings, 'httpmask.host'),
            'path_root' => SudokuKey::normalizeHttpMaskPathRoot(
                data_get($protocolSettings, 'httpmask.path_root')
            ),
            'fallback' => data_get($protocolSettings, 'fallback'),
            'multiplex' => self::mapMultiplexString(data_get($protocolSettings, 'multiplex', 'off')),
        ];

        if ($advanced) {
            $sudokuConfig += [
                'padding_min' => data_get($protocolSettings, 'padding_min', 5),
                'padding_max' => data_get($protocolSettings, 'padding_max', 15),
                'table_type' => data_get($protocolSettings, 'table_type', 'prefer_entropy'),
                'enable_pure_downlink' => (bool) data_get($protocolSettings, 'enable_pure_downlink', true),
                'custom_table' => data_get($protocolSettings, 'custom_table'),
                'custom_tables' => data_get($protocolSettings, 'custom_tables', []),
                'handshake_timeout' => data_get($protocolSettings, 'handshake_timeout', 5),
            ];
        }

        return [
            ...$baseConfig,
            'server_port' => (int) $node->server_port,
            'server_key' => data_get($protocolSettings, 'master_public_key'),
            'sudoku_config' => $sudokuConfig,
        ];
    }

    public static function snell(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'server_port' => (int) $node->server_port,
            'snell_version' => (int) data_get($protocolSettings, 'version', 5),
            'snell_psk' => (string) data_get($protocolSettings, 'psk', ''),
            'snell_obfs' => (string) data_get($protocolSettings, 'obfs', 'none'),
            'snell_v6_mode' => (string) data_get($protocolSettings, 'v6_mode', 'default'),
        ];
    }

    public static function trusttunnel(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'server_port' => (int) $node->server_port,
            // TrustTunnel 强制 TLS（Xray 侧经 cert_config 提供证书）。
            'tls' => 1,
            // 服务端 SNI/证书域名：优先 hostname，缺省用节点 host。
            'server_name' => data_get($protocolSettings, 'hostname', $node->host ?? ''),
            'hostname' => data_get($protocolSettings, 'hostname'),
            'upstream_protocol' => data_get($protocolSettings, 'upstream_protocol', 'http2'),
            'custom_sni' => data_get($protocolSettings, 'custom_sni'),
            'has_ipv6' => (bool) data_get($protocolSettings, 'has_ipv6', true),
            'anti_dpi' => (bool) data_get($protocolSettings, 'anti_dpi', false),
            'client_random_prefix' => data_get($protocolSettings, 'client_random_prefix'),
            'client_random_auth_key' => data_get($protocolSettings, 'client_random_auth_key'),
            'dns_upstreams' => data_get($protocolSettings, 'dns_upstreams'),
            'skip_verification' => (bool) data_get($protocolSettings, 'skip_verification', false),
        ];
    }

    public static function masque(Server $node, array $baseConfig): array
    {
        $protocolSettings = $node->protocol_settings;

        return [
            ...$baseConfig,
            'server_port' => (int) $node->server_port,
            // MASQUE 双模：QUIC 监听统一使用端点密钥自签证书（usque pin /
            // sing-box 跳过校验），不再经 cert_config 下发 TLS 证书。
            'tls' => 1,
            'server_name' => data_get($protocolSettings, 'server_name', $node->host ?? ''),
            'addresses' => data_get($protocolSettings, 'addresses', []),
            'advertise_routes' => data_get($protocolSettings, 'advertise_routes'),
            'path' => data_get($protocolSettings, 'path', '/.well-known/masque/ip/'),
            'mtu' => (int) data_get($protocolSettings, 'mtu', 1280),
            'versions' => data_get($protocolSettings, 'versions', [3]),
            'endpoint_private_key' => data_get($protocolSettings, 'endpoint_private_key'),
            'endpoint_public_key' => data_get($protocolSettings, 'endpoint_public_key'),
        ];
    }
}
