<?php

namespace Tests\Unit\Models;

use App\Models\Server;
use App\Services\ProtocolDefinitionRegistry;
use Plugin\CoreProtocols\Plugin;
use Tests\TestCase;

/**
 * 历史节点可能保存协议别名作为 type（如 v2ray / hysteria2），
 * protocol_settings 访问器/修改器必须按规范协议类型匹配配置定义，
 * 否则会把已保存的配置整段丢弃。
 */
class ServerAliasTypeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(ProtocolDefinitionRegistry::class)->reset();
        (new Plugin('CoreProtocols'))->boot();
    }

    public function test_accessor_uses_canonical_definition_for_alias_type(): void
    {
        $server = new Server();
        $server->setRawAttributes([
            'type' => 'hysteria2',
            'protocol_settings' => json_encode([
                'version' => 1,
                'bandwidth' => ['up' => 10, 'down' => 20],
                'obfs' => ['open' => true, 'type' => 'salamander'],
            ]),
        ], true);

        $settings = $server->protocol_settings;

        $this->assertSame(1, $settings['version'] ?? null);
        $this->assertSame(10, $settings['bandwidth']['up'] ?? null);
        $this->assertSame(20, $settings['bandwidth']['down'] ?? null);
        $this->assertTrue($settings['obfs']['open'] ?? null);
    }

    public function test_mutator_keeps_settings_for_alias_type(): void
    {
        $server = new Server();
        $server->type = 'v2ray';
        $server->protocol_settings = [
            'tls' => 1,
            'network' => 'ws',
        ];

        $stored = json_decode($server->getAttributes()['protocol_settings'], true);

        $this->assertSame(1, $stored['tls'] ?? null);
        $this->assertSame('ws', $stored['network'] ?? null);
    }
}
