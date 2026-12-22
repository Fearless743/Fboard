<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Services\ProtocolDefinitionRegistry;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Plugin\AnytlsWs\AnytlsWsClient;
use Plugin\AnytlsWs\Plugin;
use Tests\TestCase;

class AnytlsWsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(ProtocolDefinitionRegistry::class)->reset();
        (new Plugin('anytls_ws'))->boot();
    }

    public function test_build_uri_for_ws_transport(): void
    {
        $uri = AnytlsWsClient::buildUri('p@ss w', [
            'name' => 'demo node',
            'host' => 'example.com',
            'port' => 443,
            'protocol_settings' => [
                'transport' => 'ws',
                'path' => '/anytls-ws',
                'host' => 'cdn.example.com',
                'tls' => [
                    'server_name' => 'real.example.com',
                    'allow_insecure' => false,
                ],
            ],
        ]);

        $this->assertSame(
            "anytls://p%40ss%20w@example.com:443/?sni=real.example.com&insecure=0&type=ws&ws-path=%2Fanytls-ws&ws-host=cdn.example.com#demo%20node\r\n",
            $uri
        );
    }

    public function test_build_uri_for_xhttp_transport_and_ipv6(): void
    {
        $uri = AnytlsWsClient::buildUri('secret', [
            'name' => 'v6',
            'host' => '2001:db8::1',
            'port' => 8443,
            'protocol_settings' => [
                'transport' => 'xhttp',
                'path' => '/xhttp',
                'tls' => [
                    'allow_insecure' => true,
                ],
            ],
        ]);

        $this->assertSame(
            "anytls://secret@[2001:db8::1]:8443/?insecure=1&type=xhttp&xhttp-path=%2Fxhttp#v6\r\n",
            $uri
        );
    }

    public function test_protocol_definition_builds_node_config(): void
    {
        $this->assertSame('anytls_ws', Server::normalizeType('anytls-ws'));
        $this->assertTrue(Server::isValidType(Plugin::TYPE));

        $server = Server::create([
            'name' => 'ws-node',
            'type' => Plugin::TYPE,
            'host' => 'edge.example.com',
            'port' => 443,
            'server_port' => 8443,
            'rate' => '1',
            'group_ids' => [1],
            'show' => true,
            'enabled' => true,
            'protocol_settings' => [
                'transport' => 'ws',
                'path' => 'anytls-ws',
                'host' => 'cdn.example.com',
                'server_tls' => true,
                'padding_scheme' => "stop=8\n0=30-30",
                'tls' => [
                    'server_name' => 'edge.example.com',
                    'allow_insecure' => true,
                ],
            ],
        ]);

        $settings = $server->protocol_settings;
        $this->assertSame('ws', $settings['transport']);
        $this->assertTrue($settings['server_tls']);
        // accessor 保留原始输入，节点配置构建时再补前导斜杠
        $this->assertSame('anytls-ws', $settings['path']);

        $config = ServerService::buildNodeConfig($server);
        $this->assertSame(Plugin::TYPE, $config['protocol']);
        $this->assertSame(8443, $config['server_port']);
        $this->assertSame('ws', $config['network']);
        $this->assertSame(['path' => '/anytls-ws', 'host' => 'cdn.example.com'], $config['networkSettings']);
        $this->assertSame(1, $config['tls']);
        $this->assertSame('edge.example.com', $config['server_name']);
        $this->assertSame("stop=8\n0=30-30", $config['padding_scheme']);
        $this->assertSame('edge.example.com', $config['tls_settings']['server_name']);
    }

    public function test_defaults_are_applied_when_protocol_settings_empty(): void
    {
        $server = Server::create([
            'name' => 'default-node',
            'type' => Plugin::TYPE,
            'host' => 'example.com',
            'port' => 443,
            'server_port' => 8443,
            'rate' => '1',
            'group_ids' => [1],
            'show' => true,
            'enabled' => true,
            'protocol_settings' => [],
        ]);

        $config = ServerService::buildNodeConfig($server);
        $this->assertSame('ws', $config['network']);
        $this->assertSame(['path' => '/anytls-ws', 'host' => null], $config['networkSettings']);
        $this->assertSame(1, $config['tls']);
        $this->assertSame(Plugin::DEFAULT_PADDING_SCHEME, $config['padding_scheme']);
    }
}
