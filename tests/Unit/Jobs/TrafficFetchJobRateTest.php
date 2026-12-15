<?php

namespace Tests\Unit\Jobs;

use App\Jobs\TrafficFetchJob;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class TrafficFetchJobRateTest extends TestCase
{
    use RefreshDatabase;

    public function test_fractional_rate_writes_integer_bytes(): void
    {
        Redis::shouldReceive('sadd')->once()->andReturn(true);
        $this->seedUser();
        $user = User::first();
        (new TrafficFetchJob(['rate' => 1.5, 'id' => 1], [(string) $user->id => [100, 200]], 'vmess', time()))->handle();
        $user->refresh();
        $entry = $user->getPlanEntry(1);
        $this->assertSame(150, $entry->u);
        $this->assertSame(300, $entry->d);
    }

    private function seedUser(): void
    {
        $user = new User();
        $user->forceFill([
            'email' => 'tf-' . Helper::guid() . '@example.com',
            'password' => password_hash('p', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'created_at' => time(),
            'updated_at' => time(),
            'plans' => [[
                'plan_id' => 1, 'group_id' => 1, 'order_ids' => [],
                'transfer_enable' => 10_000_000, 'u' => 0, 'd' => 0,
                'expired_at' => null, 'last_reset_at' => null,
                'speed_limit' => null, 'device_limit' => null, 'sort_order' => 0,
                'created_at' => time(), 'updated_at' => time(),
            ]],
        ]);
        $user->save();
    }
}
