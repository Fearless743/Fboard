<?php

namespace Tests\Unit\Protocols;

use PHPUnit\Framework\TestCase;
use Plugin\ClashMeta\ClashMeta;
use Plugin\General\General;

class SnellSubscriptionTest extends TestCase
{
    private function server(): array
    {
        return [
            'name' => 'snell-node',
            'host' => 'example.com',
            'port' => 930,
            'password' => 'derived-user-key',
            'protocol_settings' => [
                'version' => 5,
                'psk' => 'snell-server-psk-12345',
                'obfs' => 'http',
                'v6_mode' => 'default',
                'reuse' => false,
            ],
        ];
    }

    public function test_general_snell_uri(): void
    {
        $uri = General::buildSnell('derived-user-key', $this->server());

        $this->assertStringStartsWith('snell://', $uri);
        $this->assertStringContainsString('snell-server-psk-12345:derived-user-key@example.com:930', $uri);
        $this->assertStringContainsString('version=5', $uri);
        $this->assertStringContainsString('obfs=http', $uri);
    }

    public function test_clashmeta_snell_proxy(): void
    {
        $proxy = ClashMeta::buildSnell('derived-user-key', $this->server());

        $this->assertSame('snell', $proxy['type']);
        $this->assertSame('snell-server-psk-12345', $proxy['psk']);
        $this->assertSame('derived-user-key', $proxy['client-id']);
        $this->assertSame(5, $proxy['version']);
        $this->assertSame('http', $proxy['obfs']);
        $this->assertTrue($proxy['udp']);
    }

    public function test_clashmeta_snell_v6(): void
    {
        $server = $this->server();
        $server['protocol_settings']['version'] = 6;
        $server['protocol_settings']['v6_mode'] = 'unshaped';

        $proxy = ClashMeta::buildSnell('derived-user-key', $server);

        $this->assertSame(6, $proxy['version']);
        $this->assertSame('unshaped', $proxy['mode']);
        $this->assertArrayNotHasKey('obfs', $proxy);
    }
}
