<?php

namespace Tests\Unit\Services;

use App\Jobs\TrafficFetchJob;
use App\Models\Server;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Plugin\CoreProtocols\ProtocolTypes;
use Tests\TestCase;

/**
 * 过期/超额用户主动摘除：过期扫描命令与流量入库后的即时摘除都必须
 * 推送 sync.user.delta remove，并带上 uuid 供节点端断开活跃连接。
 */
class NodeExpiryAndOverQuotaSyncTest extends TestCase
{
    use RefreshDatabase;

    private function makeNode(array $groupIds = [1]): Server
    {
        return Server::create([
            'name' => 'sync-node-' . Helper::guid(),
            'type' => ProtocolTypes::VMESS,
            'host' => '127.0.0.1',
            'port' => 443,
            'server_port' => 443,
            'rate' => '1',
            'group_ids' => $groupIds,
            'show' => true,
            'enabled' => true,
        ]);
    }

    private function makeUser(array $attrs = []): User
    {
        $user = new User();
        $user->forceFill(array_merge([
            'email' => 'sync-' . Helper::guid() . '@example.com',
            'password' => password_hash('p', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(),
            'group_id' => 1,
            'transfer_enable' => 10_000_000,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'expired_at' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ], $attrs));
        $user->save();
        return $user;
    }

    private function expectRemovePublish(int $nodeId, User $user): void
    {
        Redis::shouldReceive('publish')->once()->withArgs(function ($channel, $payload) use ($nodeId, $user) {
            $data = json_decode($payload, true);
            if (!is_array($data)) {
                return false;
            }
            if (($data['node_id'] ?? null) !== $nodeId) {
                return false;
            }
            if (($data['event'] ?? '') !== 'sync.user.delta') {
                return false;
            }
            if (($data['data']['action'] ?? '') !== 'remove') {
                return false;
            }
            foreach (($data['data']['users'] ?? []) as $u) {
                if ((int) ($u['id'] ?? 0) === (int) $user->id
                    && (string) ($u['uuid'] ?? '') === (string) $user->uuid) {
                    return true;
                }
            }
            return false;
        })->andReturn(1);
    }

    public function test_expired_sweep_pushes_remove_with_uuid(): void
    {
        Queue::fake();
        Cache::flush();

        $node = $this->makeNode();
        Cache::put("node_ws_alive:{$node->id}", true, 3600);
        $user = $this->makeUser(['expired_at' => time() - 3600]);

        $this->expectRemovePublish($node->id, $user);

        $this->artisan('check:expired-users')->assertExitCode(0);
    }

    public function test_traffic_over_quota_pushes_remove_immediately(): void
    {
        Queue::fake();
        Cache::flush();

        $node = $this->makeNode();
        Cache::put("node_ws_alive:{$node->id}", true, 3600);
        $user = $this->makeUser([
            'transfer_enable' => 1000,
            'u' => 900,
            'd' => 0,
            'expired_at' => null,
        ]);

        Redis::shouldReceive('sadd')->once()->andReturn(true);
        $this->expectRemovePublish($node->id, $user);

        $job = new TrafficFetchJob(
            ['rate' => 1.0, 'id' => $node->id],
            [(string) $user->id => [200, 0]],
            'vmess',
            time()
        );
        $job->handle();

        $user->refresh();
        $this->assertSame(1100, (int) $user->u);
    }

    public function test_traffic_below_quota_does_not_push_remove(): void
    {
        Queue::fake();
        Cache::flush();

        $node = $this->makeNode();
        Cache::put("node_ws_alive:{$node->id}", true, 3600);
        $user = $this->makeUser([
            'transfer_enable' => 1000,
            'u' => 100,
            'd' => 0,
            'expired_at' => time() + 3600,
        ]);

        Redis::shouldReceive('sadd')->once()->andReturn(true);
        Redis::shouldReceive('publish')->never();

        $job = new TrafficFetchJob(
            ['rate' => 1.0, 'id' => $node->id],
            [(string) $user->id => [200, 0]],
            'vmess',
            time()
        );
        $job->handle();

        $user->refresh();
        $this->assertSame(300, (int) $user->u);
    }
}
