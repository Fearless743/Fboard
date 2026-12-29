<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Models\User;
use App\Services\ProtocolDefinitionRegistry;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Plugin\CoreProtocols\PasswordGenerators;
use Plugin\CoreProtocols\Plugin;
use Plugin\CoreProtocols\ProtocolTypes;
use Plugin\General\General;
use Tests\TestCase;

class TsubasaSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(ProtocolDefinitionRegistry::class)->reset();
        (new Plugin('CoreProtocols'))->boot();
    }

    private function server(): array
    {
        return [
            'name' => 'tsubasa-hk',
            'host' => '203.0.113.10',
            'port' => 15300,
            'password' => 'tb_credential',
            'protocol_settings' => [
                'mode' => 'server',
                'upstream' => '127.0.0.1:51820',
                'transport' => 'udp',
                'obfs' => true,
                'obfs_prefix' => 'tls',
                'look' => 'none',
                'look_site' => '',
            ],
        ];
    }

    public function test_general_tsubasa_uri_defaults(): void
    {
        $uri = General::buildTsubasa('tb_credential', $this->server());

        $this->assertSame(
            "tsubasa://tb_credential@203.0.113.10:15300?obfs=tls#tsubasa-hk\r\n",
            $uri
        );
    }

    public function test_general_tsubasa_uri_auto_obfs_and_look_quic(): void
    {
        $server = $this->server();
        $server['protocol_settings']['transport'] = 'auto';
        $server['protocol_settings']['obfs'] = false;
        $server['protocol_settings']['obfs_prefix'] = 'none';
        $uri = General::buildTsubasa('tb_credential', $server);
        $this->assertStringContainsString('transport=faketcp-auto', $uri);
        $this->assertStringNotContainsString('obfs=', $uri);

        $server['host'] = '2001:db8::1';
        $server['port'] = 443;
        $server['protocol_settings']['look'] = 'quic';
        $server['protocol_settings']['look_site'] = 'www.example.org:443';
        $server['protocol_settings']['transport'] = 'udp';
        $uri = General::buildTsubasa('tb_credential', $server);
        $this->assertStringStartsWith('tsubasa://tb_credential@[2001:db8::1]:443?', $uri);
        $this->assertStringContainsString('look=quic', $uri);
        $this->assertStringContainsString('sni=www.example.org', $uri);
        $this->assertStringNotContainsString('obfs=', $uri);
    }

    public function test_protocol_definition_builds_node_config_and_stable_password(): void
    {
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));

        $registry = app(ProtocolDefinitionRegistry::class);
        $definition = $registry->get(ProtocolTypes::TSUBASA);
        $this->assertNotNull($definition);
        $this->assertSame('Tsubasa', $definition->name);
        $this->assertTrue($definition->transformNodeUserUuid);
        $this->assertArrayHasKey('mode', $definition->configFields);
        $this->assertSame(ProtocolTypes::TSUBASA, $registry->normalizeType('tsubasa_tun'));

        $server = Server::create([
            'name' => 'tsubasa-node',
            'type' => ProtocolTypes::TSUBASA,
            'host' => '203.0.113.10',
            'port' => 15300,
            'server_port' => 15300,
            'rate' => '1',
            'group_ids' => [1],
            'show' => true,
            'enabled' => true,
            'protocol_settings' => [
                'mode' => 'tun',
                'transport' => 'faketcp',
                'look' => 'quic',
                'look_site' => 'www.example.org:443',
                'tun_addr' => '10.9.0.1/24',
                'gateway' => true,
            ],
        ]);

        $config = ServerService::buildNodeConfig($server);
        $this->assertSame('tsubasa', $config['protocol']);
        $this->assertSame('tun', $config['tsubasa_mode']);
        $this->assertSame('faketcp', $config['tsubasa_transport']);
        $this->assertSame('quic', $config['tsubasa_look']);
        $this->assertSame('www.example.org:443', $config['tsubasa_look_site']);
        $this->assertSame('10.9.0.1/24', $config['tsubasa_tun_addr']);
        $this->assertTrue($config['tsubasa_fec']);
        $this->assertTrue($config['tsubasa_gateway']);

        $user = new User();
        $user->forceFill(['uuid' => '11111111-2222-4333-8444-555555555555']);
        $first = PasswordGenerators::tsubasa($server, $user);
        $second = PasswordGenerators::tsubasa($server, $user);
        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression('/^tb_[A-Za-z0-9_-]{40,}$/', $first);
    }
}
