<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Concerns\SerializesAttributesFast;

/**
 * App\Models\Order
 *
 * @property int $id
 * @property int $user_id
 * @property int $plan_id
 * @property int|null $payment_id
 * @property string $period
 * @property string $trade_no
 * @property int $total_amount
 * @property int|null $handling_amount
 * @property int|null $balance_amount
 * @property int|null $surplus_credit
 * @property int|null $surplus_amount
 * @property int $type
 * @property int $status
 * @property array|null $surplus_order_ids
 * @property int|null $coupon_id
 * @property int $created_at
 * @property int $updated_at
 * @property int|null $commission_status
 * @property int|null $invite_user_id
 * @property int|null $actual_commission_balance
 * @property int|null $commission_rate
 * @property int|null $commission_auto_check
 * @property int|null $commission_balance
 * @property int|null $discount_amount
 * @property int|null $paid_at
 * @property string|null $callback_no
 *
 * @property-read Plan $plan
 * @property-read Payment|null $payment
 * @property-read User $user
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CommissionLog> $commission_log
 */
class Order extends Model
{
    use SerializesAttributesFast;
    protected $table = 'v2_order';
    protected $dateFormat = 'U';
    // 白名单收窄为现行合法写键子集：三处 new Order([...]) 并集（OrderService::createFromRequest、
    // BalanceDepositController、AgentProgram）+ 管理端 OrderController::update 的 commission_status。
    // 其余列均逐字段直赋值或时间戳自动维护，不依赖 fillable；assign 逐字段赋值、tests forceFill 均不受影响。
    protected $fillable = [
        'user_id',
        'plan_id',
        'period',
        'trade_no',
        'total_amount',
        'status',
        'surplus_amount',
        'type',
        'balance_amount',
        'discount_amount',
        'surplus_credit',
        'coupon_id',
        'commission_status',
    ];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'surplus_order_ids' => 'array',
        'user_id' => 'integer',
        'plan_id' => 'integer',
        'payment_id' => 'integer',
        'coupon_id' => 'integer',
        'invite_user_id' => 'integer',
        'type' => 'integer',
        'status' => 'integer',
        'commission_status' => 'integer',
        'total_amount' => 'integer',
        'handling_amount' => 'integer',
        'discount_amount' => 'integer',
        'surplus_amount' => 'integer',
        'surplus_credit' => 'integer',
        'balance_amount' => 'integer',
        'commission_balance' => 'integer',
        'actual_commission_balance' => 'integer',
        'paid_at' => 'integer',
    ];

    const STATUS_PENDING = 0; // 待支付
    const STATUS_PROCESSING = 1; // 开通中
    const STATUS_CANCELLED = 2; // 已取消
    const STATUS_COMPLETED = 3; // 已完成
    const STATUS_DISCOUNTED = 4; // 已折抵

    public static $statusMap = [
        self::STATUS_PENDING => '待支付',
        self::STATUS_PROCESSING => '开通中',
        self::STATUS_CANCELLED => '已取消',
        self::STATUS_COMPLETED => '已完成',
        self::STATUS_DISCOUNTED => '已折抵',
    ];

    const TYPE_NEW_PURCHASE = 1; // 新购
    const TYPE_RENEWAL = 2; // 续费
    const TYPE_UPGRADE = 3; // 升级
    const TYPE_RESET_TRAFFIC = 4; // 流量重置包
    const TYPE_DEPOSIT = 5; // 余额充值
    const PERIOD_DEPOSIT = 'deposit';

    public static $typeMap = [
        self::TYPE_NEW_PURCHASE => '新购',
        self::TYPE_RENEWAL => '续费',
        self::TYPE_UPGRADE => '升级',
        self::TYPE_RESET_TRAFFIC => '流量重置',
        self::TYPE_DEPOSIT => '余额充值',
    ];

    /**
     * 获取与订单关联的支付方式
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id', 'id');
    }

    /**
     * 获取与订单关联的用户
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * 获取邀请人
     */
    public function invite_user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invite_user_id', 'id');
    }

    /**
     * 获取与订单关联的套餐
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }

    /**
     * 获取与订单关联的佣金记录
     */
    public function commission_log(): HasMany
    {
        return $this->hasMany(CommissionLog::class, 'trade_no', 'trade_no');
    }
}
