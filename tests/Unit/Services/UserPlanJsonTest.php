<?php

namespace Tests\Unit\Services;

use App\Jobs\TrafficFetchJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TrafficResetService;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class UserPlanJsonTest extends TestCase
{
    use RefreshDatabase;

    private function seedBasics(): array
    {
        $group = new ServerGroup();
        $group->forceFill(['name' => 'g', 'created_at' => time(), 'updated_at' => time()]);
        $group->save();

        $makePlan = function (string $name, int $quotaGb, string $resetMethod = Plan::RESET_TRAFFIC_NEVER) use ($group) {
            $plan = new Plan();
            $plan->forceFill([
                'group_id' => $group->id,
                'transfer_enable' => $quotaGb,
                'name' => $name,
                'show' => true,
                'sell' => true,
                'renew' => true,
                'reset_traffic_method' => $resetMethod,
                'prices' => [Plan::PERIOD_MONTHLY => 100, Plan::PERIOD_ONETIME => 100, Plan::PERIOD_RESET_TRAFFIC => 50],
                'created_at' => time(),
                'updated_at' => time(),
            ]);
            $plan->save();
            return $plan;
        };

        $planA = $makePlan('A', 10);
        $planB = $makePlan('B', 20);

        $user = new User();
        $user->forceFill([
            'email' => 'p-' . Helper::guid() . '@example.com',
            'password' => password_hash('p', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'balance' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $user->save();

        return [$user, $planA, $planB, $group];
    }

    private function entry(int $planId, int $groupId, array $override = []): array
    {
        $now = time();
        return array_merge([
            'plan_id' => $planId,
            'group_id' => $groupId,
            'order_ids' => [],
            'transfer_enable' => 1000,
            'u' => 0,
            'd' => 0,
            'expired_at' => $now + 86400,
            'last_reset_at' => null,
            'speed_limit' => null,
            'device_limit' => null,
            'sort_order' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $override);
    }

    public function test_plans_column_exists_and_old_columns_removed(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('v2_user', 'plans'));
        foreach (['plan_id', 'group_id', 'transfer_enable', 'u', 'd', 'expired_at', 'next_reset_at', 'speed_limit', 'device_limit'] as $col) {
            $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('v2_user', $col), $col);
        }
    }

    public function test_purchase_renew_expire_append_and_cleanup(): void
    {
        admin_setting(['multi_plan_enable' => 1, 'new_order_event_id' => 0, 'renew_order_event_id' => 0, 'change_order_event_id' => 0]);
        [$user, $planA, $planB, $group] = $this->seedBasics();

        $buy = function (Plan $plan, string $period = Plan::PERIOD_MONTHLY) use ($user) {
            $order = OrderService::createFromRequest($user->refresh(), $plan, $period);
            $order->status = Order::STATUS_PROCESSING;
            $order->save();
            (new OrderService($order))->open();
        };

        $buy($planA);
        $entryA = $user->refresh()->getPlanEntry($planA->id);
        $this->assertNotNull($entryA);
        $this->assertSame(10 * 1073741824, $entryA->transfer_enable);
        $expiry1 = $entryA->expired_at;
        $this->assertGreaterThan(time(), $expiry1);

        // 同套餐续费：配额累加、到期顺延、保留用量
        $e = $entryA;
        $e->u = 123;
        $entries = $user->getPlanEntries();
        $entries[0] = $e;
        $user->putPlanEntries($entries);
        $user->save();
        $buy($planA);
        $entryA = $user->refresh()->getPlanEntry($planA->id);
        $this->assertSame(20 * 1073741824, $entryA->transfer_enable);
        $this->assertSame(123, $entryA->u);
        $this->assertGreaterThan($expiry1, $entryA->expired_at);

        // 已过期套餐：新购复用该条并清零用量
        $entries = $user->getPlanEntries();
        $entries[0]->expired_at = time() - 10;
        $entries[0]->u = 50;
        $user->putPlanEntries($entries);
        $user->save();
        $buy($planA);
        $entryA = $user->refresh()->getPlanEntry($planA->id);
        $this->assertSame(10 * 1073741824, $entryA->transfer_enable);
        $this->assertSame(0, $entryA->u);

        // 购买不同套餐：过期旧套餐被清理，新套餐追加
        $entries = $user->getPlanEntries();
        $entries[0]->expired_at = time() - 5;
        $user->putPlanEntries($entries);
        $user->save();
        $buy($planB);
        $user->refresh();
        $this->assertNull($user->getPlanEntry($planA->id));
        $this->assertNotNull($user->getPlanEntry($planB->id));

        // 永久已耗尽套餐在购买其他套餐时清理
        $entries = $user->getPlanEntries();
        $entries[] = \App\Models\UserPlan::fromArray($this->entry($planA->id, $group->id, [
            'expired_at' => null, 'transfer_enable' => 100, 'u' => 100,
        ]));
        $user->putPlanEntries($entries);
        $user->save();
        $buy($planB);
        $user->refresh();
        $this->assertNull($user->getPlanEntry($planA->id));
        $this->assertNotNull($user->getPlanEntry($planB->id));
    }

    public function test_traffic_deduction_order_and_toggle(): void
    {
        admin_setting(['multi_plan_enable' => 1, 'multi_plan_user_sort_enable' => 0]);
        [$user, $planA, $planB, $group] = $this->seedBasics();
        $now = time();
        $planIds = [100, 101];
        $p1 = new Plan(); $p1->forceFill(['group_id'=>$group->id,'transfer_enable'=>1,'name'=>'p1','show'=>1,'sell'=>1,'renew'=>1,'prices'=>[],'created_at'=>$now,'updated_at'=>$now]); $p1->save();
        $p2 = new Plan(); $p2->forceFill(['group_id'=>$group->id,'transfer_enable'=>1,'name'=>'p2','show'=>1,'sell'=>1,'renew'=>1,'prices'=>[],'created_at'=>$now,'updated_at'=>$now]); $p2->save();
        $user->putPlanEntries([
            $this->entry($p1->id, $group->id, ['transfer_enable' => 100, 'expired_at' => $now + 86400, 'sort_order' => 2, 'created_at' => $now]),
            $this->entry($p2->id, $group->id, ['transfer_enable' => 100, 'expired_at' => $now + 30 * 86400, 'sort_order' => 1, 'created_at' => $now]),
        ]);
        $user->save();

        // 关闭开关：忽略 sort_order，先扣最早到期 p1
        Redis::shouldReceive('sadd')->once();
        (new TrafficFetchJob(['rate' => 1], [$user->id => [60, 60]], 'vmess', time()))->handle();
        $entry1 = $user->refresh()->getPlanEntry($p1->id);
        $entry2 = $user->refresh()->getPlanEntry($p2->id);
        $this->assertSame(100, $entry1->u + $entry1->d);
        $this->assertSame(20, $entry2->u + $entry2->d);

        // 开启开关：sort_order=1 的 p2 先扣
        admin_setting(['multi_plan_user_sort_enable' => 1]);
        $entries = $user->refresh()->getPlanEntries();
        foreach ($entries as $e) { $e->u = 0; $e->d = 0; }
        $user->putPlanEntries($entries);
        $user->save();
        Redis::shouldReceive('sadd')->once();
        (new TrafficFetchJob(['rate' => 1], [$user->id => [30, 30]], 'vmess', time()))->handle();
        $entry2 = $user->refresh()->getPlanEntry($p2->id);
        $this->assertSame(60, $entry2->u + $entry2->d);
    }

    public function test_reset_package_clears_only_target_plan(): void
    {
        admin_setting(['multi_plan_enable' => 1, 'new_order_event_id' => 0, 'renew_order_event_id' => 0]);
        [$user, $planA, $planB, $group] = $this->seedBasics();
        $now = time();
        $user->putPlanEntries([
            $this->entry($planA->id, $group->id, ['u' => 100, 'd' => 100, 'transfer_enable' => 1000]),
            $this->entry($planB->id, $group->id, ['u' => 50, 'd' => 50, 'transfer_enable' => 1000]),
        ]);
        $user->save();

        $order = OrderService::createFromRequest($user, $planA, Plan::PERIOD_RESET_TRAFFIC);
        $order->status = Order::STATUS_PROCESSING;
        $order->save();
        (new OrderService($order))->open();

        $user->refresh();
        $a = $user->getPlanEntry($planA->id);
        $b = $user->getPlanEntry($planB->id);
        $this->assertSame(0, $a->u + $a->d);
        $this->assertSame(100, $b->u + $b->d);
        $this->assertContains($order->id, $a->order_ids);
    }

    public function test_reset_time_is_computed_dynamically(): void
    {
        [$user, $planA, , $group] = $this->seedBasics();
        $planA->reset_traffic_method = Plan::RESET_TRAFFIC_MONTHLY;
        $planA->save();
        $now = time();
        $user->putPlanEntries([
            $this->entry($planA->id, $group->id, [
                'u' => 100, 'd' => 100, 'expired_at' => $now + 10 * 86400,
                'last_reset_at' => $now - 40 * 86400, 'created_at' => $now - 60 * 86400,
            ]),
        ]);
        $user->save();
        $service = app(TrafficResetService::class);
        $entry = $user->getPlanEntry($planA->id);
        $this->assertTrue($service->shouldResetInstance($entry, $now));
        $this->assertTrue($service->resetEntry($user->id, $planA->id, 'auto', false));
        $entry = $user->refresh()->getPlanEntry($planA->id);
        $this->assertSame(0, $entry->u + $entry->d);
        $this->assertGreaterThanOrEqual($now, $entry->last_reset_at);
        $this->assertFalse($service->shouldResetInstance($entry, $now + 1));
    }

    public function test_aggregate_and_plan_list_compatibility(): void
    {
        [$user, $planA, $planB, $group] = $this->seedBasics();
        $now = time();
        $user->putPlanEntries([
            $this->entry($planA->id, $group->id, ['transfer_enable' => 100, 'u' => 30, 'd' => 20, 'expired_at' => $now + 86400]),
            $this->entry($planB->id, $group->id, ['transfer_enable' => 200, 'u' => 10, 'd' => 0, 'expired_at' => null, 'speed_limit' => 50]),
        ]);
        $user->save();
        $agg = $user->getPlanAggregate($now);
        $this->assertSame(300, $agg['quota']);
        $this->assertSame(60, $agg['used']);
        $this->assertSame(240, $agg['remaining']);
        $this->assertNull($agg['expired_at']);
        $this->assertSame(50, $agg['speed_limit']);
        $this->assertNull($agg['plan_id']);
        $this->assertSame($group->id, $agg['group_id']);
        $list = $user->getPlanList($now);
        $this->assertCount(2, $list);
        $this->assertArrayNotHasKey('id', $list[0]);
        $this->assertArrayNotHasKey('kind', $list[0]);
        $this->assertArrayNotHasKey('exhausted_at', $list[0]);
        $this->assertArrayNotHasKey('next_reset_at', $list[0]);
    }

    public function test_traffic_deduction_respects_node_groups(): void
    {
        admin_setting(['multi_plan_enable' => 1, 'multi_plan_user_sort_enable' => 0]);
        [$user, $planA, $planB, $group] = $this->seedBasics();
        $group2 = new ServerGroup();
        $group2->forceFill(['name' => 'g2', 'created_at' => time(), 'updated_at' => time()]);
        $group2->save();
        $now = time();
        $user->putPlanEntries([
            $this->entry($planA->id, $group->id, ['transfer_enable' => 100, 'expired_at' => $now + 30 * 86400]),
            $this->entry($planB->id, $group2->id, ['transfer_enable' => 1000, 'expired_at' => $now + 86400]),
        ]);
        $user->save();

        // 节点只属于 group2：只扣 group2 的套餐，即使它的 sort_order/到期更晚
        Redis::shouldReceive('sadd')->once();
        (new TrafficFetchJob(['rate' => 1, 'group_ids' => [$group2->id]], [$user->id => [50, 50]], 'vmess', time()))->handle();
        $user->refresh();
        $this->assertSame(0, $user->getPlanEntry($planA->id)->u + $user->getPlanEntry($planA->id)->d);
        $this->assertSame(100, $user->getPlanEntry($planB->id)->u + $user->getPlanEntry($planB->id)->d);

        // 节点属于 group：超出的部分记在该组套餐上，不串扣 group2 套餐
        Redis::shouldReceive('sadd')->once();
        (new TrafficFetchJob(['rate' => 1, 'group_ids' => [$group->id]], [$user->id => [70, 60]], 'vmess', time()))->handle();
        $user->refresh();
        $this->assertSame(130, $user->getPlanEntry($planA->id)->u + $user->getPlanEntry($planA->id)->d);
        $this->assertSame(100, $user->getPlanEntry($planB->id)->u + $user->getPlanEntry($planB->id)->d);
    }
}
