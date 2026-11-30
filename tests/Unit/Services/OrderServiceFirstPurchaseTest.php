<?php

namespace Tests\Unit\Services;

use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\OrderService;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 「仅首次发放」必须按用户持久化的首购标记 + 佣金日志判定，
 * 不能依赖订单表（历史订单被清理后会重复发佣）。
 */
class OrderServiceFirstPurchaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        admin_setting([
            'invite_commission' => 10,
            'commission_first_time_enable' => 1,
            'plan_change_enable' => 1,
            'surplus_enable' => 0,
        ]);
    }

    public function test_only_first_purchase_creates_commission_even_when_order_and_log_are_deleted(): void
    {
        [$buyer, $plan] = $this->createBuyerWithInviter();

        $first = OrderService::createFromRequest($buyer, $plan, Plan::PERIOD_MONTHLY);
        $this->assertGreaterThan(0, (int) $first->commission_balance);
        $this->assertFalse((bool) $buyer->fresh()->is_first_purchase);

        // 模拟历史订单被清理：订单和佣金日志都删掉
        CommissionLog::where('trade_no', $first->trade_no)->delete();
        $first->delete();

        $second = OrderService::createFromRequest($buyer->fresh(), $plan, Plan::PERIOD_MONTHLY);
        $this->assertSame(0, (int) $second->commission_balance);
    }

    public function test_commission_log_blocks_repeat_when_first_purchase_flag_was_reset(): void
    {
        [$buyer, $plan] = $this->createBuyerWithInviter();

        $first = OrderService::createFromRequest($buyer, $plan, Plan::PERIOD_MONTHLY);

        // 佣金日志在发放时写入（CheckCommission::payHandle），这里手工模拟已发放
        CommissionLog::create([
            'invite_user_id' => $buyer->invite_user_id,
            'user_id' => $buyer->id,
            'trade_no' => $first->trade_no,
            'order_amount' => $first->total_amount,
            'get_amount' => (int) $first->commission_balance,
        ]);
        $this->assertTrue(CommissionLog::where('trade_no', $first->trade_no)->exists());

        $first->status = Order::STATUS_COMPLETED;
        $first->save();

        // 人工把标记改回「首购」，佣金日志仍应兜底拦截
        $buyer->forceFill(['is_first_purchase' => 1])->save();

        $second = OrderService::createFromRequest($buyer->fresh(), $plan, Plan::PERIOD_MONTHLY);
        $this->assertSame(0, (int) $second->commission_balance);
    }

    public function test_cycle_inviter_still_gets_commission_on_every_order(): void
    {
        [$buyer, $plan] = $this->createBuyerWithInviter(User::COMMISSION_TYPE_PERIOD);

        $first = OrderService::createFromRequest($buyer, $plan, Plan::PERIOD_MONTHLY);
        $this->assertGreaterThan(0, (int) $first->commission_balance);

        $first->status = Order::STATUS_COMPLETED;
        $first->save();

        $second = OrderService::createFromRequest($buyer->fresh(), $plan, Plan::PERIOD_MONTHLY);
        $this->assertGreaterThan(0, (int) $second->commission_balance);
    }

    /**
     * @return array{0: User, 1: Plan}
     */
    private function createBuyerWithInviter(
        int $inviterCommissionType = User::COMMISSION_TYPE_SYSTEM
    ): array {
        $group = new ServerGroup();
        $group->forceFill([
            'name' => 'test-group',
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $group->save();

        $plan = new Plan();
        $plan->forceFill([
            'group_id' => $group->id,
            'transfer_enable' => 100,
            'name' => 'test-plan',
            'show' => true,
            'sell' => true,
            'renew' => true,
            'prices' => [Plan::PERIOD_MONTHLY => 100],
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $plan->save();

        $inviter = new User();
        $inviter->forceFill([
            'email' => 'inviter-' . Helper::guid() . '@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'commission_type' => $inviterCommissionType,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $inviter->save();

        $buyer = new User();
        $buyer->forceFill([
            'email' => 'buyer-' . Helper::guid() . '@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'invite_user_id' => $inviter->id,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $buyer->save();

        return [$buyer, $plan];
    }
}
