<?php

namespace Tests\Unit\Protocols;

use App\Models\SubscribeTemplate;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Plugin\Stash\Stash;
use Tests\TestCase;

class StashSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_handle_marks_config_as_stash_subscription_and_normalizes_userinfo(): void
    {
        // 模板读写使用 redis store，测试环境替换为内存 store
        Cache::shouldReceive('store')
            ->with('redis')
            ->andReturn(new Repository(new ArrayStore()));
        SubscribeTemplate::setContent('stash', "proxies: []\nproxy-groups: []\nrules: []\n");

        $user = [
            'u' => 1024,
            'd' => 2048,
            'transfer_enable' => 4096,
            'expired_at' => null,
        ];

        $response = (new Stash($user, []))->handle();

        $this->assertStringStartsWith('#SUBSCRIBED http://', $response->getContent());
        $this->assertSame(
            'upload=1024; download=2048; total=4096; expire=0',
            $response->headers->get('subscription-userinfo')
        );
    }

    public function test_build_hysteria_follows_stash_documented_fields(): void
    {
        $base = [
            'name' => 'hy',
            'host' => 'example.com',
            'port' => 443,
            'protocol_settings' => ['version' => 1],
        ];
        $this->assertSame(['hysteria'], Stash::buildHysteria('pw', $base)['alpn']);

        $base['protocol_settings']['version'] = 2;
        $proxy = Stash::buildHysteria('pw', $base);
        $this->assertSame('hysteria2', $proxy['type']);
        $this->assertSame('pw', $proxy['auth']);
        $this->assertSame('pw', $proxy['password']);
    }

    public function test_build_vmess_reality_emits_reality_opts(): void
    {
        $proxy = Stash::buildVmess('uuid', [
            'name' => 'vmess-reality',
            'host' => 'example.com',
            'port' => 443,
            'protocol_settings' => [
                'tls' => 2,
                'reality_settings' => [
                    'server_name' => 'real.example.com',
                    'public_key' => 'pub',
                    'short_id' => 'sid',
                ],
            ],
        ]);

        $this->assertTrue($proxy['tls']);
        $this->assertSame('real.example.com', $proxy['servername']);
        $this->assertSame('real.example.com', $proxy['sni']);
        $this->assertSame(['public-key' => 'pub', 'short-id' => 'sid'], $proxy['reality-opts']);
    }

    public function test_build_vless_supports_xhttp_and_encryption(): void
    {
        $proxy = (new Stash([], []))->buildVless('uuid', [
            'name' => 'vless-xhttp',
            'host' => 'example.com',
            'port' => 443,
            'protocol_settings' => [
                'encryption' => 'mlkem768x25519plus.native.1rtt.key',
                'network' => 'xhttp',
                'network_settings' => [
                    'path' => '/xhttp',
                    'host' => 'cdn.example.com',
                    'mode' => 'packet-up',
                ],
            ],
        ]);

        $this->assertSame('mlkem768x25519plus.native.1rtt.key', $proxy['encryption']);
        $this->assertSame('xhttp', $proxy['network']);
        $this->assertSame('/xhttp', $proxy['xhttp-opts']['path']);
        $this->assertSame('cdn.example.com', $proxy['xhttp-opts']['host']);
        $this->assertSame('packet-up', $proxy['xhttp-opts']['mode']);
    }
}
