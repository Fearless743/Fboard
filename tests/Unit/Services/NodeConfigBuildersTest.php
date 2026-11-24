<?php

namespace Tests\Unit\Services;

use App\Models\Server;
use App\Utils\Helper;
use Plugin\CoreProtocols\NodeConfigBuilders;
use PHPUnit\Framework\TestCase;

/**
 * 纯单元测试：不启动 Laravel 容器。
 * StubServer 覆盖 protocol_settings accessor，避免触发 ProtocolDefinitionRegistry。
 */
class NodeConfigBuildersTest extends TestCase
{
    private function baseConfig(string $protocol = 'vmess'): array
    {
        return [
            'protocol' => $protocol,
            'listen_ip' => '0.0.0.0',
            'server_port' => 443,
            'network' => null,
            'networkSettings' => null,
            'maintenance_mode' => false,
        ];
    }

    private function server(string $type, array $protocolSettings, array $attrs = []): StubServerForNodeConfig
    {
        $server = new StubServerForNodeConfig();
        $server->forcedSettings = $protocolSettings;
        // setRawAttributes 写内部 attributes，绕过 mutator / 协议注册表
        $server->setRawAttributes([
            'type' => $type,
            'host' => $attrs['host'] ?? 'example.com',
            'port' => $attrs['port'] ?? 443,
            'server_port' => $attrs['server_port'] ?? 443,
            // 避免 timestamp cast 把 int 变成 Carbon；builder 侧会 md5($node->created_at)
            'created_at' => (string) ($attrs['created_at'] ?? 1700000000),
        ], true);

        return $server;
    }

    public function test_vmess_builder(): void
    {
        $node = $this->server('vmess', [
            'tls' => 1,
            'tls_settings' => ['server_name' => 'sni.example.com'],
            'multiplex' => ['enabled' => true],
            'network' => 'ws',
        ]);

        $config = NodeConfigBuilders::vmess($node, $this->baseConfig('vmess'));

        $this->assertSame('vmess', $config['protocol']);
        $this->assertSame(1, $config['tls']);
        $this->assertSame(['server_name' => 'sni.example.com'], $config['tls_settings']);
        $this->assertSame(['enabled' => true], $config['multiplex']);
    }

    public function test_shadowsocks_2022_server_key(): void
    {
        $createdAt = 1700000000;
        $node = $this->server('shadowsocks', [
            'cipher' => '2022-blake3-aes-128-gcm',
            'plugin' => null,
            'plugin_opts' => null,
        ], ['created_at' => $createdAt]);

        $config = NodeConfigBuilders::shadowsocks($node, $this->baseConfig('shadowsocks'));

        $this->assertSame('2022-blake3-aes-128-gcm', $config['cipher']);
        $this->assertSame(Helper::getServerKey($createdAt, 16), $config['server_key']);
    }

    public function test_vless_reality_uses_normalized_settings(): void
    {
        $node = $this->server('vless', [
            'tls' => 2,
            'flow' => 'xtls-rprx-vision',
            'encryption' => ['enabled' => false],
            'tls_settings' => ['server_name' => 'ignored'],
            'reality_settings' => [
                'server_name' => 'reality.example.com',
                'public_key' => 'pk',
                'private_key' => 'sk',
                'short_id' => 'abcd',
            ],
            'multiplex' => null,
        ]);

        $config = NodeConfigBuilders::vless($node, $this->baseConfig('vless'));

        $this->assertSame(2, $config['tls']);
        $this->assertSame('xtls-rprx-vision', $config['flow']);
        $this->assertNull($config['decryption']);
        $this->assertIsArray($config['tls_settings']);
        $this->assertSame('reality.example.com', $config['tls_settings']['server_name'] ?? null);
    }

    public function test_trojan_standard_tls_uses_tls_settings(): void
    {
        $node = $this->server('trojan', [
            'tls' => 1,
            'network' => 'ws',
            'network_settings' => ['path' => '/ws', 'headers' => ['Host' => 'cdn.example.com']],
            'tls_settings' => [
                'server_name' => 'sni.example.com',
                'allow_insecure' => true,
                'alpn' => ['h2', 'http/1.1'],
            ],
            'multiplex' => ['enabled' => false],
        ]);

        $config = NodeConfigBuilders::trojan($node, $this->baseConfig('trojan'));

        $this->assertSame(1, $config['tls']);
        $this->assertSame('example.com', $config['host']);
        $this->assertSame('sni.example.com', $config['server_name']);
        $this->assertSame('sni.example.com', $config['tls_settings']['server_name'] ?? null);
        $this->assertTrue($config['tls_settings']['allow_insecure'] ?? null);
    }

    public function test_trojan_reality_uses_normalized_reality_settings(): void
    {
        $node = $this->server('trojan', [
            'tls' => 2,
            'network' => 'tcp',
            'tls_settings' => ['server_name' => 'ignored.example.com'],
            'reality_settings' => [
                'server_name' => 'reality.example.com',
                'public_key' => 'pk',
                'private_key' => 'sk',
                'short_id' => 'abcd',
            ],
            'multiplex' => null,
        ]);

        $config = NodeConfigBuilders::trojan($node, $this->baseConfig('trojan'));

        $this->assertSame(2, $config['tls']);
        $this->assertSame('reality.example.com', $config['tls_settings']['server_name'] ?? null);
        $this->assertSame('pk', $config['tls_settings']['public_key'] ?? null);
        $this->assertSame('abcd', $config['tls_settings']['short_id'] ?? null);
    }

    public function test_hysteria_listen_ports_for_range(): void
    {
        $node = $this->server('hysteria', [
            'version' => 2,
            'tls' => ['server_name' => 'hy.example.com', 'allow_insecure' => false],
            'bandwidth' => ['up' => 100, 'down' => 100],
            'obfs' => ['open' => true, 'type' => 'salamander', 'password' => 'obfs-pass'],
            'realm' => null,
        ], ['port' => '10000-10100', 'server_port' => 10000]);

        $config = NodeConfigBuilders::hysteria($node, $this->baseConfig('hysteria'));

        $this->assertSame('10000-10100', $config['listen_ports']);
        $this->assertSame(2, $config['version']);
        $this->assertSame('salamander', $config['obfs']);
        $this->assertSame('obfs-pass', $config['obfs-password']);
        $this->assertNull($config['realm']);
    }

    public function test_anytls_always_exposes_tls_one(): void
    {
        $node = $this->server('anytls', [
            'tls' => ['server_name' => 'any.example.com'],
            'padding_scheme' => "stop=8\n0=30-30",
        ]);

        $config = NodeConfigBuilders::anytls($node, $this->baseConfig('anytls'));

        $this->assertSame(1, $config['tls']);
        $this->assertSame('any.example.com', $config['server_name']);
        $this->assertSame("stop=8\n0=30-30", $config['padding_scheme']);
    }

    public function test_sudoku_maps_httpmask_and_master_key(): void
    {
        $node = $this->server('sudoku', [
            'master_public_key' => 'pub-key',
            'aead_method' => 'aes-128-gcm',
            'padding_min' => 3,
            'padding_max' => 12,
            'httpmask' => [
                'disable' => false,
                'mode' => 'stream',
                'path_root' => '/aabbcc/',
            ],
            'multiplex' => 'auto',
        ]);

        $config = NodeConfigBuilders::sudoku($node, $this->baseConfig('sudoku'));

        $this->assertSame('pub-key', $config['server_key']);
        $this->assertSame('aes-128-gcm', $config['sudoku_config']['aead_method']);
        $this->assertSame('stream', $config['sudoku_config']['http_mask_mode']);
        $this->assertSame('aabbcc', $config['sudoku_config']['path_root']);
        $this->assertSame('auto', $config['sudoku_config']['multiplex']);
    }

    public function test_sudoku_advanced_disabled_omits_advanced_fields(): void
    {
        $node = $this->server('sudoku', [
            'master_public_key' => 'pub-key',
            'aead_method' => 'aes-128-gcm',
            // 模板残留默认值，未开高级模式也不应下发
            'padding_min' => 5,
            'padding_max' => 15,
            'table_type' => 'prefer_entropy',
            'enable_pure_downlink' => true,
            'custom_table' => 'xpxvvpvv',
            'custom_tables' => ['xpxvvpvv'],
            'handshake_timeout' => 5,
            'httpmask' => ['mode' => 'stream'],
            'multiplex' => 'auto',
        ]);

        $config = NodeConfigBuilders::sudoku($node, $this->baseConfig('sudoku'));

        foreach (['padding_min', 'padding_max', 'table_type', 'enable_pure_downlink', 'custom_table', 'custom_tables', 'handshake_timeout'] as $key) {
            $this->assertArrayNotHasKey($key, $config['sudoku_config']);
        }
        $this->assertSame('aes-128-gcm', $config['sudoku_config']['aead_method']);
        $this->assertSame('auto', $config['sudoku_config']['multiplex']);
    }

    public function test_sudoku_advanced_enabled_includes_advanced_fields(): void
    {
        $node = $this->server('sudoku', [
            'advanced' => true,
            'master_public_key' => 'pub-key',
            'padding_min' => 3,
            'padding_max' => 12,
            'table_type' => 'prefer_ascii',
            'enable_pure_downlink' => false,
            'custom_table' => 'xpxvvpvv',
            'custom_tables' => ['xpxvvpvv'],
            'handshake_timeout' => 7,
        ]);

        $config = NodeConfigBuilders::sudoku($node, $this->baseConfig('sudoku'));

        $this->assertSame(3, $config['sudoku_config']['padding_min']);
        $this->assertSame(12, $config['sudoku_config']['padding_max']);
        $this->assertSame('prefer_ascii', $config['sudoku_config']['table_type']);
        $this->assertFalse($config['sudoku_config']['enable_pure_downlink']);
        $this->assertSame('xpxvvpvv', $config['sudoku_config']['custom_table']);
        $this->assertSame(['xpxvvpvv'], $config['sudoku_config']['custom_tables']);
        $this->assertSame(7, $config['sudoku_config']['handshake_timeout']);
    }

    public function test_snell_builder(): void
    {
        $node = $this->server('snell', [
            'version' => 6,
            'psk' => 'snell-server-pre-shared-key',
            'v6_mode' => 'unshaped',
        ]);

        $config = NodeConfigBuilders::snell($node, $this->baseConfig('snell'));

        $this->assertSame('snell', $config['protocol']);
        $this->assertSame(443, $config['server_port']);
        $this->assertSame(6, $config['snell_version']);
        $this->assertSame('snell-server-pre-shared-key', $config['snell_psk']);
        $this->assertSame('none', $config['snell_obfs']);
        $this->assertSame('unshaped', $config['snell_v6_mode']);
    }

    public function test_shadowquic_defaults(): void
    {
        $node = $this->server('shadowquic', [
            'jls_upstream' => 'www.cloudflare.com:443',
        ]);

        $config = NodeConfigBuilders::shadowquic($node, $this->baseConfig('shadowquic'));

        $this->assertSame('www.cloudflare.com:443', $config['jls_upstream']);
        $this->assertSame('bbr', $config['congestion_control']);
        $this->assertTrue($config['zero_rtt']);
        $this->assertSame(['h3'], $config['alpn']);
    }
}

/**
 * 轻量 Stub：无参构造，覆盖 protocol_settings 读取。
 */
class StubServerForNodeConfig extends Server
{
    public array $forcedSettings = [];

    public function getProtocolSettingsAttribute($value = null)
    {
        return $this->forcedSettings;
    }
}
