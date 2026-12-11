<?php

namespace Tests\Unit\Services;

use App\Models\Server;
use App\Services\ProtocolDefinitionRegistry;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Plugin\CoreProtocols\Plugin;
use Plugin\CoreProtocols\ProtocolTypes;
use Tests\TestCase;

/**
 * accept_proxy_protocol is the panel-side toggle that makes the node
 * inbound accept a PROXY Protocol header (real client IP sent by an
 * upstream forwarder such as nekopass). It must survive protocol_settings
 * casting and reach the node config as accept_proxy_protocol.
 */
class AcceptProxyProtocolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Unit tests do not load v2_plugins; register core protocol definitions manually.
        app(ProtocolDefinitionRegistry::class)->reset();
        (new Plugin('CoreProtocols'))->boot();
    }

    public function test_vless_definition_exposes_boolean_field(): void
    {
        $configs = Server::getProtocolConfigurations();

        foreach ([ProtocolTypes::VMESS, ProtocolTypes::VLESS, ProtocolTypes::TROJAN, ProtocolTypes::ANYTLS, ProtocolTypes::NAIVE, ProtocolTypes::HTTP, ProtocolTypes::TRUSTTUNNEL] as $type) {
            $this->assertArrayHasKey('accept_proxy_protocol', $configs[$type], $type);
            $this->assertSame('boolean', $configs[$type]['accept_proxy_protocol']['type'] ?? null, $type);
        }
    }

    public function test_enabled_setting_survives_casting_and_reaches_node_config(): void
    {
        $server = $this->makeNode(acceptProxyProtocol: true);

        $this->assertTrue($server->protocol_settings['accept_proxy_protocol']);
        $config = ServerService::buildNodeConfig($server);
        $this->assertTrue($config['accept_proxy_protocol']);
    }

    public function test_disabled_by_default(): void
    {
        $server = $this->makeNode(acceptProxyProtocol: null);

        $this->assertFalse((bool) ($server->protocol_settings['accept_proxy_protocol'] ?? false));
        $config = ServerService::buildNodeConfig($server);
        $this->assertFalse($config['accept_proxy_protocol']);
    }

    private function makeNode(?bool $acceptProxyProtocol): Server
    {
        $settings = [
            'tls' => 1,
            'network' => 'tcp',
            'tls_settings' => [],
        ];
        if ($acceptProxyProtocol !== null) {
            $settings['accept_proxy_protocol'] = $acceptProxyProtocol;
        }

        return Server::create([
            'name' => 'pp-node',
            'type' => ProtocolTypes::VLESS,
            'host' => '127.0.0.1',
            'port' => 35091,
            'server_port' => 35091,
            'rate' => '1',
            'group_ids' => [1],
            'show' => true,
            'enabled' => true,
            'protocol_settings' => $settings,
        ]);
    }
}
