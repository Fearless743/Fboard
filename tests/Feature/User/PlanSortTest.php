<?php

namespace Tests\Feature\User;

use App\Models\ServerGroup;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanSortTest extends TestCase
{
    use RefreshDatabase;

    private function seedUser(): array
    {
        $group = new ServerGroup();
        $group->forceFill(['name' => 'g', 'created_at' => time(), 'updated_at' => time()]);
        $group->save();
        $now = time();
        $user = new User();
        $user->forceFill([
            'email' => Helper::guid() . '@example.com',
            'password' => password_hash('p', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'created_at' => $now,
            'updated_at' => $now,
            'plans' => [
                ['plan_id' => 11, 'group_id' => $group->id, 'order_ids' => [], 'transfer_enable' => 100, 'u' => 0, 'd' => 0, 'expired_at' => null, 'last_reset_at' => null, 'speed_limit' => null, 'device_limit' => null, 'sort_order' => 0, 'created_at' => $now, 'updated_at' => $now],
                ['plan_id' => 22, 'group_id' => $group->id, 'order_ids' => [], 'transfer_enable' => 100, 'u' => 0, 'd' => 0, 'expired_at' => null, 'last_reset_at' => null, 'speed_limit' => null, 'device_limit' => null, 'sort_order' => 0, 'created_at' => $now, 'updated_at' => $now],
            ],
        ]);
        $user->save();
        $token = $user->createToken('test')->plainTextToken;
        return [$user, $token];
    }

    public function test_plan_sort_disabled_rejects(): void
    {
        admin_setting(['multi_plan_enable' => 1, 'multi_plan_user_sort_enable' => 0]);
        [$user, $token] = $this->seedUser();
        $this->postJson('/api/v1/user/planSort', ['ids' => [22, 11]], [
            'Authorization' => 'Bearer ' . $token,
        ])->assertStatus(400);
        $this->assertSame(0, $user->refresh()->getPlanEntry(22)->sort_order);
    }

    public function test_plan_sort_enabled_sets_order_and_rejects_foreign(): void
    {
        admin_setting(['multi_plan_enable' => 1, 'multi_plan_user_sort_enable' => 1]);
        [$user, $token] = $this->seedUser();
        $this->postJson('/api/v1/user/planSort', ['ids' => [22, 11]], [
            'Authorization' => 'Bearer ' . $token,
        ])->assertOk();
        $user->refresh();
        $this->assertSame(1, $user->getPlanEntry(22)->sort_order);
        $this->assertSame(2, $user->getPlanEntry(11)->sort_order);

        $this->postJson('/api/v1/user/planSort', ['ids' => [999]], [
            'Authorization' => 'Bearer ' . $token,
        ])->assertForbidden();
    }
}
