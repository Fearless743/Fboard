<?php

namespace Tests\Unit\Services;

use App\Jobs\TrafficFetchJob;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class TrafficFetchJobNegativeTest extends TestCase
{
    use RefreshDatabase;

    public function test_negative_increments_do_not_reduce_user_traffic(): void
    {
        Redis::shouldReceive('sadd')->never();
        $user = new User();
        $user->forceFill([
            'email' => 'traf-' . Helper::guid() . '@example.com',
            'password' => password_hash('p', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(),
            'created_at' => time(),
            'updated_at' => time(),
            'plans' => [[
                'plan_id' => 1, 'group_id' => 1, 'order_ids' => [],
                'transfer_enable' => 10_000_000_000, 'u' => 1_000_000, 'd' => 2_000_000,
                'expired_at' => null, 'last_reset_at' => null,
                'speed_limit' => null, 'device_limit' => null, 'sort_order' => 0,
                'created_at' => time(), 'updated_at' => time(),
            ]],
        ]);
        $user->save();

        (new TrafficFetchJob(['rate' => 1], [$user->id => [-500000, -800000]], 'shadowsocks', time()))->handle();

        $entry = $user->refresh()->getPlanEntry(1);
        $this->assertSame(1_000_000, $entry->u);
        $this->assertSame(2_000_000, $entry->d);
    }
}
